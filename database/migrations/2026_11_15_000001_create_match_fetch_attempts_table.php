<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per discovered match whose Match details OpenDota has not returned yet.
     * The row is deleted once the match is stored in dota_matches.
     */
    public function up(): void
    {
        Schema::create('match_fetch_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('match_id')->unique();
            $table->unsignedBigInteger('match_seq_num')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->string('state', 16)->default('pending');
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('nudged_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('match_fetch_attempts');
    }
};
