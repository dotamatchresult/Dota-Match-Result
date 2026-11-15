<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * 'deferred': Parse stopped by the OpenDota quota/breaker, retried later (not failed).
     * 'skipped': no Parse wanted (old backfilled loss). Neither blocks the challenge review.
     */
    public function up(): void
    {
        Schema::table('dota_matches', function (Blueprint $table) {
            $table->enum('parse_status', ['pending', 'parsing', 'parsed', 'failed', 'deferred', 'skipped'])
                ->nullable()
                ->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('dota_matches')->whereIn('parse_status', ['deferred', 'skipped'])->update(['parse_status' => 'failed']);

        Schema::table('dota_matches', function (Blueprint $table) {
            $table->enum('parse_status', ['pending', 'parsing', 'parsed', 'failed'])
                ->nullable()
                ->change();
        });
    }
};
