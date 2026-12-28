<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', fn (Blueprint $t) => $t->unsignedBigInteger('replaces_id')->nullable()->index());
        Schema::create('account_openings', function (Blueprint $t) {
            $t->string('entity', 20);
            $t->unsignedBigInteger('entity_id');
            $t->decimal('amount', 21, 9);
            $t->timestamp('recorded_at');
            $t->primary(['entity', 'entity_id']);
        });
        foreach (['advertisers' => 'balance', 'publishers' => 'balance', 'campaigns' => 'spent'] as $table => $field) {
            DB::table('account_openings')->insertUsing(['entity', 'entity_id', 'amount', 'recorded_at'], DB::table($table)->selectRaw("?,id,$field,?", [$table, now()]));
        }
    }

    public function down(): void
    {
        if (DB::table('ads')->whereNotNull('replaces_id')->exists() || DB::table('ad_charges')->exists()) {
            throw new RuntimeException('Keep ledger and revisions.');
        }
        Schema::dropIfExists('account_openings');
        Schema::table('ads', fn (Blueprint $t) => $t->dropColumn('replaces_id'));
    }
};
