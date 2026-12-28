<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['campaigns' => ['spent'], 'publishers' => ['balance', 'total_earned'], 'advertisers' => ['balance', 'total_spent']] as $table => $fields) {
            Schema::table($table, function (Blueprint $t) use ($fields) {
                foreach ($fields as $field) {
                    $t->decimal($field, 21, 9)->default(0)->change();
                }
            });
        }
        Schema::create('ad_charges', function (Blueprint $t) {
            $t->id();
            $t->uuid('delivery_id')->unique();
            $t->string('kind', 12);
            foreach (['advertiser', 'publisher', 'campaign', 'ad_unit', 'ad'] as $key) {
                $t->unsignedBigInteger($key.'_id');
                $t->index([$key.'_id', 'created_at']);
            }
            $t->decimal('cost', 21, 9);
            $t->decimal('net', 21, 9);
            $t->timestamp('created_at');
        });
        Schema::create('slot_activity', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->unsignedBigInteger('ad_unit_id');
            $t->unsignedBigInteger('ad_id')->default(0);
            foreach (['requests', 'fills', 'renders', 'views'] as $metric) {
                $t->unsignedBigInteger($metric)->default(0);
            }
            $t->timestamp('last_render')->nullable();
            $t->unique(['ad_unit_id', 'day', 'ad_id']);
        });
        Schema::create('publisher_blocks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('publisher_id');
            $t->string('domain');
            $t->unique(['publisher_id', 'domain']);
        });
        Schema::create('report_epochs', function (Blueprint $t) {
            $t->id();
            $t->timestamp('started_at');
        });
        DB::table('report_epochs')->insert(['started_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('ad_charges')->exists()) {
            throw new RuntimeException('Retain the charge history. Roll back application code only.');
        }
        foreach (['report_epochs', 'publisher_blocks', 'slot_activity', 'ad_charges'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['campaigns' => ['spent'], 'publishers' => ['balance', 'total_earned'], 'advertisers' => ['balance', 'total_spent']] as $table => $fields) {
            Schema::table($table, function (Blueprint $t) use ($fields) {
                foreach ($fields as $field) {
                    $t->decimal($field, 12, 2)->default(0)->change();
                }
            });
        }
    }
};
