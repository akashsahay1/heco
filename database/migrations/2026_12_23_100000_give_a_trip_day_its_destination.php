<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a day ends and the night is spent.
 *
 * The previous CRM had From - To on every day. A day now names its
 * destination; where it starts from is the destination of the day before
 * (HECO's feedback, 2026-12-23).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_days', function (Blueprint $table) {
            $table->string('destination')->nullable()->after('date');
        });
    }

    public function down(): void
    {
        Schema::table('trip_days', function (Blueprint $table) {
            $table->dropColumn('destination');
        });
    }
};
