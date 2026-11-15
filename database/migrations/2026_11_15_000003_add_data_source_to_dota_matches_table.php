<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Marks how a row was inserted: 'opendota' (matches:check) or 'backfill' (matches:backfill).
     * Existing rows stay null.
     */
    public function up(): void
    {
        Schema::table('dota_matches', function (Blueprint $table) {
            $table->string('data_source', 16)->nullable()->after('members');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dota_matches', function (Blueprint $table) {
            $table->dropColumn('data_source');
        });
    }
};
