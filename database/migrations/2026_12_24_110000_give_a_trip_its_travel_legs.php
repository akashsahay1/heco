<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The flights and trains a group arrives and leaves by, as many as there are.
 *
 * One pickup and one drop could not hold a real group's travel (HECO's
 * feedback, 2026-12-24): last year's had five flights. The old columns stay,
 * so what was written in them is not lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->json('travel_legs')->nullable()->after('drop_time');
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->dropColumn('travel_legs');
        });
    }
};
