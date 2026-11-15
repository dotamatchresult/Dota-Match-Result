<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Quota and circuit-breaker state per external provider. Kept in the DB, not the
     * cache, because Setting::clearCache() flushes the whole cache.
     */
    public function up(): void
    {
        Schema::create('provider_circuits', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32)->unique();
            $table->integer('remaining_day')->nullable();
            $table->integer('remaining_minute')->nullable();
            $table->timestamp('quota_observed_at')->nullable();
            $table->string('state', 16)->default('closed');
            $table->timestamp('open_until')->nullable();
            $table->string('open_reason', 32)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('provider_circuits');
    }
};
