<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Experience extends Model
{
    /**
     * The one category sold by the room rather than by the head - a remote
     * homestay, a heritage house, a boutique property. Its price lives in
     * experience_room_rates (occupancy × meal plan), not in
     * base_cost_per_person, so it needs its own answer to "from how much?".
     */
    public const CATEGORY_STAY = 'Experiential accommodation';

    protected $fillable = [
        'hlh_id', 'owner_provider_id', 'owner_type',
        'region_id', 'regenerative_project_id', 'name', 'slug', 'type', 'category',
        'short_description', 'long_description', 'unique_description', 'cultural_context',
        'duration_type', 'duration_hours', 'duration_days', 'duration_nights',
        'start_time', 'end_time', 'includes_accommodation', 'accommodation_category',
        'total_rooms', 'total_guests',
        'includes_meals_breakfast', 'includes_meals_lunch', 'includes_meals_dinner',
        'includes_guide', 'includes_transport',
        'start_latitude', 'start_longitude', 'end_latitude', 'end_longitude', 'area',
        'trekking_required', 'road_seasonal_closure', 'altitude_max', 'altitude_min',
        'difficulty_level', 'fitness_requirements', 'age_min', 'age_max',
        'group_size_min', 'group_size_max', 'weather_dependency',
        'cultural_sensitivities', 'environmental_constraints',
        'best_seasons', 'available_months', 'restricted_months', 'unavailable_months', 'seasonality_notes',
        'base_cost_per_person', 'price_currency', 'markup_percent', 'cost_accommodation', 'cost_logistics', 'cost_guide',
        'cost_activities', 'cost_other', 'seasonal_price_variation', 'single_supplement',
        'osps_involved', 'osp_services',
        'traveller_bring_list', 'clothing_recommendations', 'health_notes',
        'connectivity_notes', 'cultural_etiquette',
        'operational_risks', 'past_issues', 'backup_options', 'emergency_notes',
        'card_image', 'gallery', 'is_active', 'sort_order',
        'approval_status', 'submitted_at', 'submitted_by',
        'approved_at', 'approved_by', 'rejection_reason',
        'pending_changes', 'pending_submitted_at', 'pending_submitted_by',
    ];

    protected function casts(): array
    {
        return [
            'includes_accommodation' => 'boolean',
            'includes_meals_breakfast' => 'boolean',
            'includes_meals_lunch' => 'boolean',
            'includes_meals_dinner' => 'boolean',
            'includes_guide' => 'boolean',
            'includes_transport' => 'boolean',
            'trekking_required' => 'boolean',
            'road_seasonal_closure' => 'boolean',
            'osps_involved' => 'boolean',
            'is_active' => 'boolean',
            'best_seasons' => 'array',
            'available_months' => 'array',
            'restricted_months' => 'array',
            'unavailable_months' => 'array',
            'seasonal_price_variation' => 'array',
            'osp_services' => 'array',
            'gallery' => 'array',
            'base_cost_per_person' => 'decimal:2',
            'markup_percent' => 'decimal:2',
            'duration_hours' => 'decimal:2',
            // Integers, so the API answers with the same type whichever way the
            // row was filed. A JSON save returned 3 and a multipart save (what
            // the app sends the moment a photo is attached) returned "3", and
            // the app parsed one shape only.
            'region_id' => 'integer',
            'duration_days' => 'integer',
            'duration_nights' => 'integer',
            'altitude_min' => 'integer',
            'altitude_max' => 'integer',
            'age_min' => 'integer',
            'age_max' => 'integer',
            'group_size_min' => 'integer',
            'group_size_max' => 'integer',
            'total_rooms' => 'integer',
            'total_guests' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'pending_changes' => 'array',
            'pending_submitted_at' => 'datetime',
        ];
    }

    /**
     * Columns that belong to HECO and the host, not to the public.
     *
     * The cost breakdown and the markup are how the quoted price is arrived at -
     * publishing them hands a reader the host's net rate and HECO's margin. The
     * risk and review notes are internal working notes. None of it is read by
     * anything traveller-facing, which reads price_from instead.
     */
    public const INTERNAL_COLUMNS = [
        'cost_accommodation', 'cost_logistics', 'cost_guide', 'cost_activities', 'cost_other',
        'markup_percent', 'seasonal_price_variation', 'single_supplement',
        'operational_risks', 'past_issues', 'backup_options', 'emergency_notes',
        'rejection_reason', 'pending_changes', 'pending_submitted_by', 'submitted_by', 'approved_by',
    ];

    /** Sold by the room, not by the head. */
    public function isStay(): bool
    {
        return $this->category === self::CATEGORY_STAY;
    }

    /**
     * Whether this runs across the dates a trip is travelling.
     *
     * The months an experience runs are on the listing and nothing read them.
     * A Spiti kitchen that runs May to October went onto a trip travelling in
     * November without a word, and it was the AI review - not the system -
     * that noticed. A traveller would have found out on the day.
     *
     * @return string|null what is wrong, in a sentence, or null if nothing is
     */
    public function seasonClash(?\Carbon\Carbon $start, ?\Carbon\Carbon $end = null): ?string
    {
        if (! $start) {
            return null;
        }

        // Every month the trip touches, from its first day to its last.
        $months = [];
        $cursor = $start->copy()->startOfMonth();
        $last = ($end ?: $start)->copy()->startOfMonth();
        while ($cursor->lte($last) && count($months) < 24) {
            $months[] = (int) $cursor->month;
            $cursor->addMonth();
        }

        $asInts = fn ($v) => collect((array) $v)->map(fn ($m) => (int) $m)->filter()->all();
        $unavailable = $asInts($this->unavailable_months);
        $available = $asInts($this->available_months);
        $name = fn (int $m) => \Carbon\Carbon::create(null, $m, 1)->format('F');

        foreach ($months as $m) {
            if (in_array($m, $unavailable, true)) {
                return "{$this->name} does not run in {$name($m)}.";
            }
        }

        // An empty list means nobody said, which is not the same as "never".
        if ($available) {
            $outside = array_values(array_diff($months, $available));
            if ($outside) {
                $runs = implode(', ', array_map($name, $available));
                $asked = implode(' and ', array_map($name, $outside));
                return "{$this->name} runs in {$runs}. This trip travels in {$asked}.";
            }
        }

        return null;
    }

    /**
     * Carry the cheapest room rate on a list query so price_from can answer
     * without fetching rates one card at a time.
     *
     * A rate of 0 means "on request", not free, so it is not a candidate for
     * the "from" price. This scope and the accessor's fallback have to agree on
     * that, which is why the rule lives here rather than at each call site.
     */
    public function scopeWithRoomRateFrom($query)
    {
        return $query->withMin(
            ['roomRates as room_rates_min_price' => fn ($q) => $q->where('price', '>', 0)],
            'price',
        );
    }

    /**
     * The headline price for a card: amount plus the unit it is charged in.
     *
     * A stay quotes the cheapest room it offers, per night. Everything else
     * quotes per person - base_cost_per_person already holds the cheapest slab
     * (saveExperience keeps them in lockstep), so no relation is needed.
     *
     * Returns null when there is no price to show, which is what the views
     * already treat as "say nothing" rather than printing a zero.
     */
    public function getPriceFromAttribute(): ?array
    {
        if (!$this->isStay()) {
            // Margin included: this is the number on a card a traveller reads.
            $amount = $this->travellerPriceFrom();
            return $amount > 0
                ? ['amount' => $amount, 'unit' => 'per person', 'currency' => $this->price_currency ?: 'INR']
                : null;
        }

        // Prefer the aggregate a list query added with withRoomRateFrom(), so a
        // page of stays does not fire one query per card.
        $cheapest = $this->room_rates_min_price
            ?? ($this->relationLoaded('roomRates')
                ? $this->roomRates->where('price', '>', 0)->min('price')
                : $this->roomRates()->where('price', '>', 0)->min('price'));

        // Marked up like every other price a traveller reads. This branch used
        // to hand back the host's own rate untouched, so a stay was the one
        // listing on the site quoted at cost.
        $cheapest = $cheapest > 0 ? $cheapest * (1 + $this->effectiveMarkupPercent() / 100) : 0;

        return $cheapest > 0
            ? ['amount' => (float) $cheapest, 'unit' => 'per night', 'currency' => $this->price_currency ?: 'INR']
            : null;
    }

    /**
     * What a stay costs a party for the whole visit, markup included.
     *
     * A stay is sold by the room, so the price depends on how many rooms the
     * party needs and how many nights they are here, not on a per-person rate.
     * Each rate in the grid is tried and the cheapest total wins: a party of
     * three is better off in one triple than in two doubles, and the grid is
     * where that is decided.
     *
     * Returns 0 when the listing is not a stay or has no priced room, which is
     * what the caller treats as "nothing to charge".
     */
    /**
     * How many rooms a party takes at this stay.
     *
     * The same answer the price is built from: whichever rate costs least in
     * total is the one they are booked into, so the rooms held must be that
     * rate's rooms and not some other count.
     */
    public function roomsNeededFor(int $heads): int
    {
        if (! $this->isStay()) {
            return 0;
        }

        $rates = ($this->relationLoaded('roomRates') ? $this->roomRates : $this->roomRates()->get())
            ->where('price', '>', 0);

        if ($rates->isEmpty()) {
            return 1;
        }

        $chosen = $rates->sortBy(fn (ExperienceRoomRate $r) => $r->costFor($heads, 1))->first();

        return max((int) ceil(max($heads, 1) / max($chosen->seats(), 1)), 1);
    }

    public function stayCostFor(int $heads, ?int $nights = null, bool $withMarkup = true): int
    {
        if (! $this->isStay()) {
            return 0;
        }

        $nights = $nights ?: max((int) $this->duration_nights, (int) $this->duration_days - 1, 1);
        $rates = $this->relationLoaded('roomRates') ? $this->roomRates : $this->roomRates()->get();
        $rates = $rates->where('price', '>', 0);

        if ($rates->isEmpty()) {
            return 0;
        }

        $best = $rates->map(fn (ExperienceRoomRate $r) => $r->costFor($heads, $nights))->min();

        return (int) round($withMarkup
            ? $best * (1 + $this->effectiveMarkupPercent() / 100)
            : $best);
    }

    public function hlh()
    {
        return $this->belongsTo(ServiceProvider::class, 'hlh_id');
    }

    /**
     * The HLH host who authored this experience and may edit it.
     * See the add_owner_provider_to_experiences_table migration.
     */
    public function ownerProvider()
    {
        return $this->belongsTo(ServiceProvider::class, 'owner_provider_id');
    }

    /**
     * The experiences a host may see and work on.
     *
     * A listing carries two providers: hlh_id is who delivers it, and
     * owner_provider_id is who wrote it. A host filing their own fills both; HCT
     * creating one from the admin side fills only hlh_id. Reading the second
     * alone meant a host could not see, let alone edit, the trek they actually
     * run, because somebody at HECO had typed it in for them. Four of the six
     * listings on this database were invisible to their own host.
     *
     * The rest of the code already answers "whose is this" with
     * `owner_provider_id ?: hlh_id`: invoicing does, and so does the list of
     * trips a host is shown. This is that same answer, in the two places that
     * were still asking a narrower question.
     */
    public function scopeOwnedBy($query, int $providerId)
    {
        return $query->where(function ($q) use ($providerId) {
            $q->where('owner_provider_id', $providerId)
              ->orWhere(function ($q2) use ($providerId) {
                  $q2->whereNull('owner_provider_id')->where('hlh_id', $providerId);
              });
        });
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Anything sitting in HCT's review queue: a brand-new submission, or a
     * live experience with an edit parked against it.
     */
    public function scopePending($query)
    {
        return $query->where(function ($q) {
            $q->where('approval_status', 'pending')
              ->orWhereNotNull('pending_changes');
        });
    }

    /**
     * Anything HCT may still say yes to.
     *
     * Wider than `pending` by one status: a listing already turned down. Approve
     * and reject both scoped to `pending`, so the moment one was rejected it
     * left that set and nothing could be done with it again - not by HCT, who
     * had only a red banner and no button, and not by the host, whose edits
     * saved happily and left the status exactly where it was. A rejection was a
     * one-way door, which is not what a review is.
     */
    public function scopeAwaitingDecision($query)
    {
        return $query->where(function ($q) {
            $q->whereIn('approval_status', ['pending', 'rejected'])
              ->orWhereNotNull('pending_changes');
        });
    }

    /** A live experience with an unreviewed revision waiting. */
    public function hasPendingChanges(): bool
    {
        return !empty($this->pending_changes);
    }

    /**
     * Surfaced to the portal and the app so a live experience can be shown as
     * "changes under review" without shipping the whole parked payload.
     */
    /**
     * price_from travels with every listing so the eight places that render a
     * headline price do not each re-derive it - and so a stay does not fall
     * through to base_cost_per_person, which is 0 for it.
     */
    protected $appends = ['has_pending_changes', 'price_from'];

    public function getHasPendingChangesAttribute(): bool
    {
        return $this->hasPendingChanges();
    }

    /**
     * Reviewed and live. Anything traveller-facing must go through this -
     * `is_active` alone would also match experiences nobody has approved.
     */
    public function scopeLive($query)
    {
        return $query->where('approval_status', 'approved')->where('is_active', true);
    }

    public function isPending(): bool
    {
        return $this->approval_status === 'pending';
    }

    public function region()
    {
        return $this->belongsTo(Region::class);
    }

    public function regenerativeProject()
    {
        return $this->belongsTo(RegenerativeProject::class);
    }

    public function days()
    {
        return $this->hasMany(ExperienceDay::class)->orderBy('day_number');
    }

    public function priceSlabs()
    {
        return $this->hasMany(ExperiencePriceSlab::class)->orderBy('min_persons');
    }

    /**
     * Optional extras a host hangs off the main experience - a village walk, a
     * cooking class, birdwatching. The client's reason for them: it "gives
     * travellers much more flexibility while encouraging HLHs to showcase
     * everything they have to offer instead of creating many separate
     * experiences" - which also keeps them under the listing cap.
     */
    public function addons()
    {
        return $this->hasMany(ExperienceAddon::class)->orderBy('sort_order');
    }

    /**
     * The pricing grid for an experiential stay - occupancy × meal plan. Empty
     * for the other two categories, which price per person instead.
     */
    public function roomRates()
    {
        return $this->hasMany(ExperienceRoomRate::class)->orderBy('sort_order');
    }

    /**
     * Saved but never submitted. A draft is invisible to travellers and absent
     * from HCT's review queue - scopePending() only matches pending rows and
     * parked revisions, so nothing extra is needed to keep drafts out of it.
     */
    public function isDraft(): bool
    {
        return $this->approval_status === 'draft';
    }

    /**
     * Per-person selling price for a party of $pax (req 3.2). Picks the slab with
     * the largest min_persons <= $pax (so min_persons=6 serves "6+"). Falls back
     * to base_cost_per_person when the experience has no slabs configured, so
     * legacy experiences keep pricing exactly as before.
     */
    /**
     * What HECO adds to this experience before a traveller sees the price.
     *
     * Set here or nowhere. Nothing set means the host's price IS the price the
     * traveller is quoted, which is the plainest reading of it and the one that
     * cannot surprise anybody: no percentage arrives from a setting somewhere
     * else that nobody remembered to look at.
     */
    public function effectiveMarkupPercent(): float
    {
        return (float) ($this->markup_percent ?: 0);
    }

    /**
     * The per-person price a TRAVELLER pays, margin included.
     *
     * Everything traveller-facing asks this rather than reading the columns:
     * the card's "from" price, the trip pricing panel, the guest timeline, the
     * calculator. The raw figure is what the host is owed and what HCT edits,
     * and it is never what is quoted.
     */
    public function travellerPricePerPerson(int $pax = 1): float
    {
        $raw = $this->hostPricePerPerson($pax);

        return $raw > 0 ? $raw * (1 + $this->effectiveMarkupPercent() / 100) : 0.0;
    }

    /**
     * What the HOST is owed per person, before HECO's margin.
     *
     * The same figure the traveller's price is built from, stopped one step
     * earlier. It is what goes on the host's invoice: they are paid their own
     * price, and the margin never reaches them.
     */
    public function hostPricePerPerson(int $pax = 1): float
    {
        $raw = $this->slabPricePerPerson($pax);

        if ($raw <= 0) {
            // Older experiences carry no slabs: the headline, then the parts.
            $raw = (float) ($this->base_cost_per_person
                ?: ($this->cost_accommodation + $this->cost_logistics + $this->cost_guide
                    + $this->cost_activities + $this->cost_other));
        }

        return max($raw, 0);
    }

    /**
     * The least a traveller can pay per person, margin included - the "from"
     * on a card, and the only per-person figure shown before a party size is
     * known.
     *
     * It is the cheapest slab, which is also what saveExperience stores in
     * base_cost_per_person: "when slabs are set, the cheapest per-person (the
     * 'from' price on cards)". The card used to ask for the price of a party of
     * one instead, and slabs run the other way - fewer travellers cost more
     * each - so a listing at 2+ ₹14,500 / 4+ ₹12,500 / 6+ ₹11,000 advertised
     * "from ₹14,500", a figure dearer than every price it actually charges.
     */
    public function travellerPriceFrom(): float
    {
        $cheapest = (float) ($this->priceSlabs->where('price_per_person', '>', 0)->min('price_per_person') ?: 0);

        if ($cheapest <= 0) {
            $cheapest = (float) ($this->base_cost_per_person
                ?: ($this->cost_accommodation + $this->cost_logistics + $this->cost_guide
                    + $this->cost_activities + $this->cost_other));
        }

        return $cheapest > 0 ? $cheapest * (1 + $this->effectiveMarkupPercent() / 100) : 0.0;
    }

    /**
     * The price a trip of this size is charged at, in the shape of price_from.
     *
     * price_from is the cheapest slab, which is right on a card before anybody
     * knows the party. Inside a trip it is not: one traveller was shown the
     * rate for four beside a total worked out at the rate for one.
     *
     * A stay is sold by the room, so its "from" price is still the answer.
     */
    public function priceForGroup(int $groupSize): ?array
    {
        if ($this->isStay()) {
            return $this->price_from;
        }

        $amount = $this->travellerPricePerPerson($groupSize);

        return $amount > 0
            ? ['amount' => $amount, 'unit' => 'per person', 'currency' => $this->price_currency ?: 'INR']
            : null;
    }

    /**
     * When one day of this experience runs, as [start, end] in H:i.
     *
     * The day's own times, or the listing's when the day has none. The two are
     * never mixed, so a start from one is not paired with an end from the
     * other. Null means nobody has said.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function timesForDay(?ExperienceDay $day): array
    {
        $source = $day?->start_time ? $day : $this;
        $short = fn (?string $time) => $time ? substr($time, 0, 5) : null;

        return [$short($source->start_time), $short($source->end_time)];
    }

    public function slabPricePerPerson(int $pax): float
    {
        $pax = max($pax, 1);
        $slab = $this->priceSlabs
            ->where('min_persons', '<=', $pax)
            ->sortByDesc('min_persons')
            ->first();

        if ($slab) {
            return (float) $slab->price_per_person;
        }

        // No slab at/below pax - use the smallest configured slab if any, else base.
        $smallest = $this->priceSlabs->sortBy('min_persons')->first();
        return $smallest ? (float) $smallest->price_per_person : (float) $this->base_cost_per_person;
    }

    public function tripDayExperiences()
    {
        return $this->hasMany(TripDayExperience::class);
    }

    public function tripSelectedExperiences()
    {
        return $this->hasMany(TripSelectedExperience::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function averageRating(): ?float
    {
        return $this->reviews()->avg('rating');
    }
}
