<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A provider booked for a service is free again once that service is gone.
 *
 * Removing a service, its day or the experience it came with only emptied
 * trip_day_service_id, so the date stayed booked for nobody and the provider
 * could not be put on another trip that day. The booking now goes with the
 * service, whichever way the service is removed. Manual and iCal blocks carry
 * no service and are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sp_availability')
            ->where('source', 'trip_assignment')
            ->whereNull('trip_day_service_id')
            ->delete();

        Schema::table('sp_availability', function (Blueprint $table) {
            $table->dropForeign(['trip_day_service_id']);
            $table->foreign('trip_day_service_id')->references('id')->on('trip_day_services')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sp_availability', function (Blueprint $table) {
            $table->dropForeign(['trip_day_service_id']);
            $table->foreign('trip_day_service_id')->references('id')->on('trip_day_services')->nullOnDelete();
        });
    }
};
