<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\SpPayment;
use App\Models\Trip;
use App\Models\TravellerPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LeadService
{
    public function createOrGetLead(Trip $trip): Lead
    {
        return $this->leadForNewTrip($trip) ?? Lead::firstOrCreate(
            ['trip_id' => $trip->id],
            [
                'user_id' => $trip->user_id,
                'stage' => 'follow_up',
                'enquiry_date' => now(),
            ]
        );
    }

    /**
     * Every new trip has a lead (HECO's answers, 2026-11-12, Q6: "each new
     * trip creates a lead, or attaches to the contact's existing one").
     *
     * The existing one is a lead still in follow-up for the same person, found
     * by account or by email. A lead holds its first trip; a further trip of
     * the same person is shown on it through the person, so nothing is
     * written. A lead already won or lost was a sale made or missed, and a new
     * trip after it is a new enquiry with a lead of its own.
     *
     * Called for every trip created (TripObserver), after the creating
     * transaction commits, so a trip the team ties to a lead by hand is seen
     * as tied and not given a second one.
     */
    public function leadForNewTrip(Trip $trip): ?Lead
    {
        $own = Lead::where('trip_id', $trip->id)->first();
        if ($own) {
            return $own;
        }

        $traveller = $trip->user;
        if (! $traveller || $traveller->user_role !== 'traveller') {
            return null;
        }
        $email = strtolower(trim((string) $traveller->email));

        $open = Lead::where('stage', 'follow_up')
            ->where(function ($q) use ($traveller, $email) {
                $q->where('user_id', $traveller->id);
                if ($email !== '') {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            })
            ->orderByRaw('trip_id IS NULL DESC')
            ->orderBy('id')
            ->first();

        if ($open) {
            if (! $open->trip_id) {
                $open->update(['trip_id' => $trip->id, 'user_id' => $traveller->id]);
            }
            return $open;
        }

        return Lead::create([
            'trip_id' => $trip->id,
            'user_id' => $traveller->id,
            'full_name' => $traveller->full_name,
            'email' => $email ?: null,
            'mobile' => $traveller->mobile,
            'adults' => $trip->adults,
            'children' => $trip->children,
            'start_date' => $trip->start_date,
            'end_date' => $trip->end_date,
            'stage' => 'follow_up',
            'enquiry_date' => now(),
        ]);
    }

    /**
     * The trips that go with this lead: the one it holds, and the further
     * trips of the same person that joined it (see leadForNewTrip).
     *
     * A trip another lead holds is never one of them. A further trip belongs
     * to the lead that was the person's newest when the trip was made.
     */
    public function tripsOf(Lead $lead): Collection
    {
        $heldElsewhere = Lead::whereNotNull('trip_id')->whereKeyNot($lead->id)->pluck('trip_id');
        $trips = Trip::whereNotIn('id', $heldElsewhere)
            ->where(function ($q) use ($lead) {
                $q->where('id', $lead->trip_id);
                if ($lead->user_id) {
                    $q->orWhere('user_id', $lead->user_id);
                }
            })
            ->orderBy('id')
            ->get();

        $leads = $lead->user_id ? Lead::where('user_id', $lead->user_id)->orderBy('id')->get() : collect([$lead]);

        return $trips->filter(function (Trip $trip) use ($lead, $leads) {
            if ($trip->id === $lead->trip_id) {
                return true;
            }
            $newest = $leads->filter(fn ($l) => $l->created_at <= $trip->created_at)->last() ?? $leads->first();

            return $newest->id === $lead->id;
        })->values();
    }

    /** What deleting this lead takes with it. */
    public function deletionOf(Lead $lead): array
    {
        $trips = $this->tripsOf($lead);
        $ids = $trips->pluck('id');
        $payments = TravellerPayment::whereIn('trip_id', $ids)->orderBy('id')->get();
        $paid = $payments->where('payment_status', 'paid');
        $bills = SpPayment::whereIn('trip_id', $ids)->orderBy('id')->get();

        return [
            'name' => $lead->travellerName(),
            'email' => $lead->travellerEmail(),
            'trips' => $trips->map(fn ($t) => [
                'trip_id' => $t->trip_id, 'trip_name' => $t->trip_name, 'status' => $t->status,
            ])->all(),
            'payments' => $paid->count(),
            'payments_total' => round((float) $paid->sum('amount'), 2),
            'bills' => $bills->count(),
            'bills_paid' => round((float) $bills->sum('amount_paid'), 2),
            'key' => md5(json_encode([
                $lead->id,
                $trips->map(fn ($t) => [$t->id, $t->status])->all(),
                $payments->map(fn ($p) => [$p->id, (string) $p->amount, $p->payment_status])->all(),
                $bills->map(fn ($b) => [$b->id, (string) $b->amount_due, (string) $b->amount_paid])->all(),
            ])),
        ];
    }

    /**
     * Delete a lead, its trips and every payment on them, for good. The
     * traveller's account stays. Returns what went, or null, with nothing
     * deleted, when that is no longer what $key was shown for.
     */
    public function deleteWithTrips(Lead $lead, string $key): ?array
    {
        return DB::transaction(function () use ($lead, $key) {
            $going = $this->deletionOf($lead);
            if (! hash_equals($going['key'], $key)) {
                return null;
            }
            $ids = $this->tripsOf($lead)->pluck('id');
            // The database would only unhook these from the trip and leave
            // them behind, so they go first. Days, services, rooms and the
            // chat go with the trip itself.
            TravellerPayment::whereIn('trip_id', $ids)->delete();
            SpPayment::whereIn('trip_id', $ids)->delete();
            foreach ($ids as $id) {
                app(SpAvailabilityService::class)->releaseForTrip($id);
            }
            $lead->delete();
            Trip::whereIn('id', $ids)->delete();

            return $going;
        });
    }

    public function updateInteraction(Lead $lead, string $mode, ?string $notes = null): void
    {
        $lead->update([
            'last_interaction_date' => now(),
            'interaction_mode' => $mode,
            'notes' => $notes ?? $lead->notes,
        ]);
    }

    public function markWon(Lead $lead): void
    {
        $lead->update(['stage' => 'won']);

        // A lead filed by hand has no trip until the traveller makes one, so
        // there may be nothing to confirm. Winning the enquiry is the point;
        // confirming a journey is only possible once there is one.
        $lead->trip?->update(['status' => 'confirmed']);
    }

    public function markLost(Lead $lead): void
    {
        $lead->update(['stage' => 'lost']);
    }

    /** What has actually been paid. Abandoned attempts do not count. */
    public function amountPaid(Trip $trip): float
    {
        return (float) TravellerPayment::where('trip_id', $trip->id)
            ->where('payment_status', 'paid')
            ->sum('amount');
    }

    /** A payment confirms a trip that nobody has confirmed yet. */
    public function paymentShouldConfirm(Trip $trip): bool
    {
        return $this->amountPaid($trip) > 0 && $trip->status === 'not_confirmed';
    }

    /**
     * Everything a payment does to a trip, apart from confirming it.
     *
     * Confirming is deliberately not done here. It used to be, with a bare
     * $trip->update(['status' => 'confirmed']), which set the word and nothing
     * else: no rooms were made firm at the property and no partner was invoiced.
     * That was survivable while HCT pressing Confirmed was the usual route,
     * because that route does the whole job. It stopped being survivable when a
     * payment became the usual route - a paid trip left every host unpaid on
     * paper and its rooms still merely held, which is to say still sellable.
     *
     * The caller confirms through applyTripStatus(), the one place that knows
     * what confirming a trip means. See paymentShouldConfirm().
     */
    public function checkPaymentAndTransition(Trip $trip): void
    {
        $totalPaid = $this->amountPaid($trip);
        if ($totalPaid <= 0) {
            return;
        }

        // A trip paid in full is NOT closed here any more. Any payment already
        // locks it against edits (AjaxController::tripIsLocked), and Closed now
        // means the trip has run and every payment on it, the traveller's and
        // the providers', is settled (TripStatusClock::closeIfSettled). Closing
        // on the traveller's last instalment took a trip that had not yet run
        // off the Calendar and the Dashboard.

        // Lead workflow runs as a side-effect — never a precondition for the
        // transitions above (self-service paid trips often have no lead in
        // follow_up).
        if ($trip->lead && $trip->lead->stage === 'follow_up') {
            $this->markWon($trip->lead);
        }

        $this->winLeadsFor($trip);
    }

    /**
     * Close the enquiry this payment answers.
     *
     * A lead is filed before there is any trip: somebody rang, and the only
     * thing held about them is an email. When that person later signs up with
     * it, builds a journey and pays, the enquiry has been answered and nobody
     * needs to ring them again - so it is won, and tied to the trip that
     * answered it, by that email.
     *
     * Matched on the traveller's address rather than on user_id, because the
     * account may not have existed when the enquiry was filed.
     */
    public function winLeadsFor(Trip $trip): void
    {
        $email = $trip->user?->email;
        if (! $email) {
            return;
        }

        $open = Lead::where('stage', 'follow_up')
            ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
            ->get();

        foreach ($open as $lead) {
            // Keep the trip that answered it, so the lead stops being a loose
            // note and can be opened from the leads page.
            if (! $lead->trip_id) {
                $lead->update(['trip_id' => $trip->id, 'user_id' => $trip->user_id]);
            }
            $this->markWon($lead);
        }
    }

    public function getReminders(): \Illuminate\Database\Eloquent\Collection
    {
        return Lead::where('stage', 'follow_up')
            ->where(function ($q) {
                $q->whereNull('last_interaction_date')
                    ->whereRaw('DATE_ADD(enquiry_date, INTERVAL reminder_delay_days DAY) <= NOW()')
                    ->orWhereRaw('DATE_ADD(last_interaction_date, INTERVAL reminder_delay_days DAY) <= NOW()');
            })
            ->with(['user', 'trip', 'assignedHct'])
            ->get();
    }
}
