<?php

namespace App\Services;

use App\Models\SpAvailability;
use App\Models\ServiceProvider;
use App\Models\Trip;
use App\Services\SpMatchingService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SpAvailabilityService
{
    /**
     * Check if an SP is available for an entire date range.
     */
    public function isAvailable(int $spId, string|Carbon $start, string|Carbon $end): bool
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();

        return !SpAvailability::where('service_provider_id', $spId)
            ->whereBetween('date', [$start, $end])
            ->exists();
    }

    /**
     * Check if an SP is available on a single date.
     */
    public function isAvailableOnDate(int $spId, string|Carbon $date): bool
    {
        return !SpAvailability::where('service_provider_id', $spId)
            ->where('date', Carbon::parse($date)->startOfDay())
            ->exists();
    }

    /**
     * Find SPs available for an entire date range, optionally filtered by region and service type.
     */
    public function findAvailableSps(string|Carbon $start, string|Carbon $end, ?int $regionId = null, ?string $serviceType = null): Collection
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();

        $query = ServiceProvider::where('status', 'approved')
            ->whereDoesntHave('availability', function ($q) use ($start, $end) {
                $q->whereBetween('date', [$start, $end]);
            });

        if ($regionId) {
            $query->where('region_id', $regionId);
        }

        if ($serviceType) {
            // service_providers.services_offered stores Title-case labels (from the
            // SystemList "service_type": "Transport", "Meals", ...), whereas trip
            // service_type columns are lowercase singular. Normalize so the
            // JSON-contains (case-sensitive) actually matches.
            $query->whereJsonContains('services_offered', SpMatchingService::serviceOfferedLabel($serviceType));
        }

        return $query->get();
    }

    /**
     * Find SPs available on a single date.
     */
    public function findAvailableForDate(string|Carbon $date, ?int $regionId = null, ?string $serviceType = null): Collection
    {
        return $this->findAvailableSps($date, $date, $regionId, $serviceType);
    }

    /**
     * Manually block dates for an SP. Refuses to overwrite trip-assignment
     * bookings — those would silently break a confirmed trip if replaced with
     * a manual block. Returns ['blocked' => count, 'conflicts' => [dates]].
     *
     * @return array{blocked:int,conflicts:array<string>}
     */
    public function blockDates(int $spId, array $dates, ?string $notes = null): array
    {
        $blocked = 0;
        $conflicts = [];
        foreach ($dates as $date) {
            $day = Carbon::parse($date)->startOfDay();
            $existing = SpAvailability::where('service_provider_id', $spId)
                ->where('date', $day)
                ->first();
            if ($existing && $existing->source === 'trip_assignment') {
                $conflicts[] = $day->format('Y-m-d');
                continue;
            }
            SpAvailability::updateOrCreate(
                ['service_provider_id' => $spId, 'date' => $day],
                ['status' => 'blocked', 'source' => 'manual', 'notes' => $notes]
            );
            $blocked++;
        }
        return ['blocked' => $blocked, 'conflicts' => $conflicts];
    }

    /**
     * Manually unblock dates (only manual blocks can be unblocked this way).
     */
    public function unblockDates(int $spId, array $dates): int
    {
        return SpAvailability::where('service_provider_id', $spId)
            ->where('source', 'manual')
            ->whereIn('date', array_map(fn($d) => Carbon::parse($d)->startOfDay(), $dates))
            ->delete();
    }

    /**
     * Book an SP for a trip service on a specific date. Throws on conflict.
     */
    public function bookForTrip(int $spId, int $tripId, int $tripDayServiceId, string|Carbon $date): SpAvailability
    {
        $date = Carbon::parse($date)->startOfDay();

        $existing = SpAvailability::where('service_provider_id', $spId)
            ->where('date', $date)
            ->first();

        if ($existing) {
            throw new \RuntimeException(
                "SP #{$spId} is not available on {$date->format('Y-m-d')}: already {$existing->status} ({$existing->source})"
            );
        }

        return SpAvailability::create([
            'service_provider_id' => $spId,
            'date' => $date,
            'status' => 'booked',
            'source' => 'trip_assignment',
            'trip_id' => $tripId,
            'trip_day_service_id' => $tripDayServiceId,
        ]);
    }

    /**
     * Release a booking by trip_day_service_id.
     */
    public function releaseBooking(int $tripDayServiceId): int
    {
        return SpAvailability::where('trip_day_service_id', $tripDayServiceId)
            ->where('source', 'trip_assignment')
            ->delete();
    }

    /**
     * Free every provider a trip had booked, for a trip that is not going ahead.
     */
    public function releaseForTrip(int $tripId): int
    {
        return SpAvailability::where('trip_id', $tripId)
            ->where('source', 'trip_assignment')
            ->delete();
    }

    /**
     * Put a trip's provider bookings on the dates its days now have.
     *
     * All are let go before any is booked again, so a provider on two days
     * running is not refused by their own old booking.
     *
     * @return string[] a sentence per provider who is not free on the new date
     */
    public function moveForTrip(Trip $trip): array
    {
        return DB::transaction(function () use ($trip) {
            $bookings = SpAvailability::with(['tripDayService.tripDay', 'serviceProvider'])
                ->where('trip_id', $trip->id)
                ->where('source', 'trip_assignment')
                ->get();
            $this->releaseForTrip($trip->id);

            $problems = [];
            foreach ($bookings as $booking) {
                $date = $booking->tripDayService?->tripDay?->date;
                if (! $date) continue;

                try {
                    $this->bookForTrip($booking->service_provider_id, $trip->id, $booking->trip_day_service_id, $date);
                } catch (\RuntimeException $e) {
                    $name = $booking->serviceProvider?->name ?: 'The provider';
                    $problems[] = "{$name} is not free on " . Carbon::parse($date)->format('j M Y');
                }
            }

            return $problems;
        });
    }

    /**
     * Get availability data for a month (for calendar display).
     */
    public function getMonthCalendar(int $spId, int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth();

        $blocks = SpAvailability::where('service_provider_id', $spId)
            ->whereBetween('date', [$start, $end])
            ->get();

        $calendar = [];
        foreach (CarbonPeriod::create($start, $end) as $day) {
            $dateStr = $day->format('Y-m-d');
            $block = $blocks->firstWhere('date', $day->startOfDay());
            $calendar[$dateStr] = $block ? [
                'status' => $block->status,
                'source' => $block->source,
                'trip_id' => $block->trip_id,
                'notes' => $block->notes,
            ] : ['status' => 'available'];
        }

        return $calendar;
    }
}
