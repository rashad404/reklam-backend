<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdUnit;
use App\Models\Advertiser;
use App\Models\Campaign;
use App\Models\Publisher;
use App\Models\User;
use App\Services\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublisherOfferTest extends TestCase
{
    use RefreshDatabase;

    private function publisher(): Publisher
    {
        return Publisher::create(['user_id' => User::factory()->create()->id, 'website_url' => 'https://publisher.example', 'website_name' => 'A publisher', 'status' => 'pending']);
    }

    public function test_first_approval_starts_six_calendar_months_and_reapproval_does_not_restart_it(): void
    {
        config(['reklam.platform_commission' => 0.30]);
        $this->travelTo(Carbon::parse('2026-08-31 12:00:00', 'UTC'));
        $publisher = $this->publisher();
        $this->assertNull($publisher->commission_free_until);
        $publisher->update(['status' => 'approved']);
        $this->assertSame('2027-02-28 12:00:00', $publisher->commission_free_until->format('Y-m-d H:i:s'));
        $this->assertSame(0.0, $publisher->platformCommissionRate());
        $this->travel(1)->month();
        $publisher->update(['status' => 'suspended']);
        $publisher->update(['status' => 'approved']);
        $this->assertSame('2027-02-28 12:00:00', $publisher->fresh()->commission_free_until->format('Y-m-d H:i:s'));
        $this->travelTo(Carbon::parse('2027-02-28 12:00:00', 'UTC'));
        $this->assertSame(0.30, $publisher->fresh()->platformCommissionRate());
        $this->assertFalse($publisher->fresh()->commission_offer['active']);
        $this->travelBack();
    }

    public function test_cpc_credits_the_entire_ad_charge_during_the_offer_and_deduplicates(): void
    {
        [$publisher, $advertiser, $campaign, $ad, $unit] = $this->inventory('cpc');
        $url = $this->getJson('/api/serve?unit='.$unit->id)->json('ad.click_url');
        $this->get($url)->assertRedirect('https://example.com');
        $this->get($url)->assertRedirect('https://example.com');
        $this->assertEquals(1.00, $publisher->fresh()->balance);
        $this->assertEquals(1.00, $publisher->fresh()->total_earned);
        $this->assertEquals(99.00, $advertiser->fresh()->balance);
        $this->assertEquals(1.00, $campaign->fresh()->spent);
    }

    public function test_cpm_uses_the_same_zero_commission_rule(): void
    {
        [$publisher, $advertiser, $campaign, $ad, $unit] = $this->inventory('cpm');
        $token = $this->getJson('/api/serve?unit='.$unit->id)->json('token');
        $this->postJson('/api/track/impression', ['token' => $token])->assertOk();
        $this->postJson('/api/track/impression', ['token' => $token])->assertOk();
        $this->assertEquals(0.01, $publisher->fresh()->balance);
        $this->assertEquals(0.01, $campaign->fresh()->spent);
    }

    public function test_expired_offer_uses_cached_standard_commission(): void
    {
        [$publisher, $advertiser, $campaign, $ad, $unit] = $this->inventory('cpc');
        $publisher->commission_free_started_at = now()->subMonths(7);
        $publisher->commission_free_until = now()->subMonth();
        $publisher->save();
        config(['reklam.platform_commission' => 0.25]);
        $url = $this->getJson('/api/serve?unit='.$unit->id)->json('ad.click_url');
        $this->get($url)->assertRedirect('https://example.com');
        $this->assertEquals(0.75, $publisher->fresh()->balance);
    }

    public function test_sub_qepik_delivery_and_scoped_reports(): void
    {
        [$p,$a,$c,$ad,$unit] = $this->inventory('cpm');
        $c->update(['cpm_bid' => 1.5]);
        $token = $this->getJson('/api/serve?unit='.$unit->id)->json('token');
        $this->postJson('/api/track/impression', compact('token'))->assertOk();
        $this->postJson('/api/track/viewable', compact('token'))->assertOk();
        $this->assertEquals(.0015, $c->fresh()->spent);
        $this->assertEquals(.0015, $a->fresh()->total_spent);
        $this->assertEquals(.0015, $p->fresh()->balance);
        $this->assertDatabaseCount('ad_charges', 1);
        $this->actingAs($a->user)->getJson('/api/workspace/advertiser')->assertOk()->assertJsonPath('data.links.0.amount', .0015)->assertJsonPath('data.links.0.site_id', null);
        $this->getJson('/api/workspace/publisher')->assertForbidden();
        $this->postJson('/api/campaigns/'.$c->id.'/duplicate')->assertCreated()->assertJsonPath('data.id', 2);
        $this->assertEquals(0, Campaign::find(2)->spent);
        $c->delete();
        $this->getJson('/api/workspace/advertiser')->assertJsonCount(0, 'data.links');
        $this->getJson('/api/workspace/advertiser?archive=1')->assertJsonCount(1, 'data.links');
        $this->actingAs($p->user)->getJson('/api/workspace/publisher')->assertOk()->assertJsonPath('data.slots.0.views', 1)->assertJsonPath('data.links.0.campaign', null);
    }

    public function test_daily_limit_site_and_device_controls(): void
    {
        [$p,$a,$c,$ad,$unit] = $this->inventory('cpc');
        $url = '/api/serve?unit='.$unit->id;
        foreach ([['devices' => ['mobile']], ['exclude' => ['publisher.example']], ['include' => ['wrong.example']]] as $rules) {
            $c->update(['targeting_json' => $rules]);
            $this->getJson($url)->assertJsonPath('ad', null);
        }
        $c->update(['daily_budget' => 1, 'targeting_json' => ['devices' => ['desktop']]]);
        $this->get($this->getJson($url)->json('ad.click_url'))->assertRedirect();
        $this->getJson($url)->assertJsonPath('ad', null);
        $this->travel(1)->day();
        $this->getJson($url)->assertJsonPath('ad.id', $ad->id);
    }

    public function test_last_qepik_reconciles_and_stale_prices_do_not_charge(): void
    {
        [$p,$a,$c,$ad,$unit] = $this->inventory('cpc');
        $a->update(['balance' => -0.99]);
        $c->update(['cpc_bid' => 0.01]);
        $this->assertFalse(Delivery::funded($c, $a));
        $a->update(['balance' => 0.01]);
        $c->update(['cpc_bid' => 0.01]);
        DB::table('account_openings')->insert(['entity' => 'advertisers', 'entity_id' => $a->id, 'amount' => .01, 'recorded_at' => now()]);
        $token = ['id' => (string) Str::uuid(), 'price' => 20000000, 'kind' => 'click'];
        Delivery::charge($token, $ad, $unit, 'click');
        $this->assertDatabaseCount('ad_charges', 0);
        $token['price'] = 10000000;
        Delivery::charge($token, $ad, $unit, 'click');
        $this->assertEquals(0, $a->fresh()->balance);
        $this->getJson('/api/serve?unit='.$unit->id)->assertJsonPath('ad', null);
        $this->artisan('delivery:reconcile')->assertSuccessful();
        $p->refresh()->update(['balance' => 0]);
        $this->assertEquals(0, $p->fresh()->balance);
        $this->assertDatabaseHas('ad_charges', ['net' => .01]);
        $this->artisan('delivery:reconcile')->assertFailed();
    }

    public function test_baku_midnight_resets_only_daily_cap(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 19:59:59', 'UTC'));
        [$p,$a,$c,$ad,$unit] = $this->inventory('cpc');
        $c->update(['daily_budget' => 1, 'budget' => 2]);
        $url = '/api/serve?unit='.$unit->id;
        $this->get($this->getJson($url)->json('ad.click_url'))->assertRedirect();
        $this->getJson($url)->assertJsonPath('ad', null);
        $this->travel(1)->second();
        $this->getJson($url)->assertJsonPath('ad.id', $ad->id);
        $this->assertEquals(1, $c->fresh()->spent);
    }

    private function inventory(string $type): array
    {
        config(['reklam.delivery_enabled' => true, 'reklam.platform_commission' => 0.30]);
        $publisher = $this->publisher();
        $publisher->update(['status' => 'approved', 'verified_at' => now()]);
        $advertiser = Advertiser::create(['user_id' => User::factory()->create()->id, 'company_name' => 'Offer test', 'balance' => 100, 'status' => 'active']);
        $campaign = Campaign::create(['advertiser_id' => $advertiser->id, 'name' => 'Offer test', 'type' => 'text', 'status' => 'active', 'budget' => 100, 'cpc_bid' => $type === 'cpc' ? 1 : null, 'cpm_bid' => $type === 'cpm' ? 10 : null]);
        $ad = Ad::create(['campaign_id' => $campaign->id, 'title' => 'An offer', 'description' => 'Details', 'destination_url' => 'https://example.com', 'ad_format' => 'text', 'status' => 'approved']);
        $site = $publisher->sites()->create(['name' => 'A publisher', 'url' => $publisher->website_url, 'host' => 'publisher.example', 'status' => 'approved', 'verified_at' => now(), 'verification_token' => 'token']);
        $unit = AdUnit::create(['publisher_id' => $publisher->id, 'site_id' => $site->id, 'name' => 'Placement', 'website_url' => $site->url, 'ad_format' => 'text', 'status' => 'active']);
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/120.0 Desktop', 'Referer' => 'https://publisher.example/story']);

        return [$publisher, $advertiser, $campaign, $ad, $unit];
    }
}
