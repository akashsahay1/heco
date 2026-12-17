<?php

namespace App\Services;

use App\Models\AiConversation;
use App\Models\Experience;
use App\Models\Trip;
use App\Models\TripSelectedExperience;
use App\Models\User;

class GuestJourneyService
{
    /**
     * Bring what somebody built as a guest onto their account.
     *
     * Every door comes here: sign-in and signup by email, sign-in by Google or
     * Facebook, and /ajax sync_guest_journey. They were separate copies and
     * they drifted: the social one wiped the trip already on the account.
     *
     * Three things this is careful about, none of which the copies were:
     *
     *   - It never stamps a trip with a detail the guest did not set. The
     *     session fills in "My Trip" and 1 adult when nobody has said
     *     otherwise, and those defaults were written straight over an open trip
     *     the traveller already had - renaming it and resetting its group size
     *     and every comfort preference on it.
     *   - It keeps the one-region rule. A guest browsing Spiti whose account
     *     already holds an open Tirthan trip used to end with both regions on
     *     one trip, which nothing else in the system allows. The experiences
     *     from the other region are left out, and named in what comes back.
     *   - It does not throw away days HCT built. The AI branch cleared every
     *     day of the trip before writing the guest's itinerary, so an itinerary
     *     put together in the Trip Manager could be wiped by a stray guest
     *     session in the same browser.
     *
     * Returns [trip id or null, sentences worth telling them].
     */
    public function mergeInto(User $user, array $gt, array $chatHistory = []): array
    {
        if (empty($gt['experience_ids'] ?? [])) {
            return [null, []];
        }

        // Only what the guest actually chose. Anything they left alone is not
        // theirs to write over a trip that already exists.
        $chosen = [];
        foreach ([
            'trip_name', 'adults', 'children', 'infants', 'start_location', 'end_location',
            'start_date', 'end_date', 'anchor_point', 'pickup_preference',
            'accommodation_comfort', 'vehicle_comfort', 'guide_preference',
            'travel_pace', 'budget_sensitivity',
        ] as $field) {
            $value = $gt[$field] ?? null;
            if ($value !== null && $value !== '' && $value !== 0) {
                $chosen[$field] = $value;
            }
        }

        // An open trip of theirs to merge into - but never one HCT has laid out by
        // hand. Every way of writing an itinerary clears the days first, so
        // merging into such a trip destroys that work whichever branch is taken.
        // A guest journey arriving on top of it gets a trip of its own instead:
        // nothing is overwritten, nothing is left on a journey without being
        // priced, and HCT's trip is exactly as they left it.
        $trip = Trip::where('user_id', $user->id)
            ->where('status', 'not_confirmed')
            ->whereDoesntHave('tripDays', fn ($q) => $q->where('added_by', 'hct'))
            ->orderBy('updated_at', 'desc')
            ->first();

        if (! $trip) {
            // A new trip has nothing to protect, so the defaults belong here.
            $trip = Trip::create(array_merge([
                'trip_name' => 'My Trip',
                'adults'    => 1,
                'children'  => 0,
                'infants'   => 0,
            ], $chosen, [
                'trip_id' => Trip::generateTripId(),
                'user_id' => $user->id,
                'status'  => 'not_confirmed',
                'stage'   => 'open',
            ]));
        } elseif ($chosen) {
            // A trip already on the account keeps its own details. Only the boxes
            // it has not filled take what the session was carrying.
            //
            // Overwriting wholesale was the fault: somebody with a real journey
            // on their account - named, 7 travellers, origin set, comfort chosen
            // - had all of it restated by a browse in the same browser, because
            // an anonymous session always carries SOMETHING for those fields.
            // The journey on the account is the real record; the session is not
            // entitled to rewrite it. Its experiences still come across, which
            // is the part that was actually being carried over.
            $blanks = [];
            foreach ($chosen as $field => $value) {
                $held = $trip->{$field};
                if ($held === null || $held === '' || $held === 0) {
                    $blanks[$field] = $value;
                }
            }
            if ($blanks) {
                $trip->update($blanks);
            }
        }

        // Where this trip already goes. The first guest experience sets it when
        // the trip goes nowhere yet, exactly as adding one on the site does.
        $regionId = Experience::whereIn('id', $trip->experienceIds())
            ->whereNotNull('region_id')
            ->value('region_id');

        $notes = [];
        $left = [];
        foreach ($gt['experience_ids'] as $index => $expId) {
            $experience = Experience::find($expId);
            if (! $experience) continue;

            if ($experience->region_id) {
                if (! $regionId) {
                    $regionId = $experience->region_id;
                } elseif ($experience->region_id != $regionId) {
                    $left[] = $experience->name;
                    continue;
                }
            }

            TripSelectedExperience::firstOrCreate([
                'trip_id'       => $trip->id,
                'experience_id' => $experience->id,
            ], ['sort_order' => $index]);
        }

        if ($left) {
            $notes[] = 'One trip travels one valley, so ' . implode(' and ', $left)
                . ' could not join this one. Start a new trip for those.';
        }

        $trip->syncRegions();

        // The guest's own itinerary, if the assistant made them one.
        $aiItinerary = $gt['ai_itinerary'] ?? null;

        if ($aiItinerary && isset($aiItinerary['days'])) {
            $trip->update(['ai_raw_response' => $gt['ai_raw_response'] ?? null]);
            app(ItineraryService::class)->parseAndCreateFromAi($trip, $aiItinerary);
        } else {
            // The price is worked out from the days, so a trip that arrived with
            // a paid experience and no days was worth nothing - shown per person
            // and totalling zero, and confirmable at zero.
            app(ItineraryService::class)->rebuildFromExperiences($trip);
        }

        $trip->refresh();
        if ($trip->tripDays()->exists() || $trip->selectedExperiences()->exists()) {
            app(CostCalculatorService::class)->calculate($trip);
        }

        foreach ($chatHistory as $msg) {
            AiConversation::create([
                'trip_id'      => $trip->id,
                'user_id'      => $user->id,
                'role'         => $msg['role'] ?? 'user',
                'content'      => $msg['content'] ?? '',
                'context_type' => 'traveller_chat',
            ]);
        }

        app(LeadService::class)->createOrGetLead($trip);

        return [$trip->id, $notes];
    }
}
