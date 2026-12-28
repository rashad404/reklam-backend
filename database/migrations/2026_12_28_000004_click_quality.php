<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('click_reviews', function (Blueprint $t) {
            $t->id();
            $t->uuid('delivery_id')->unique();
            $t->unsignedBigInteger('click_id')->unique();
            $t->unsignedBigInteger('publisher_id');
            $t->uuid('page_id')->nullable();
            $t->unsignedBigInteger('price');
            $t->string('mode', 12);
            $t->boolean('same_browser');
            $t->string('status', 16)->default('pending');
            $t->boolean('rendered')->nullable();
            $t->boolean('viewed')->nullable();
            $t->boolean('activated')->nullable();
            $t->boolean('billed')->nullable();
            $t->string('reason', 48)->nullable();
            $t->timestamp('created_at');
            $t->timestamp('reviewed_at')->nullable();
            $t->index(['status', 'created_at']);
            $t->index(['publisher_id', 'page_id', 'created_at']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('click_reviews')->exists()) {
            throw new RuntimeException('Preserve click review evidence.');
        }
        Schema::dropIfExists('click_reviews');
    }
};
