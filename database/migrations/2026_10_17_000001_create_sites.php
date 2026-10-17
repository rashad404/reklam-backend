<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('publisher_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('url');
            $t->string('host');
            $t->string('status')->default('pending');
            $t->string('verification_token', 64);
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->text('review_reason')->nullable();
            $t->timestamps();
            $t->unique(['publisher_id', 'host']);
            $t->index(['status', 'created_at']);
        });
        Schema::table('ad_units', function (Blueprint $t) {
            $t->foreignId('site_id')->nullable()->after('publisher_id')->constrained()->nullOnDelete();
        });

        // The publisher's registered website becomes its first site. Placement
        // domains become sites too; they inherit trust only from a publisher that
        // is already approved and verified, otherwise they need their own review.
        $now = now();
        $host = fn (?string $url) => preg_replace('/^www\./', '', strtolower(parse_url((string) $url, PHP_URL_HOST) ?? ''));
        foreach (DB::table('publishers')->orderBy('id')->get() as $p) {
            $trusted = $p->status === 'approved' && $p->verified_at;
            $sites = [];
            if ($host($p->website_url)) {
                $sites[$host($p->website_url)] = DB::table('sites')->insertGetId([
                    'publisher_id' => $p->id, 'name' => $p->website_name ?: $host($p->website_url), 'url' => $p->website_url,
                    'host' => $host($p->website_url), 'status' => $p->status, 'verification_token' => $p->verification_token ?: bin2hex(random_bytes(24)),
                    'verified_at' => $p->verified_at, 'approved_at' => $p->approved_at, 'review_reason' => $p->review_reason,
                    'created_at' => $p->created_at ?? $now, 'updated_at' => $now,
                ]);
            }
            foreach (DB::table('ad_units')->where('publisher_id', $p->id)->orderBy('id')->get() as $unit) {
                $h = $host($unit->website_url);
                if (! $h) {
                    continue;
                }
                $sites[$h] ??= DB::table('sites')->insertGetId([
                    'publisher_id' => $p->id, 'name' => $h, 'url' => (parse_url($unit->website_url, PHP_URL_SCHEME) ?: 'https').'://'.$h,
                    'host' => $h, 'status' => $trusted ? 'approved' : $p->status, 'verification_token' => bin2hex(random_bytes(24)),
                    'verified_at' => $trusted ? $now : null, 'approved_at' => $trusted ? $now : null, 'review_reason' => null,
                    'created_at' => $unit->created_at ?? $now, 'updated_at' => $now,
                ]);
                DB::table('ad_units')->where('id', $unit->id)->update(['site_id' => $sites[$h]]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('ad_units', function (Blueprint $t) {
            $t->dropConstrainedForeignId('site_id');
        });
        Schema::dropIfExists('sites');
    }
};
