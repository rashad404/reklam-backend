<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_publishers_become_sites_and_placements_attach_to_them(): void
    {
        $migration = require database_path('migrations/2026_10_17_000001_create_sites.php');
        $migration->down();
        $now = now();
        $trusted = DB::table('publishers')->insertGetId(['user_id' => User::factory()->create()->id, 'website_url' => 'https://livescore.example', 'website_name' => 'Livescore', 'status' => 'approved', 'verified_at' => $now, 'approved_at' => $now, 'verification_token' => 'kept', 'balance' => 0, 'total_earned' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $pending = DB::table('publishers')->insertGetId(['user_id' => User::factory()->create()->id, 'website_url' => 'https://new.example', 'website_name' => 'New', 'status' => 'pending', 'balance' => 0, 'total_earned' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $unit = fn ($publisher, $url, $deleted = null) => DB::table('ad_units')->insertGetId(['publisher_id' => $publisher, 'name' => 'Unit', 'ad_format' => 'text', 'website_url' => $url, 'status' => 'active', 'deleted_at' => $deleted, 'created_at' => $now, 'updated_at' => $now]);
        $football = $unit($trusted, 'https://www.football.example/live');
        $footballTwo = $unit($trusted, 'https://football.example');
        $archived = $unit($trusted, 'https://news.example', $now);
        $untrusted = $unit($pending, 'https://elsewhere.example');

        $migration->up();

        $sites = DB::table('sites')->where('publisher_id', $trusted)->orderBy('id')->get()->keyBy('host');
        $this->assertSame(['livescore.example', 'football.example', 'news.example'], $sites->keys()->all());
        $this->assertSame('kept', $sites['livescore.example']->verification_token);
        $this->assertSame('approved', $sites['football.example']->status);
        $this->assertNotNull($sites['football.example']->verified_at);
        $this->assertSame($sites['football.example']->id, DB::table('ad_units')->find($football)->site_id);
        $this->assertSame($sites['football.example']->id, DB::table('ad_units')->find($footballTwo)->site_id);
        $this->assertSame($sites['news.example']->id, DB::table('ad_units')->find($archived)->site_id);
        $elsewhere = DB::table('sites')->where('host', 'elsewhere.example')->first();
        $this->assertSame('pending', $elsewhere->status);
        $this->assertNull($elsewhere->verified_at);
        $this->assertSame($elsewhere->id, DB::table('ad_units')->find($untrusted)->site_id);
    }
}
