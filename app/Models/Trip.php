<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Observers\TripObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;

#[ObservedBy([TripObserver::class])]
class Trip extends Model
{
    protected $fillable = [
        'trip_id', 'user_id', 'trip_name', 'status', 'stage', 'itinerary_hidden', 'traveller_origin',
        'adults', 'children', 'infants', 'start_date', 'end_date',
        'start_location', 'end_location', 'anchor_point', 'pickup_preference',
        'pickup_location', 'pickup_time',
        'drop_location', 'drop_time', 'travel_legs', 'operations_notes',
        'accommodation_comfort', 'accommodation_provider_id', 'accommodation_pricing_id',
        'vehicle_comfort', 'vehicle_provider_id', 'vehicle_pricing_id',
        'guide_preference', 'guide_provider_id', 'guide_pricing_id',
        'travel_pace', 'budget_sensitivity', 'budget_notes', 'other_preferences',
        'transport_cost', 'accommodation_cost', 'guide_cost', 'activity_cost', 'extra_day_cost', 'other_cost', 'total_cost', 'experience_cost',
        'margin_rp_percent', 'margin_rp_amount', 'margin_hrp_percent', 'margin_hrp_amount',
        'commission_hct_percent', 'commission_hct_amount', 'regenerative_project_id',
        'subtotal', 'gst_amount', 'final_price',
        'ai_raw_response', 'general_notes',
        // How it was cancelled, and the traveller's credit (answers, 2026-11-12, Q4).
        'cancel_type', 'cancel_reason', 'cancelled_at', 'refund_amount', 'credit_kept', 'credit_used',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'itinerary_hidden' => 'boolean',
            'other_preferences' => 'array',
            'travel_legs' => 'array',
            'transport_cost' => 'decimal:2',
            'accommodation_cost' => 'decimal:2',
            'guide_cost' => 'decimal:2',
            'activity_cost' => 'decimal:2',
            'extra_day_cost' => 'decimal:2',
            'other_cost' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'experience_cost' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'gst_amount' => 'decimal:2',
            'final_price' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'refund_amount' => 'decimal:2',
            'credit_kept' => 'decimal:2',
            'credit_used' => 'decimal:2',
        ];
    }

    /**
     * Credit this traveller has with HECO and has not yet used: what was kept
     * from their cancelled or postponed trips, less what has gone off the
     * price of others. A trip's own credit_used is left out when $except is
     * given, so it can be worked out again for that trip.
     */
    public static function creditAvailableFor(int $userId, ?int $except = null): float
    {
        $trips = static::where('user_id', $userId);
        $kept = (float) (clone $trips)->sum('credit_kept');
        $used = (float) (clone $trips)->when($except, fn ($q) => $q->where('id', '!=', $except))->sum('credit_used');

        return max(0, round($kept - $used, 2));
    }

    /** What a travel leg can be by, as stored and as read. */
    public const TRAVEL_MODES = ['flight' => 'Flight', 'train' => 'Train', 'bus' => 'Bus', 'other' => 'Other'];

    /**
     * The legs one way ('inbound' or 'outbound') in one line, for somebody who
     * has to meet the group: "DEL - LEH, 02 Jul 2026, 12:20 PM (Flight AI 445)".
     */
    public function travelLine(string $direction): ?string
    {
        $lines = [];
        foreach ($this->travel_legs ?: [] as $leg) {
            if (($leg['direction'] ?? '') !== $direction) {
                continue;
            }
            $when = array_filter([
                $leg['route'] ?? null,
                ! empty($leg['date']) ? \Carbon\Carbon::parse($leg['date'])->format('d M Y') : null,
                ! empty($leg['time']) ? \Carbon\Carbon::parse($leg['time'])->format('g:i A') : null,
            ]);
            $by = trim((self::TRAVEL_MODES[$leg['mode'] ?? ''] ?? '') . ' ' . ($leg['number'] ?? ''));
            $lines[] = trim(implode(', ', $when) . ($by !== '' ? ' (' . $by . ')' : ''));
        }

        return $lines ? implode('; ', $lines) : null;
    }

    protected static function booted(): void
    {
        // Default traveller_origin (Indian vs foreigner pricing bucket) from the
        // owner's nationality whenever it wasn't set explicitly. Covers every
        // creation path (guest sync, chat, ensureAuthTrip, admin). Stays editable
        // in Trip Manager for edge cases like NRIs or foreign nationals in India.
        static::creating(function (Trip $trip) {
            if (empty($trip->traveller_origin) && $trip->user_id) {
                $origin = User::find($trip->user_id)?->travellerOrigin();
                if ($origin) {
                    $trip->traveller_origin = $origin;
                }
            }
        });

        // The three shares of the total start at whatever the Settings say, on
        // every creation path, and HCT can change any of them per trip afterwards.
        //
        // The columns are NOT NULL with a default of 0.00, so "nobody has said"
        // and "somebody said nothing" look identical once a row exists - which is
        // why CostCalculatorService could never apply the configured figure and
        // every new trip came out at 0% for all three. Deciding it here, before
        // the row exists, is the one moment the difference is still knowable.
        static::creating(function (Trip $trip) {
            $defaults = [
                'margin_rp_percent'      => 'default_rp_margin_percent',
                'margin_hrp_percent'     => 'default_hrp_margin_percent',
                'commission_hct_percent' => 'default_hct_commission_percent',
            ];
            foreach ($defaults as $column => $settingKey) {
                if ($trip->{$column} === null) {
                    $trip->{$column} = (float) Setting::getValue($settingKey, 0);
                }
            }
        });
    }

    /**
     * The next trip number.
     *
     * Taken from the highest number in use, not from the newest row. Those are
     * the same thing only while nothing is ever inserted out of order, and
     * `trip_id` is unique: the moment the newest row is not the highest, this
     * hands back a number that already exists and the insert fails. A trip
     * created by hand is wrapped in a transaction with the traveller's account,
     * so that failure would take the account down with it and leave somebody
     * looking at a screen that did nothing.
     *
     * Read in SQL rather than by sorting strings, because 'HECO-T-0099' sorts
     * above 'HECO-T-0100'.
     */
    public static function generateTripId(): string
    {
        $highest = (int) static::query()
            ->selectRaw('MAX(CAST(RIGHT(trip_id, 4) AS UNSIGNED)) AS n')
            ->value('n');

        return 'HECO-T-' . str_pad($highest + 1, 4, '0', STR_PAD_LEFT);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Chosen accommodation provider (category → provider → price flow). */
    public function accommodationProvider()
    {
        return $this->belongsTo(ServiceProvider::class, 'accommodation_provider_id');
    }

    /** The exact sp_pricing row that fixes the accommodation rate for this trip. */
    public function accommodationPricing()
    {
        return $this->belongsTo(SpPricing::class, 'accommodation_pricing_id');
    }

    /** Chosen transport provider (vehicle type → provider → rate flow). */
    public function vehicleProvider()
    {
        return $this->belongsTo(ServiceProvider::class, 'vehicle_provider_id');
    }

    /** The sp_pricing row recording the chosen transport provider's rate. */
    public function vehiclePricing()
    {
        return $this->belongsTo(SpPricing::class, 'vehicle_pricing_id');
    }

    /** Chosen guide provider (category → provider → price flow). */
    public function guideProvider()
    {
        return $this->belongsTo(ServiceProvider::class, 'guide_provider_id');
    }

    /** The exact sp_pricing row that fixes the guide (per-day) rate for this trip. */
    public function guidePricing()
    {
        return $this->belongsTo(SpPricing::class, 'guide_pricing_id');
    }

    /** Named by HCT on a custom-day trip; it is where the RP margin goes. */
    public function regenerativeProject()
    {
        return $this->belongsTo(RegenerativeProject::class);
    }

    public function tripRegions()
    {
        return $this->hasMany(TripRegion::class);
    }

    public function regions()
    {
        return $this->belongsToMany(Region::class, 'trip_regions');
    }

    public function tripDays()
    {
        return $this->hasMany(TripDay::class)->orderBy('day_number');
    }

    /**
     * Whether this person may not see the trip's days, price or PDF yet: HCT
     * is still building it. HCT itself always sees it.
     */
    public function hiddenFrom(?User $user): bool
    {
        return (bool) $this->itinerary_hidden && ! ($user && $user->isHct());
    }

    /**
     * HCT wrote at least one of this trip's days by hand (a custom day). The
     * traveller sees and pays for such a trip but does not rebuild it: adding,
     * removing or regenerating days, or pinning their own providers, would
     * undo what HCT priced.
     */
    public function isHctBuilt(): bool
    {
        return $this->tripDays()->where('day_type', TripDay::TYPE_CUSTOM)->exists();
    }

    public function selectedExperiences()
    {
        return $this->hasMany(TripSelectedExperience::class);
    }

    /**
     * Every experience on this trip, by whichever door it arrived through.
     *
     * There are two, and they write to different tables. A traveller picking
     * one on the site writes trip_selected_experiences; HCT dropping one onto a
     * day in the Trip Manager writes trip_day_experiences. Neither table alone
     * is the answer to "what is on this trip".
     *
     * Reading only the traveller's table was the same fault three times over.
     * The calculator charged the traveller from the days, so a trip built in
     * the admin panel was billed correctly - while invoiceExperienceHosts()
     * owed its host nothing, bookStayRooms() held no rooms for a stay, and the
     * host could not see the trip they were hosting. The money came in and the
     * person doing the work was, on paper, owed none of it.
     *
     * Every one of those asks here now.
     */
    public function experienceIds(): \Illuminate\Support\Collection
    {
        $onJourney = TripSelectedExperience::where('trip_id', $this->id)
            ->pluck('experience_id');

        $onDays = TripDayExperience::query()
            ->join('trip_days', 'trip_days.id', '=', 'trip_day_experiences.trip_day_id')
            ->where('trip_days.trip_id', $this->id)
            ->pluck('trip_day_experiences.experience_id');

        return $onJourney->merge($onDays)->unique()->values();
    }

    public function lead()
    {
        return $this->hasOne(Lead::class);
    }

    public function travellerPayments()
    {
        return $this->hasMany(TravellerPayment::class);
    }

    public function spPayments()
    {
        return $this->hasMany(SpPayment::class);
    }

    public function aiConversations()
    {
        return $this->hasMany(AiConversation::class)->orderBy('created_at');
    }

    public function supportRequests()
    {
        return $this->hasMany(SupportRequest::class);
    }

    /**
     * The regions a trip touches, taken from wherever its experiences are.
     *
     * An experience reaches a trip by two doors and they write to different
     * tables. A traveller picking one on the site writes trip_selected_experiences;
     * HCT dropping one onto a day in the Trip Manager writes trip_day_experiences.
     * Reading only the first meant a trip built entirely in the admin panel
     * never got a region - so "Who Is On This Trip" said "No region yet" above
     * an experience that plainly had one, and invoiceRegionalPartner() returned
     * early on an empty region list. The HRP margin was charged to the traveller
     * and invoiced to nobody, which is fault B6 coming back through the other door.
     */
    public function syncRegions(): void
    {
        $onJourney = TripSelectedExperience::where('trip_id', $this->id)
            ->join('experiences', 'experiences.id', '=', 'trip_selected_experiences.experience_id')
            ->whereNotNull('experiences.region_id')
            ->pluck('experiences.region_id');

        $onDays = TripDayExperience::query()
            ->join('trip_days', 'trip_days.id', '=', 'trip_day_experiences.trip_day_id')
            ->join('experiences', 'experiences.id', '=', 'trip_day_experiences.experience_id')
            ->where('trip_days.trip_id', $this->id)
            ->whereNotNull('experiences.region_id')
            ->pluck('experiences.region_id');

        $wanted = $onJourney->merge($onDays)->unique()->values()->all();

        // A region HCT chose stays: a trip built from custom days has no
        // experience to read one from, and wiping it here undid their choice.
        TripRegion::where('trip_id', $this->id)
            ->where('added_by', '!=', TripRegion::ADDED_BY_HCT)
            ->when($wanted, fn ($q) => $q->whereNotIn('region_id', $wanted))
            ->delete();

        foreach ($wanted as $regionId) {
            TripRegion::firstOrCreate(['trip_id' => $this->id, 'region_id' => $regionId]);
        }
    }
}
