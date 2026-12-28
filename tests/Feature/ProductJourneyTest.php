<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Advertiser;
use App\Models\Impression;
use App\Models\Publisher;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductJourneyTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $u = User::factory()->create();
        Sanctum::actingAs($u);

        return $u;
    }

    private function payload(): array
    {
        return ['request_key' => (string) Str::uuid(), 'name' => 'A real campaign', 'type' => 'text', 'budget' => 100, 'cpc_bid' => .1, 'cpm_bid' => null, 'ads' => [['title' => 'A useful title', 'description' => 'Description', 'destination_url' => 'https://example.com/product', 'ad_format' => 'text']]];
    }

    private function inventory(): array
    {
        $user = $this->owner();
        $advertiser = Advertiser::create(['user_id' => $user->id, 'company_name' => 'Test', 'balance' => 100]);
        $publisher = Publisher::create(['user_id' => $user->id, 'website_url' => 'https://publisher.example', 'website_name' => 'Publisher', 'status' => 'approved', 'verified_at' => now()]);
        $campaign = $advertiser->campaigns()->create(['name' => 'Campaign', 'type' => 'text', 'budget' => 100, 'cpc_bid' => .1, 'status' => 'active']);
        $ad = $campaign->ads()->create(['title' => 'Ad', 'destination_url' => 'https://example.com', 'ad_format' => 'text', 'status' => 'approved']);
        $site = $publisher->sites()->create(['name' => 'Publisher', 'url' => 'https://publisher.example', 'host' => 'publisher.example', 'status' => 'approved', 'verified_at' => now(), 'verification_token' => 'token']);
        $unit = $publisher->adUnits()->create(['name' => 'Unit', 'site_id' => $site->id, 'website_url' => $site->url, 'ad_format' => 'text', 'status' => 'active']);
        config(['reklam.delivery_enabled' => true]);

        return compact('user', 'advertiser', 'publisher', 'site', 'campaign', 'ad', 'unit');
    }

    public function test_atomic_campaign_creation_and_retry(): void
    {
        $u = $this->owner();
        $payload = $this->payload();
        $first = $this->postJson('/api/campaigns', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/campaigns', $payload)->assertCreated()->assertJsonPath('data.id', $first);
        $this->assertDatabaseCount('campaigns', 1);
        $this->assertDatabaseCount('ads', 1);
        $this->assertDatabaseHas('ads', ['status' => 'pending']);
    }

    public function test_invalid_creative_does_not_create_profile_or_campaign(): void
    {
        $this->owner();
        $p = $this->payload();
        $p['ads'][0]['destination_url'] = 'javascript:alert(1)';
        $this->postJson('/api/campaigns', $p)->assertUnprocessable();
        $this->assertDatabaseCount('campaigns', 0);
        $this->assertDatabaseCount('advertisers', 0);
    }

    public function test_edit_is_scoped_and_removal_preserves_history(): void
    {
        $u = $this->owner();
        $p = $this->payload();
        $p['ads'][] = ['ad_format' => 'banner_300x250', 'image_url' => 'https://example.com/banner.png', 'destination_url' => 'https://example.com'];
        $id = $this->postJson('/api/campaigns', $p)->assertCreated()->json('data.id');
        for ($i = 0; $i < 25; $i++) {
            $this->postJson('/api/campaigns', $this->payload())->assertCreated();
        }
        $this->getJson('/api/campaigns/'.$id)->assertOk()->assertJsonCount(2, 'data.ads');
        array_pop($p['ads']);
        $this->putJson('/api/campaigns/'.$id, $p)->assertOk()->assertJsonCount(1, 'data.ads');
        $this->assertSame(1, Ad::onlyTrashed()->where('campaign_id', $id)->count());
        $this->owner();
        $this->getJson('/api/campaigns/'.$id)->assertForbidden();
        $this->putJson('/api/campaigns/'.$id, $p)->assertForbidden();
    }

    public function test_moderation_requires_admin_verified_site_and_reason(): void
    {
        $i = $this->inventory();
        $i['site']->update(['status' => 'pending', 'verified_at' => null]);
        $url = '/api/admin/sites/'.$i['site']->id.'/approve';
        $this->patchJson($url, ['status' => 'approved'])->assertForbidden();
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);
        $this->patchJson($url, ['status' => 'approved'])->assertUnprocessable();
        $this->patchJson($url, ['status' => 'rejected'])->assertUnprocessable();
        $this->patchJson($url, ['status' => 'rejected', 'reason' => 'Verify ownership first'])->assertOk();
        $this->assertDatabaseHas('moderation_decisions', ['actor_id' => $admin->id, 'subject_type' => 'site', 'status' => 'rejected']);
    }

    public function test_first_site_approval_approves_the_account_and_starts_the_offer(): void
    {
        $i = $this->inventory();
        $i['publisher']->update(['status' => 'pending']);
        $i['site']->update(['status' => 'pending']);
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $this->patchJson('/api/admin/sites/'.$i['site']->id.'/approve', ['status' => 'approved'])->assertOk();
        $this->assertSame('approved', $i['publisher']->fresh()->status);
        $this->assertNotNull($i['publisher']->fresh()->commission_free_until);
    }

    public function test_dns_ownership_verification(): void
    {
        $u = $this->owner();
        $id = $this->postJson('/api/sites', ['url' => 'https://www.publisher.example', 'name' => 'A site'])->assertCreated()->json('data.id');
        $this->postJson('/api/sites', ['url' => 'https://publisher.example/other', 'name' => 'Duplicate'])->assertUnprocessable();
        $site = Site::find($id);
        $this->assertSame('publisher.example', $site->host);
        $this->assertSame('pending', $site->status);
        $this->assertNotNull(Publisher::where('user_id', $u->id)->first());
        $this->postJson('/api/sites/'.$id.'/verify')->assertUnprocessable();
        $this->mock(SiteVerification::class, fn ($mock) => $mock->shouldReceive('records')->with('_reklam.publisher.example')->andReturn(['reklam-verification='.$site->verification_token]));
        $this->postJson('/api/sites/'.$id.'/verify')->assertOk();
        $this->assertNotNull($site->fresh()->verified_at);
    }

    public function test_delivery_checks_status_and_exact_site_host(): void
    {
        $i = $this->inventory();
        $url = '/api/serve?unit='.$i['unit']->id;
        $this->withHeader('Referer', 'https://publisher.example/story')->getJson($url)->assertOk()->assertJsonPath('ad.id', $i['ad']->id);
        $this->withHeader('Referer', 'https://publisher.example.evil.test')->getJson($url)->assertJsonPath('ad', null);
        $i['site']->update(['status' => 'suspended']);
        $this->withHeader('Referer', 'https://publisher.example')->getJson($url)->assertJsonPath('ad', null);
        $i['site']->update(['status' => 'approved']);
        $i['publisher']->update(['status' => 'suspended']);
        $this->withHeader('Referer', 'https://publisher.example')->getJson($url)->assertJsonPath('ad', null);
    }

    public function test_network_slots_share_destination_exclusions_for_one_page_only(): void
    {
        $i = $this->inventory();
        $second = $i['unit']->replicate();
        $second->name = 'Second';
        $second->save();
        config(['reklam.network_units' => [$i['unit']->id, $second->id]]);
        $this->withHeader('Referer', 'https://publisher.example/');
        $page = (string) Str::uuid();
        $url = '/api/serve?page='.$page.'&unit=';
        $this->getJson($url.$i['unit']->id)->assertJsonPath('ad.id', $i['ad']->id);
        $other = $i['ad']->replicate();
        $other->destination_url = 'https://www.example.com/sale';
        $other->save();
        $this->getJson($url.$second->id)->assertJsonPath('ad', null);
        $other->update(['destination_url' => 'https://other.example']);
        $this->getJson($url.$second->id)->assertJsonPath('ad.id', $other->id);
        $this->getJson('/api/serve?page='.Str::uuid().'&unit='.$second->id)->assertJsonStructure(['ad' => ['id']]);
    }

    public function test_general_information_placements_exclude_site_targeting(): void
    {
        $i = $this->inventory();
        $i['site']->update(['host' => 'derman.az', 'url' => 'https://derman.az']);
        $url = '/api/serve?unit='.$i['unit']->id;
        $this->withHeader('Referer', 'https://derman.az/')->getJson($url)->assertJsonPath('ad.id', $i['ad']->id);
        $i['campaign']->update(['targeting_json' => ['include' => ['derman.az']]]);
        $this->getJson($url)->assertJsonPath('ad', null);
    }

    public function test_network_units_skip_their_own_project_only(): void
    {
        $i = $this->inventory();
        $url = '/api/serve?unit='.$i['unit']->id;
        $this->withHeader('Referer', 'https://publisher.example/news');
        $i['ad']->update(['destination_url' => 'https://www.Publisher.example/offer']);
        $this->getJson($url)->assertJsonPath('ad.id', $i['ad']->id);
        config(['reklam.network_units' => [$i['unit']->id]]);
        $this->getJson($url)->assertJsonPath('ad', null);
        $i['ad']->update(['destination_url' => 'https://publisher.example./']);
        $this->getJson($url)->assertJsonPath('ad', null);
        $i['ad']->update(['destination_url' => 'https://example.com/']);
        $this->getJson($url)->assertJsonPath('ad.id', $i['ad']->id);
    }

    public function test_placement_serves_only_on_its_own_verified_site(): void
    {
        $i = $this->inventory();
        $other = $i['publisher']->sites()->create(['name' => 'Other', 'url' => 'https://other.example', 'host' => 'other.example', 'status' => 'pending', 'verification_token' => 'other']);
        $unit = $i['publisher']->adUnits()->create(['name' => 'Other unit', 'site_id' => $other->id, 'website_url' => $other->url, 'ad_format' => 'text', 'status' => 'active']);
        $url = '/api/serve?unit='.$unit->id;
        $this->withHeader('Referer', 'https://other.example/page')->getJson($url)->assertJsonPath('ad', null);
        $other->update(['status' => 'approved', 'verified_at' => now()]);
        $this->withHeader('Referer', 'https://www.other.example/page')->getJson($url)->assertJsonPath('ad.id', $i['ad']->id);
        $this->withHeader('Referer', 'https://publisher.example/page')->getJson($url)->assertJsonPath('ad', null);
    }

    public function test_impressions_are_token_bound_and_replay_safe(): void
    {
        $i = $this->inventory();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/120.0 Desktop', 'Referer' => 'https://publisher.example/story']);
        $token = $this->getJson('/api/serve?unit='.$i['unit']->id)->json('token');
        $this->postJson('/api/track/impression', ['ad_id' => $i['ad']->id, 'unit_id' => $i['unit']->id])->assertOk();
        $this->assertDatabaseCount('impressions', 0);
        $this->postJson('/api/track/impression', ['token' => $token])->assertOk();
        $this->postJson('/api/track/impression', ['token' => $token])->assertOk();
        $this->assertDatabaseCount('impressions', 1);
        $this->postJson('/api/track/viewable', ['token' => $token])->assertOk();
        $this->postJson('/api/track/viewable', ['token' => $token])->assertOk();
        $this->assertSame(1, DB::table('delivery_events')->where('kind', 'viewable')->count());
        $this->travel(16)->minutes();
        $this->postJson('/api/track/impression', ['token' => $token])->assertOk();
        $this->assertDatabaseCount('impressions', 1);
    }

    public function test_clicks_recheck_eligibility_and_deduplicate(): void
    {
        $i = $this->inventory();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/120.0 Desktop', 'Referer' => 'https://publisher.example/story']);
        $url = $this->getJson('/api/serve?unit='.$i['unit']->id)->json('ad.click_url');
        $this->get($url)->assertRedirect('https://example.com');
        $this->get($url)->assertRedirect('https://example.com');
        $this->assertDatabaseCount('clicks', 1);
        $url = $this->getJson('/api/serve?unit='.$i['unit']->id)->json('ad.click_url');
        $i['campaign']->update(['status' => 'paused']);
        $this->get($url)->assertRedirect('https://example.com');
        $this->assertDatabaseCount('clicks', 1);
    }

    public function test_reports_bound_dates_and_use_total_ctr(): void
    {
        $i = $this->inventory();
        foreach ([true, false] as $unique) {
            Impression::create(['ad_id' => $i['ad']->id, 'ad_unit_id' => $i['unit']->id, 'campaign_id' => $i['campaign']->id, 'advertiser_id' => $i['advertiser']->id, 'publisher_id' => $i['publisher']->id, 'is_unique' => $unique]);
        }
        $this->getJson('/api/stats/advertiser?from=invalid')->assertUnprocessable();
        $this->getJson('/api/stats/advertiser?from=2020-01-01&to=2026-01-01')->assertUnprocessable();
        $d = now('Asia/Baku')->toDateString();
        $this->getJson('/api/stats/advertiser?from='.$d.'&to='.$d)->assertOk()->assertJsonPath('data.totals.impressions', 2)->assertJsonPath('data.totals.unique_impressions', 1);
    }

    public function test_aggregation_is_idempotent_with_unknown_dimensions(): void
    {
        $i = $this->inventory();
        Impression::create(['ad_id' => $i['ad']->id, 'ad_unit_id' => $i['unit']->id, 'campaign_id' => $i['campaign']->id, 'advertiser_id' => $i['advertiser']->id, 'publisher_id' => $i['publisher']->id, 'is_unique' => true]);
        $this->artisan('stats:aggregate')->assertSuccessful();
        $this->artisan('stats:aggregate')->assertSuccessful();
        $this->assertDatabaseCount('daily_stats', 1);
        $this->assertDatabaseHas('daily_stats', ['impressions' => 1, 'country' => 'ZZ', 'device_type' => 'unknown']);
    }

    public function test_site_scoped_units_and_archive(): void
    {
        $i = $this->inventory();
        $foreign = Publisher::create(['user_id' => User::factory()->create()->id, 'website_url' => 'https://evil.example', 'website_name' => 'Evil'])->sites()->create(['name' => 'Evil', 'url' => 'https://evil.example', 'host' => 'evil.example', 'verification_token' => 'evil']);
        $this->postJson('/api/ad-units', ['name' => 'Other', 'ad_format' => 'text', 'site_id' => $foreign->id])->assertUnprocessable();
        $this->postJson('/api/ad-units', ['name' => 'Off site', 'ad_format' => 'text', 'site_id' => $i['site']->id, 'page_url' => 'https://evil.example/page'])->assertUnprocessable();
        $created = $this->postJson('/api/ad-units', ['name' => 'Mine', 'ad_format' => 'text', 'site_id' => $i['site']->id])->assertCreated()->json('data');
        $this->assertSame('https://publisher.example', $created['website_url']);
        $this->getJson('/api/ad-units?site_id='.$i['site']->id)->assertOk()->assertJsonCount(2, 'data.data');
        $this->deleteJson('/api/ad-units/'.$i['unit']->id)->assertOk();
        $this->assertSoftDeleted('ad_units', ['id' => $i['unit']->id]);
    }

    public function test_oauth_redirect_allowlist(): void
    {
        $this->postJson('/api/auth/wallet/callback', ['code' => 'x', 'code_verifier' => 'y', 'redirect_uri' => 'https://evil.example'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_health_detects_stale_aggregation(): void
    {
        Cache::forget('stats:last_aggregate');
        $this->artisan('product:health')->assertFailed();
        Cache::put('stats:last_aggregate', now()->toIso8601String());
        $this->artisan('product:health')->assertSuccessful();
        Cache::put('stats:last_aggregate', now()->subHours(3)->toIso8601String());
        $this->artisan('product:health')->assertFailed();
    }

    public function test_retention_preserves_counts_and_recent_identifiers(): void
    {
        $i = $this->inventory();
        $fields = ['ad_id' => $i['ad']->id, 'ad_unit_id' => $i['unit']->id, 'campaign_id' => $i['campaign']->id, 'advertiser_id' => $i['advertiser']->id, 'publisher_id' => $i['publisher']->id, 'is_unique' => true, 'user_agent' => 'Test browser'];
        $old = Impression::create($fields + ['ip' => null, 'created_at' => now()->subDays(100)]);
        $recent = Impression::create($fields + ['ip' => '192.0.2.1']);
        DB::table('impressions')->where('id', $old->id)->update(['created_at' => now()->subDays(100)]);
        $this->artisan('traffic:retain')->assertSuccessful();
        $this->assertDatabaseHas('impressions', ['id' => $old->id, 'user_agent' => 'Test browser']);
        $this->artisan('traffic:retain --apply')->assertSuccessful();
        $this->assertDatabaseCount('impressions', 2);
        $this->assertDatabaseHas('impressions', ['id' => $old->id, 'user_agent' => null, 'is_unique' => true]);
        $this->assertDatabaseHas('impressions', ['id' => $recent->id, 'ip' => '192.0.2.1']);
    }

    public function test_campaign_can_set_only_an_end_date(): void
    {
        $this->owner();
        $payload = $this->payload();
        $payload['end_date'] = now()->addWeek()->toDateString();
        $this->postJson('/api/campaigns', $payload)->assertCreated();
        $payload['request_key'] = (string) Str::uuid();
        $payload['start_date'] = now()->addWeeks(2)->toDateString();
        $this->postJson('/api/campaigns', $payload)->assertUnprocessable();
    }

    public function test_support_is_private_retry_safe_and_admin_replies_are_visible(): void
    {
        $owner = $this->owner();
        $data = ['request_key' => (string) Str::uuid(), 'subject' => 'Campaign question', 'message' => 'Please explain the campaign review status.'];
        $id = $this->postJson('/api/support', $data)->assertCreated()->json('data.id');
        $this->postJson('/api/support', $data)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('support_requests', 1);
        $this->owner();
        $this->getJson('/api/support')->assertOk()->assertJsonPath('data.total', 0);
        $this->patchJson('/api/admin/support/'.$id, ['reply' => 'Not allowed', 'status' => 'answered'])->assertForbidden();
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/support')->assertOk()->assertJsonPath('data.total', 1);
        $this->patchJson('/api/admin/support/'.$id, ['reply' => 'Your campaign is waiting for review.', 'status' => 'answered'])->assertOk();
        Sanctum::actingAs($owner);
        $this->getJson('/api/support')->assertOk()->assertJsonPath('data.data.0.reply', 'Your campaign is waiting for review.');
    }

    public function test_live_ad_survives_revision_until_approval(): void
    {
        $i = $this->inventory();
        $url = '/api/campaigns/'.$i['campaign']->id;
        $this->putJson($url, $this->payload())->assertOk();
        $this->assertSame('approved', $i['ad']->fresh()->status);
        $revision = Ad::where('status', 'pending')->sole();
        $this->assertSame($i['ad']->id, $revision->replaces_id);
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $this->patchJson('/api/admin/ads/'.$revision->id.'/approve', ['status' => 'approved'])->assertOk();
        $this->assertSoftDeleted($i['ad']);
        $this->assertSame('approved', $revision->fresh()->status);
    }

    public function test_inspector_is_private_and_unbilled(): void
    {
        $i = $this->inventory();
        $url = '/api/workspace/preview/'.$i['unit']->id.'?device=desktop';
        $this->getJson($url)->assertOk()->assertJsonPath('data.reason', 'eligibleNow')->assertJsonMissingPath('data.token');
        $this->assertDatabaseCount('slot_activity', 0);
        $this->assertDatabaseCount('ad_charges', 0);
        $this->assertNull($i['unit']->fresh()->last_seen_at);
        $this->owner();
        $this->getJson($url)->assertForbidden();
    }

    public function test_delivery_controls_require_a_real_relationship_and_are_reversible(): void
    {
        $i = $this->inventory();
        $campaign = '/api/campaigns/'.$i['campaign']->id.'/source';
        $block = '/api/workspace/block';
        $source = ['domain' => 'publisher.example', 'excluded' => true];
        $target = ['domain' => 'example.com', 'blocked' => true];
        $this->patchJson($campaign, $source)->assertForbidden();
        $this->postJson($block, $target)->assertForbidden();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/120.0 Desktop', 'Referer' => 'https://publisher.example/story']);
        $url = '/api/serve?unit='.$i['unit']->id;
        $token = $this->getJson($url)->json('token');
        $this->postJson('/api/track/impression', compact('token'))->assertOk();
        $this->patchJson($campaign, $source)->assertOk();
        $this->getJson($url)->assertJsonPath('ad', null);
        $this->patchJson($campaign, ['excluded' => false] + $source)->assertOk();
        $this->postJson($block, $target)->assertOk();
        $this->getJson($url)->assertJsonPath('ad', null);
        $this->postJson($block, ['blocked' => false] + $target)->assertOk();
        $this->getJson($url)->assertJsonPath('ad.id', $i['ad']->id);
        $day = now('Asia/Baku')->toDateString();
        $this->getJson('/api/stats/advertiser?from='.$day.'&to='.$day)->assertOk()->assertJsonCount(24, 'data.hourly')->assertJsonPath('data.totals.impressions', 1);
    }

    public function test_targeting_uses_declared_site_context_without_guessing(): void
    {
        $i = $this->inventory();
        $unit = $i['unit'];
        $campaign = $i['campaign'];
        $campaign->update(['targeting_json' => ['category' => 'news', 'language' => 'az']]);
        $url = '/api/serve?unit='.$unit->id;
        $this->getJson($url)->assertJsonPath('ad', null);
        $this->putJson('/api/sites/'.$i['site']->id, ['name' => 'Site', 'category' => 'news', 'language' => 'az'])->assertOk();
        $this->getJson($url)->assertJsonPath('ad.id', $i['ad']->id);
        $campaign->update(['targeting_json' => ['include' => []]]);
        $this->getJson($url)->assertJsonPath('ad', null);
    }
}
