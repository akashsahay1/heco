<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use function Illuminate\Support\defer;
use App\Models\User;
use App\Models\Region;
use App\Models\ServiceProvider;
use App\Models\SpPricing;
use App\Models\SpRoomBooking;
use App\Models\Experience;
use App\Models\ExperienceRoomRate;
use App\Models\RegenerativeProject;
use App\Models\Trip;
use App\Models\TripRegion;
use App\Models\TripDay;
use App\Models\TripDayExperience;
use App\Models\TripDayService;
use App\Models\TripSelectedExperience;
use App\Models\Lead;
use App\Models\TravellerPayment;
use App\Models\SpPayment;
use App\Models\SpPaymentEntry;
use App\Models\SupportRequest;
use App\Models\AiConversation;
use App\Models\AiPrompt;
use App\Models\SystemList;
use App\Models\Setting;
use App\Models\Currency;
use App\Models\ActivityLog;
use App\Models\NewsletterSubscriber;
use App\Models\PdfTemplate;
use App\Models\Review;
use App\Models\SpAvailability;
use App\Services\AuthService;
use App\Services\OllamaService;
use App\Services\GeminiService;
use App\Services\GroqService;
use App\Services\OpenAiService;
use App\Services\PromptBuilderService;
use App\Services\ItineraryService;
use App\Services\CostCalculatorService;
use App\Services\GuestJourneyService;
use App\Services\LeadService;
use App\Services\ImpactCalculatorService;
use App\Services\SpAvailabilityService;
use App\Services\ProviderDashboardService;
use App\Services\RazorpayService;
use App\Mail\WelcomeEmail;
use App\Mail\NewsletterWelcomeEmail;
use App\Mail\AdminNewApplicationEmail;
use App\Mail\AdminNewExperienceEmail;
use App\Mail\AdminNewPricingEmail;
use App\Mail\ExperienceApprovedEmail;
use App\Mail\AdminNewSubscriberEmail;
use App\Mail\ContactMessageEmail;
use App\Mail\NewsletterCampaignEmail;
use App\Mail\BookingConfirmationEmail;
use App\Mail\PaymentReceivedEmail;
use App\Mail\SpApplicationReceivedEmail;
use App\Mail\SupportRequestEmail;
use App\Mail\SpApplicationApprovedEmail;
use App\Mail\PricingApprovedEmail;
use App\Mail\ProfileUpdatedEmail;
use App\Mail\PasswordChangedEmail;
use App\Mail\PasswordResetEmail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;

class AjaxController extends Controller
{
    /**
     * Resolve the current trip for a logged-in user only.
     */
    protected function resolveTrip(Request $request): ?Trip
    {
        $user = Auth::user();
        if (!$user) return null;

        if ($request->filled('trip_id') && $request->trip_id !== 'guest') {
            return Trip::where('id', $request->trip_id)->where('user_id', $user->id)->first();
        }
        return Trip::where('user_id', $user->id)
            ->whereIn('status', ['not_confirmed'])
            ->orderBy('updated_at', 'desc')
            ->first();
    }

    /**
     * May the caller act on this trip? Its owner may, and so may HCT, who runs
     * every trip from the admin side.
     */
    protected function userOwnsTrip(Trip $trip): bool
    {
        $user = Auth::user();

        return $user && ((int) $trip->user_id === (int) $user->id || $user->isHct());
    }

    /**
     * Get or create a trip for a logged-in user.
     */
    protected function ensureAuthTrip(Request $request): Trip
    {
        $trip = $this->resolveTrip($request);
        if ($trip) return $trip;

        return Trip::create([
            'trip_id' => Trip::generateTripId(),
            'user_id' => Auth::id(),
            'trip_name' => 'My Trip',
            'status' => 'not_confirmed',
            'stage' => 'open',
            'adults' => 2,
            'children' => 0,
            'infants' => 0,
        ]);
    }

    /**
     * Get guest trip data from session.
     */
    protected function guestTrip(): array
    {
        return session('guest_trip', [
            'experience_ids' => [],
            'adults' => 2,
            'children' => 0,
            'infants' => 0,
            'trip_name' => 'My Trip',
            'accommodation_comfort' => '',
            'vehicle_comfort' => '',
            'guide_preference' => '',
            'travel_pace' => '',
            'budget_sensitivity' => '',
            'start_location' => '',
            'end_location' => '',
            'start_date' => '',
            'end_date' => '',
            'budget_notes' => '',
            'anchor_point' => '',
            'pickup_preference' => '',
            'ai_itinerary' => null,
            'ai_raw_response' => null,
        ]);
    }

    /**
     * Save guest trip data to session.
     */
    protected function saveGuestTrip(array $data): void
    {
        session(['guest_trip' => $data]);
    }

    /**
     * Compute pricing from session itinerary data for guests.
     */
    protected function computeGuestPricing(array $guestData): array
    {
        // Mirror CostCalculatorService exactly so a guest sees the SAME price they
        // will see after logging in (#6/#7). New model (reqs 3.1-3.3): the experience
        // is one slab-priced bundle; provider hotel/transport/guide stack as separate
        // marked-up lines; RP/HRP/HCT are internal only (not added to the total).
        $adults = max((int) ($guestData['adults'] ?: 1), 1);
        $children = (int) ($guestData['children'] ?? 0);
        $infants = (int) ($guestData['infants'] ?? 0);
        // The one place the party maths lives, so a guest is quoted exactly what
        // they will be quoted a moment later as a signed-in traveller.
        $party        = app(CostCalculatorService::class)->partyBreakdown($adults, $children, $infants);
        $peopleFactor = $party['people_factor'];
        $groupSize    = $party['group_size'];
        $singleSupplement = 0;
        $defaultMarkup = (float) Setting::getValue('default_provider_markup_percent', 0);

        $experienceCost = 0;
        $transportCost = 0;
        $accommodationCost = 0;
        $guideCost = 0;
        $activityCost = 0;
        $otherCost = 0;

        // Charge each SELECTED experience once (matches the logged-in dedup). Each is a
        // slab-priced bundle: per-person price by group size × billable heads.
        $expIds = array_values(array_unique($guestData['experience_ids'] ?? []));
        $experiences = !empty($expIds)
            ? Experience::whereIn('id', $expIds)->with(['priceSlabs', 'roomRates'])->get()
            : collect();

        // How many nights a stay falls back to when it does not carry its own.
        // Read before the loop because the itinerary is the only thing a guest
        // has instead of dates. Same rule as CostCalculatorService::stayNights.
        $guestItinerary = $guestData['ai_itinerary'] ?? null;
        $guestNights = ($guestItinerary && isset($guestItinerary['days']))
            ? max(count($guestItinerary['days']) - 1, 1)
            : 1;

        foreach ($experiences as $exp) {
            // A stay is charged by the room, not per person. This asked for a
            // per-person price, which a stay does not have, so a homestay came
            // out at nothing: a guest was quoted Rs 0 for it and the same trip
            // became Rs 3,300 the moment they signed in. The signed-in
            // calculator has always used stayCostFor; so does this now.
            if ($exp->isStay()) {
                $nights = max((int) $exp->duration_nights, (int) $exp->duration_days - 1);
                $experienceCost += $exp->stayCostFor(
                    $party['billed_heads'],
                    $nights > 0 ? $nights : $guestNights,
                );
                continue;
            }

            // Margin included; the fallbacks for an experience with no slabs
            // live in the model beside it.
            $perPerson = $exp->travellerPricePerPerson($groupSize);
            $experienceCost += (int) round($perPerson * $peopleFactor);

            // Same rule as the signed-in calculator: a traveller with nobody to
            // share a room with costs the host a whole one.
            if ($party['rooms_alone'] && $exp->includes_accommodation && $exp->single_supplement > 0) {
                $singleSupplement += (int) round(
                    (float) $exp->single_supplement
                    * (1 + $exp->effectiveMarkupPercent() / 100)
                    * $party['rooms_alone']
                );
            }
        }

        // Extra days (days in the itinerary with no experience) - rest vs activity.
        $restDayCostPerPerson = (float) Setting::getValue('rest_day_cost_per_person', 2000);
        $activityDayCostPerPerson = (float) Setting::getValue('activity_day_cost_per_person', 5000);
        $extraDayCost = 0;
        $itinerary = $guestItinerary;
        if ($itinerary && isset($itinerary['days'])) {
            foreach ($itinerary['days'] as $day) {
                $hasExp = !empty($day['experiences'] ?? []);
                $dayType = $day['type'] ?? ($day['day_type'] ?? null);
                if (!$hasExp && $dayType) {
                    $costPerPerson = in_array($dayType, ['activity', 'free']) ? $activityDayCostPerPerson : $restDayCostPerPerson;
                    $extraDayCost += $costPerPerson * $peopleFactor;
                }
            }
        }
        $extraDayCost = (int) round($extraDayCost);

        // Provider pins stack as separate marked-up lines (hotel / anchor→hotel /
        // guide). Markup is per provider (raw price never shown). Guide is exclusive
        // - only present when the experience provides none.
        $numDays = ($itinerary && isset($itinerary['days'])) ? count($itinerary['days']) : 1;
        $nights = max($numDays - 1, 1);
        $totalPax = $adults + $children;
        $markup = function (int $raw, $sp) use ($defaultMarkup): int {
            $pct = $sp ? $sp->effectiveMarkupPercent() : $defaultMarkup;
            return (int) round($raw * (1 + $pct / 100));
        };
        $accommodationProviderCost = 0;
        $transportProviderCost = 0;
        $guideProviderCost = 0;
        if (!empty($guestData['accommodation_pricing_id']) && ($ap = SpPricing::live()->with('serviceProvider')->find($guestData['accommodation_pricing_id']))) {
            $occ = $ap->seatsPerRoom();
            $rooms = max((int) ceil($totalPax / $occ), 1);
            $accommodationProviderCost = $markup((int) round((float) $ap->price * $rooms * $nights), $ap->serviceProvider);
            $accommodationCost += $accommodationProviderCost;
        }
        if (!empty($guestData['vehicle_pricing_id']) && ($vp = SpPricing::live()->with('serviceProvider')->find($guestData['vehicle_pricing_id']))) {
            $unit = strtolower((string) $vp->unit);
            if (str_contains($unit, 'km')) {
                $raw = (int) round((float) $vp->price * (float) ($vp->distance_km ?: 0));
            } elseif (str_contains($unit, 'day')) {
                $raw = (int) round((float) $vp->price * max($numDays, 1));
            } elseif (str_contains($unit, 'person') || str_contains($unit, 'pax')) {
                $raw = (int) round((float) $vp->price * max($totalPax, 1));
            } else {
                $raw = (int) round((float) $vp->price);
            }
            $transportProviderCost = $markup($raw, $vp->serviceProvider);
            $transportCost += $transportProviderCost;
        }
        if (!empty($guestData['guide_pricing_id']) && ($gp = SpPricing::live()->with('serviceProvider')->find($guestData['guide_pricing_id']))) {
            $guideDays = max($numDays, 1);
            $guideProviderCost = $markup((int) round((float) $gp->price * $guideDays), $gp->serviceProvider);
            $guideCost += $guideProviderCost;
        }

        $totalCost = $experienceCost + $singleSupplement + $transportCost + $accommodationCost + $guideCost + $activityCost + $otherCost + $extraDayCost;

        // RP/HRP/HCT are added on top of the trip cost, the same as for a saved trip.
        $rpPercent = (float) Setting::getValue('default_rp_margin_percent', 5);
        $hrpPercent = (float) Setting::getValue('default_hrp_margin_percent', 10);
        $hctPercent = (float) Setting::getValue('default_hct_commission_percent', 15);
        $rpAmount = round($totalCost * $rpPercent / 100, 2);
        $hrpAmount = round($totalCost * $hrpPercent / 100, 2);
        $hctAmount = round($totalCost * $hctPercent / 100, 2);

        $subtotal = $totalCost + $rpAmount + $hrpAmount + $hctAmount;
        $gstPercent = (float) Setting::getValue('gst_percent', 5);
        $gstAmount = round($totalCost * $gstPercent / 100, 2);
        $finalPrice = $subtotal + $gstAmount;

        return [
            'experience_cost' => $experienceCost,
            'transport_cost' => $transportCost,
            'accommodation_cost' => $accommodationCost,
            'guide_cost' => $guideCost,
            'activity_cost' => $activityCost,
            'other_cost' => $otherCost,
            'extra_day_cost' => $extraDayCost,
            'single_supplement' => (int) $singleSupplement,
            'single_supplement_people' => (int) $party['rooms_alone'],
            'total_cost' => $totalCost,
            'accommodation_provider_cost'   => $accommodationProviderCost,
            'transport_provider_cost'       => $transportProviderCost,
            'guide_provider_cost'           => $guideProviderCost,
            'margin_rp_percent' => $rpPercent,
            'margin_rp_amount' => $rpAmount,
            'margin_hrp_percent' => $hrpPercent,
            'margin_hrp_amount' => $hrpAmount,
            'commission_hct_percent' => $hctPercent,
            'commission_hct_amount' => $hctAmount,
            'subtotal' => $subtotal,
            'gst_amount' => $gstAmount,
            'final_price' => $finalPrice,
            'gst_percent' => $gstPercent,
            'adults' => $adults,
            'children' => $guestData['children'] ?? 0,
        ];
    }

    /**
     * Build timeline response from session itinerary for guests.
     */
    /**
     * An experience as a traveller's timeline may see it: its name, its days,
     * and what this trip pays for it, which already carries the markup. Not
     * the host's price or the markup itself.
     */
    protected function travellerExperience(?Experience $experience, int $groupSize): ?array
    {
        if (! $experience) {
            return null;
        }

        return $experience->only(['id', 'name', 'type', 'duration_days', 'duration_type']) + [
            'trip_price' => $experience->priceForGroup($groupSize),
            'days' => $experience->days->map->only([
                'day_number', 'title', 'short_description', 'start_time', 'end_time', 'inclusions',
            ])->values(),
        ];
    }

    /**
     * The group size a trip's price slab is picked by - the calculator's own
     * answer, so the rate shown is the rate charged.
     */
    protected function billedGroupSize(Trip|array $trip): int
    {
        return app(CostCalculatorService::class)->partyBreakdown(
            (int) ($trip['adults'] ?? 1),
            (int) ($trip['children'] ?? 0),
            (int) ($trip['infants'] ?? 0),
        )['group_size'];
    }

    protected function buildGuestTimeline(array $guestData): array
    {
        $itinerary = $guestData['ai_itinerary'] ?? null;
        if (!$itinerary || !isset($itinerary['days'])) return [];

        $adults = $guestData['adults'] ?: 1;
        $groupSize = $this->billedGroupSize($guestData);
        $currentExpIds = $guestData['experience_ids'] ?? [];

        // Collect all experience IDs to fetch from DB in one query (only those still in trip)
        $expIds = [];
        foreach ($itinerary['days'] as $day) {
            foreach ($day['experiences'] ?? [] as $exp) {
                if (isset($exp['experience_id']) && in_array($exp['experience_id'], $currentExpIds)) {
                    $expIds[] = $exp['experience_id'];
                }
            }
        }
        $experiences = Experience::with(['days', 'priceSlabs'])->whereIn('id', $expIds)->get()->keyBy('id');

        $days = [];
        $dayNum = 0;
        foreach ($itinerary['days'] as $i => $day) {
            $dayExperiences = [];
            $j = 0;
            foreach ($day['experiences'] ?? [] as $exp) {
                $eid = $exp['experience_id'] ?? null;
                // Skip experiences that were removed from the trip
                if ($eid && !in_array($eid, $currentExpIds)) continue;
                $expModel = $eid ? ($experiences[$eid] ?? null) : null;
                $costPerPerson = $expModel ? $expModel->travellerPricePerPerson() : 0;

                $dayExperiences[] = [
                    'id' => ($i + 1) * 100 + $j + 1,
                    'experience_id' => $eid,
                    'start_time' => $exp['start_time'] ?? null,
                    'end_time' => $exp['end_time'] ?? null,
                    'notes' => $exp['notes'] ?? null,
                    'cost_per_person' => $costPerPerson,
                    'total_cost' => $costPerPerson * $adults,
                    'experience' => $this->travellerExperience($expModel, $groupSize),
                ];
                $j++;
            }

            // Skip empty activity days, but keep arrival/departure/rest/travel/free days
            $dayType = $day['day_type'] ?? 'activity';
            if (empty($dayExperiences) && empty($day['description']) && !in_array($dayType, ['arrival', 'departure', 'rest', 'travel', 'free'])) continue;
            $dayNum++;

            $days[] = [
                'id' => $i + 1, // raw itinerary index (1-based) for correct removal
                'day_number' => $dayNum,
                'title' => $day['title'] ?? 'Day ' . $dayNum,
                'description' => $day['description'] ?? null,
                'day_type' => $dayType,
                'date' => $day['date'] ?? null,
                'is_locked' => false,
                'experiences' => $dayExperiences,
                'services' => [],
            ];
        }

        return $days;
    }

    /**
     * Normalize AI itinerary: convert array description/notes to newline strings.
     */
    protected function normalizeItinerary(array $parsed): array
    {
        if (!isset($parsed['days'])) return $parsed;

        foreach ($parsed['days'] as &$day) {
            if (isset($day['description']) && is_array($day['description'])) {
                $day['description'] = implode("\n", $day['description']);
            }
            if (isset($day['notes']) && is_array($day['notes'])) {
                $day['description'] = ($day['description'] ?? '') . "\n" . implode("\n", $day['notes']);
            }
            foreach ($day['experiences'] ?? [] as &$exp) {
                if (isset($exp['notes']) && is_array($exp['notes'])) {
                    $exp['notes'] = implode("\n", $exp['notes']);
                }
                if (isset($exp['description']) && is_array($exp['description'])) {
                    $exp['notes'] = ($exp['notes'] ?? '') . "\n" . implode("\n", $exp['description']);
                }
            }
        }

        return $parsed;
    }

    /**
     * Attempt to repair truncated JSON by closing open brackets/braces.
     */
    protected function repairTruncatedJson(string $json): string
    {
        // Trim trailing incomplete string/value
        $json = preg_replace('/,\s*"[^"]*$/', '', $json);
        $json = preg_replace('/,\s*$/', '', $json);

        // Count unclosed brackets and braces
        $opens = 0;
        $opensArr = 0;
        $inString = false;
        $escape = false;

        for ($i = 0; $i < strlen($json); $i++) {
            $ch = $json[$i];
            if ($escape) { $escape = false; continue; }
            if ($ch === '\\') { $escape = true; continue; }
            if ($ch === '"') { $inString = !$inString; continue; }
            if ($inString) continue;
            if ($ch === '{') $opens++;
            elseif ($ch === '}') $opens--;
            elseif ($ch === '[') $opensArr++;
            elseif ($ch === ']') $opensArr--;
        }

        // Close any unclosed brackets/braces
        $json .= str_repeat(']', max(0, $opensArr));
        $json .= str_repeat('}', max(0, $opens));

        return $json;
    }

    /**
     * Call AI for the portal: OpenAI first, then the older chain behind it.
     *
     * The portal alone - the traveller's chat and the itinerary builder. The
     * provider app's voice assistant has its own path in VoiceAssistantService,
     * is not reached from here, and does not reach here. They share an HTTP
     * client and a key the way two rooms share the mains: the prompts, the
     * settings and the behaviour stay apart, and nothing switched on one side
     * moves the other. The voice assistant's `voice_provider` setting is not
     * read here, deliberately.
     *
     * Why OpenAI first: Groq's free tier allows 8,000 tokens a minute across
     * the whole organisation, and one of these requests is about 3,150 of them
     * once the eight-message history is counted, so a traveller was being told
     * "the assistant is busy" at their third message. OpenAI allows two million
     * a minute. Gemini sits behind, answering "API key not valid" to every call
     * until somebody replaces the key, and Groq behind that as the net.
     */
    protected function callAi(array $messages, array $options = []): ?array
    {
        // Allow callers to override timeout for faster fallback (e.g. itinerary generation)
        $fastTimeout = $options['fast_timeout'] ?? null;
        // Default timeout of 20s for faster failure instead of hanging
        $defaultTimeout = 20;

        // `openai => false` keeps a caller off this. The itinerary builder sets
        // it: that one asks for a fortnight of days in a single answer, which
        // this model writes in 52 to 67 seconds, and nginx returns 504 at 60
        // whatever PHP is still doing. Chat is three to five seconds and has no
        // such trouble.
        $openai = app(OpenAiService::class);
        if (($options['openai'] ?? true) && $openai->isAvailable()) {
            // Thinking is charged to the same clock as the answer, and on a
            // chat turn it buys nothing: measured over the same four-message
            // conversation, left to itself the model spent up to 157 tokens
            // deliberating and answered in 3.4 seconds on average, with spikes
            // to 5.1. Told to keep it low it answered the same things in 2.6,
            // and never took longer than 3.4. A caller that genuinely wants it
            // to think can say so.
            $response = $openai->chat($messages, $options + ['reasoning_effort' => 'low']);
            if ($response) return $response;
        }

        $gemini = app(GeminiService::class);
        if ($gemini->isAvailable()) {
            $geminiOpts = $options;
            $geminiOpts['timeout'] = $fastTimeout ?: ($options['timeout'] ?? $defaultTimeout);
            $response = $gemini->chat($messages, $geminiOpts);
            if ($response) return $response;
        }

        $groq = app(GroqService::class);
        if ($groq->isAvailable()) {
            $groqOpts = $options;
            if ($fastTimeout) $groqOpts['timeout'] = $fastTimeout;
            $response = $groq->chat($messages, $groqOpts);
            if ($response) return $response;
            // Skip retries - daily rate limits (TPD) won't reset in seconds
        }

        $ollama = app(OllamaService::class);
        if (!$ollama->isAvailable()) {
            \Log::warning('Ollama not available, all AI providers failed');
            return null;
        }

        // Minimal prompt + short history for local model speed
        $ollamaMessages = [
            ['role' => 'system', 'content' => 'You are a helpful travel assistant for HECO. Help plan eco-friendly trips. Be concise.']
        ];
        // Only keep last 2 user/assistant exchanges
        $nonSystem = array_filter($messages, fn($m) => $m['role'] !== 'system');
        $ollamaMessages = array_merge($ollamaMessages, array_slice(array_values($nonSystem), -3));

        $ollamaOpts = $options;
        $ollamaOpts['max_tokens'] = 256;
        $ollamaOpts['timeout'] = 90;

        \Log::info('Calling Ollama as fallback');
        $result = $ollama->chat($ollamaMessages, $ollamaOpts['model'] ?? null, $ollamaOpts);
        if (!$result) {
            \Log::warning('Ollama chat returned null');
        }
        return $result;
    }

    /**
     * Per-action authorization levels for the shared AJAX dispatcher.
     *
     * Both the admin domain (hecoadmin.test/ajax -> adminIndex) and the PUBLIC
     * portal domain (hecoportal.test/ajax -> portalIndex) route through the same
     * index() method, so route middleware alone cannot protect admin actions -
     * every key is otherwise reachable unauthenticated from the public portal.
     * This map gates each dispatched key by the minimum trust level required.
     *
     * Levels: public | auth | sp | sp_or_hct | hct | administrator
     * Keep entries in the SAME ORDER as the index() dispatch chain below
     * (the first key present on the request is the one that will be dispatched).
     */
    private const ACTION_LEVELS = [
        // AUTH & USER
        'userlogin' => 'public', 'login' => 'public',
        'usersignup' => 'public', 'register' => 'public',
        'save_nationality' => 'auth',
        'update_profile' => 'auth',
        'upload_profile_photo' => 'auth',
        'change_password' => 'auth',
        // TRAVELLER HOMEPAGE (guest + traveller)
        'get_regions_for_map' => 'public',
        'get_experiences_for_discover' => 'public',
        'get_experience_detail' => 'public',
        'get_reviews' => 'public',
        'check_review_eligibility' => 'public',
        'submit_review' => 'auth',
        'set_landing_preferences' => 'public',
        'chat_with_ai' => 'public',
        'create_trip' => 'public',
        'get_trip_selected_experiences' => 'public',
        'get_trip_timeline' => 'public',
        'get_chat_history' => 'public',
        'sync_guest_journey' => 'auth',
        'generate_itinerary' => 'public',
        'add_experience_to_trip' => 'public',
        'remove_experience_from_trip' => 'public',
        'prefer_experience' => 'public',
        'get_wishlist' => 'public',
        'reorder_experiences' => 'public',
        'update_group_details' => 'public',
        'update_trip_start_date' => 'public',
        'update_travel_preferences' => 'public',
        'save_trip_name' => 'public',
        'add_day_to_trip' => 'public',
        'remove_day_from_trip' => 'public',
        'get_trip_pricing' => 'public',
        'get_category_providers' => 'public',
        'create_razorpay_order' => 'public',
        'log_razorpay_failure' => 'public',
        'verify_razorpay_payment' => 'public',
        'get_traveller_payment_history' => 'auth',
        'get_trip_impact' => 'public',
        'request_support' => 'public',
        'subscribe_newsletter' => 'public',
        'contact_form' => 'public',
        'get_user_trips' => 'auth',
        'reopen_trip' => 'auth',
        'erase_trip' => 'auth',
        // HCT DASHBOARD
        'get_dashboard_stats' => 'hct',
        'create_hct_user' => 'administrator',
        'update_hct_user' => 'administrator',
        'deactivate_hct_user' => 'administrator',
        'get_system_lists' => 'hct',
        'save_system_list_item' => 'administrator',
        'deactivate_system_list_item' => 'administrator',
        'delete_system_list_item' => 'administrator',
        'reset_hct_user_password' => 'administrator',
        'get_ai_prompts' => 'hct',
        'save_ai_prompt' => 'administrator',
        'delete_ai_prompt' => 'administrator',
        'get_activity_logs' => 'hct',
        'get_newsletter_send_count' => 'hct',
        'send_newsletter_campaign' => 'administrator',
        'set_subscriber_status' => 'hct',
        'get_sp_pricing' => 'sp_or_hct',
        'save_sp_pricing' => 'sp_or_hct',
        'save_sp_pricing_rows' => 'sp_or_hct',
        'delete_sp_pricing' => 'sp_or_hct',
        'get_pending_pricing' => 'hct',
        'approve_pricing' => 'hct',
        'reject_pricing' => 'hct',
        // Provider-authored experiences awaiting HCT review
        'get_pending_experiences' => 'hct',
        'approve_experience' => 'hct',
        'reject_experience' => 'hct',
        'get_room_availability' => 'public',
        'get_support_requests' => 'hct',
        'resolve_support_request' => 'hct',
        'chat_with_ai_hct' => 'hct',
        'get_lead_reminders' => 'hct',
        'get_pending_payments' => 'hct',
        'get_leads' => 'hct',
        'update_lead' => 'hct',
        'get_lead_history' => 'hct',
        'create_lead' => 'hct',
        'create_trip_for_traveller' => 'hct',
        'add_trip_region' => 'hct',
        'remove_trip_region' => 'hct',
        'get_upcoming_trips' => 'hct',
        'get_trips_by_date_range' => 'hct',
        'get_calendar_trips' => 'hct',
        'get_sp_payments' => 'hct',
        'create_sp_payment' => 'hct',
        'add_sp_payment_entry' => 'hct',
        'edit_sp_payment_entry' => 'hct',
        'get_sp_payment_history' => 'hct',
        'get_traveller_payments_overview' => 'hct',
        'get_gst_report' => 'hct',
        'get_providers' => 'hct',
        'add_provider' => 'hct',
        'quick_add_provider' => 'hct',
        'import_providers' => 'hct',
        'edit_provider' => 'hct',
        'get_provider_trips' => 'hct',
        'get_provider_payment_history' => 'hct',
        'get_traveler_trips' => 'hct',
        'get_traveler_payment_history' => 'hct',
        'get_provider_applications' => 'hct',
        'approve_provider' => 'hct',
        'reject_provider' => 'hct',
        'remove_provider' => 'administrator',
        'bulk_remove_providers' => 'administrator',
        // REGION
        'get_regions_list' => 'hct',
        'save_region' => 'hct',
        'toggle_region' => 'hct',
        'delete_region' => 'hct',
        'save_travel_legs' => 'hct',
        'get_lead_delete_preview' => 'administrator',
        'delete_lead' => 'administrator',
        'bulk_delete_regions' => 'hct',
        // CURRENCY (pricing-sensitive -> admin for writes)
        'get_currencies_list' => 'hct',
        'save_currency' => 'administrator',
        'toggle_currency' => 'administrator',
        'delete_currency' => 'administrator',
        'bulk_delete_currencies' => 'administrator',
        // EXPERIENCE & RP
        'get_experiences_list' => 'hct',
        'save_experience' => 'hct',
        'disable_experience' => 'hct',
        'delete_experience' => 'hct',
        'bulk_delete_experiences' => 'hct',
        'get_regenerative_projects' => 'hct',
        'save_regenerative_project' => 'hct',
        'disable_regenerative_project' => 'hct',
        'bulk_delete_regenerative_projects' => 'hct',
        // TRIP MANAGER
        'get_trip_info' => 'hct',
        'update_trip_info' => 'hct',
        'add_traveller_payment' => 'hct',
        'edit_traveller_payment' => 'hct',
        'get_trip_itinerary' => 'hct',
        'search_experiences_for_trip' => 'hct',
        'add_experience_to_day' => 'hct',
        'remove_experience_from_day' => 'hct',
        'reorder_trip_days' => 'hct',
        'add_trip_day' => 'hct',
        'update_trip_day' => 'hct',
        'remove_trip_day' => 'hct',
        'get_day_services' => 'hct',
        'add_day_service' => 'hct',
        'add_service_to_days' => 'hct',
        'edit_day_service' => 'hct',
        'set_service_actual_cost' => 'hct',
        'cancel_trip' => 'hct',
        'get_cancel_info' => 'hct',
        'apply_trip_credit' => 'hct',
        'set_itinerary_visibility' => 'hct',
        'remove_day_service' => 'hct',
        'change_day_service_provider' => 'hct',
        'request_ai_recalculation' => 'hct',
        // SP APPLICATION
        'submit_sp_application' => 'public',
        // SP AVAILABILITY (Portal - service provider)
        'get_sp_calendar' => 'sp',
        'sp_block_dates' => 'sp',
        'sp_unblock_dates' => 'sp',
        'sp_save_ical_url' => 'sp',
        'sp_sync_ical_now' => 'sp',
        'update_sp_profile' => 'sp',
        'update_sp_photo' => 'sp',
        'add_sp_document' => 'sp',
        'get_sp_assigned_trips' => 'sp',
        'get_sp_dashboard' => 'sp',
        // A regional partner overseeing the providers in their region.
        'get_hrp_region_providers' => 'sp',
        // SP EXPERIENCES (HLH hosts author their own - see saveSpExperience)
        'get_sp_experiences' => 'sp',
        'save_sp_experience' => 'sp',
        'toggle_sp_experience' => 'sp',
        'delete_sp_experience' => 'sp',
        // SP AVAILABILITY (Admin)
        'admin_get_sp_calendar' => 'hct',
        'admin_sp_block_dates' => 'hct',
        'admin_sp_unblock_dates' => 'hct',
        // SETTINGS & PDF
        'get_settings' => 'hct',
        'save_settings' => 'administrator',
        'get_pdf_templates' => 'hct',
        'save_pdf_template' => 'administrator',
    ];

    /**
     * Central authorization gate for the shared AJAX dispatcher.
     * Finds the first ACTION_LEVELS key present on the request (mirrors the
     * dispatch order) and enforces its required trust level. Returns a 401/403
     * JSON response when the caller is not permitted, or null to allow.
     */
    private function authorizeAction(Request $request): ?JsonResponse
    {
        $level = null;
        foreach (self::ACTION_LEVELS as $key => $lvl) {
            if ($request->has($key)) {
                $level = $lvl;
                break;
            }
        }
        if ($level === null || $level === 'public') {
            return null;
        }
        $user = auth()->user();
        $ok = match ($level) {
            'auth'      => (bool) $user,
            'sp'        => $user && $user->isServiceProvider(),
            'sp_or_hct' => $user && ($user->isServiceProvider() || $user->isHct()),
            'hct'       => $user && $user->isHct(),
            'administrator' => $user && $user->isHctAdmin(),
            default     => false,
        };
        if ($ok) {
            return null;
        }
        return response()->json(
            ['error' => $user ? 'Forbidden' : 'Unauthorized'],
            $user ? 403 : 401
        );
    }

    /**
     * Itinerary/price mutation keys that must be rejected once a trip is locked
     * (paid or closed) - otherwise the total can drift after money is received.
     */
    private const LOCK_EDIT_KEYS = [
        // Admin / trip-manager edits.
        'update_trip_info', 'update_travel_preferences',
        'add_experience_to_day', 'remove_experience_from_day',
        'add_trip_day', 'remove_trip_day', 'reorder_trip_days',
        'add_day_service', 'add_service_to_days', 'edit_day_service', 'remove_day_service',
        'change_day_service_provider',
        // Traveller portal-builder edits - these mutate the same trip's
        // itinerary / pax / dates (the price basis), so a paid or closed trip
        // must reject them too. (Guests carry no trip_id and own no locked
        // trip, so the guard resolves to null and lets them through.)
        'add_experience_to_trip', 'remove_experience_from_trip',
        'add_day_to_trip', 'remove_day_from_trip',
        'update_group_details', 'update_trip_start_date', 'reorder_experiences',
    ];

    /**
     * What a traveller may not do to a trip HCT built from custom days.
     * HCT itself uses other keys (add_trip_day and the like), so it is not
     * held back by this.
     */
    private const HCT_BUILT_TRAVELLER_KEYS = [
        'add_day_to_trip', 'remove_day_from_trip', 'generate_itinerary', 'update_travel_preferences',
        'chat_with_ai',
        'add_experience_to_trip', 'remove_experience_from_trip', 'prefer_experience', 'reorder_experiences',
        'update_group_details', 'update_trip_start_date', 'save_trip_name', 'reopen_trip',
        // Erasing would cancel HCT's work with nobody told.
        'erase_trip',
    ];

    private function guardHctBuiltTrip(Request $request): ?JsonResponse
    {
        foreach (self::HCT_BUILT_TRAVELLER_KEYS as $key) {
            if ($request->has($key)) {
                // Most of these may come without a trip id and then work on the
                // traveller's open trip, so that is the one to ask about. The
                // wishlist heart without one only unhearts, on any trip.
                $trip = $this->resolveTripFromRequest($request)
                    ?? ($key === 'prefer_experience' ? null : $this->resolveTrip($request));
                // A trip HECO is still building and keeping back counts as
                // theirs too, custom days or not: the traveller's page never
                // offers these on it, and the AI must not write over it.
                if ($trip && ! Auth::user()?->isHct() && $this->userOwnsTrip($trip)
                    && ($trip->isHctBuilt() || $trip->itinerary_hidden)) {
                    return response()->json([
                        'error' => 'This trip was planned for you by the HECO team. Please contact them to change it.',
                    ], 423);
                }
                break;
            }
        }
        return null;
    }

    /**
     * A trip is locked for editing once its stage is closed or any traveller
     * payment has been received. Confirmed-but-unpaid trips stay editable so HCT
     * can still adjust them before payment.
     */
    private function tripIsLocked(Trip $trip): bool
    {
        if ($trip->stage === 'closed') {
            return true;
        }
        return $trip->travellerPayments()->where('payment_status', 'paid')->exists();
    }

    /**
     * True when every pinned provider rate is valid: it belongs to its named
     * provider, is the right service type, and is approved + active. Each
     * $pins entry is [providerId, pricingId, serviceType]; null pricing = skip.
     * Shared by the pin-time (#18) and confirm-time (#16) checks.
     */
    private function pinnedRatesValid(array $pins): bool
    {
        foreach ($pins as [$providerId, $pricingId, $serviceType]) {
            if (!$pricingId) {
                continue;
            }
            $ok = SpPricing::where('id', $pricingId)
                ->where('service_provider_id', $providerId)
                ->where('service_type', $serviceType)
                ->where('is_active', true)
                ->where('approval_status', 'approved')
                ->exists();
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    /**
     * Reserve room inventory for a TRIP-LEVEL accommodation pin across every
     * night of the trip. The day-level path already books via SpRoomBooking, but
     * a trip-level pin (Comfort & Partners) previously reserved nothing (#12).
     * book() is idempotent per date and refuses to overbook, so this is safe.
     */
    private function bookTripLevelAccommodation(Trip $trip): array
    {
        if (!$trip->accommodation_pricing_id) {
            return [];
        }
        $pricing = SpPricing::find($trip->accommodation_pricing_id);
        if (!$pricing || $pricing->service_type !== 'accommodation') {
            return [];
        }
        $hotel = $pricing->serviceProvider->name ?? 'the hotel';

        // Without a start date there is no night to hold, and that has to be
        // said rather than returned as "nothing to do". The traveller is billed
        // for this hotel and the hotel is invoiced for it on the same confirm,
        // so silence here means money moved both ways against a property that
        // was never asked to keep a room.
        if (!$trip->start_date) {
            return ["no room could be held at {$hotel} because the trip has no start date"];
        }
        $adults = max((int) $trip->adults, 1);
        $children = (int) ($trip->children ?: 0);
        $occupancy = $pricing->seatsPerRoom();
        $rooms = max((int) ceil(($adults + $children) / $occupancy), 1);

        $room = app(\App\Services\RoomAvailabilityService::class);
        $start = \Carbon\Carbon::parse($trip->start_date)->startOfDay();
        // The same count the calculator bills, asked of the calculator. An
        // end date is used when there is one; an itinerary with no end date
        // falls back to its days, exactly as the billing does. Requiring an
        // end date here is what made the two disagree.
        $end = $trip->end_date
            ? \Carbon\Carbon::parse($trip->end_date)->startOfDay()
            : $start->copy()->addDays(app(CostCalculatorService::class)->nightsFor($trip));
        // A night that could not be held used to leave a line in the log and
        // nothing else: the trip was confirmed, the traveller charged and the
        // provider invoiced against a property with no room free, and nobody
        // found out until somebody arrived. The nights are handed back to the
        // caller so HCT is told at the moment they press Confirm.
        $unheld = [];
        for ($d = $start->copy(); $d->lt($end); $d->addDay()) {
            $booked = $room->book($pricing->id, $trip->id, null, $d->copy(), $rooms, 'confirmed', 'trip_preference');
            if (!$booked) {
                $unheld[] = $hotel . ' on ' . $d->format('j M Y');
                \Log::warning('Trip-level accommodation could not be booked (availability)', [
                    'trip_id' => $trip->id, 'sp_pricing_id' => $pricing->id, 'date' => $d->toDateString(),
                ]);
            }
        }

        return $unheld;
    }

    /**
     * Create provider invoices (SpPayment) for a trip's pinned providers, with
     * the amount auto-computed as rate × quantity. One invoice per (trip,
     * provider, service_type) - safe to call again (dedupe). Used on confirm so
     * providers are actually billed (#13), instead of relying on manual entry.
     */
    private function createProviderInvoices(Trip $trip): void
    {
        $calc = app(CostCalculatorService::class);
        $pins = [
            ['accommodation_provider_id', 'accommodation_pricing_id', 'accommodation'],
            ['vehicle_provider_id',       'vehicle_pricing_id',       'transport'],
            ['guide_provider_id',         'guide_pricing_id',         'guide'],
        ];
        foreach ($pins as [$provKey, $priceKey, $serviceType]) {
            $providerId = $trip->{$provKey};
            $pricingId  = $trip->{$priceKey};
            if (!$providerId || !$pricingId) {
                continue;
            }
            $already = SpPayment::where('trip_id', $trip->id)
                ->where('service_provider_id', $providerId)
                ->where('service_type', $serviceType)
                ->exists();
            if ($already) {
                continue;
            }
            $pricing = SpPricing::find($pricingId);
            if (!$pricing) {
                continue;
            }
            $amount = $calc->providerPayable($pricing, $trip, $serviceType);
            SpPayment::create([
                'trip_id'             => $trip->id,
                'service_provider_id' => $providerId,
                'service_type'        => $serviceType,
                'amount_due'          => $amount,
                'amount_paid'         => 0,
                'balance'             => $amount,
                'notes'               => 'Auto-generated on trip confirmation.',
            ]);
        }

        // Day-level assigned providers (trip-manager) - sum each provider's booked
        // day services per service_type and invoice it too, so nothing that was
        // pinned to specific days is left unbilled. Deduped against the pins above.
        //
        // From each line's ACTUAL cost (what HECO pays), not the cost the
        // traveller was priced on. Custom days are billed too: they used to be
        // left out, "settled by hand", and HECO asked that nobody have to
        // raise these by hand (feedback, 2026-10-28). A line with no provider
        // has nobody to bill and stays out.
        $peopleFactor = $this->peopleFactorFor($trip);
        $dayServices = $this->providerDayServices($trip)
            ->groupBy(fn($s) => $s->service_provider_id . '|' . $s->service_type);
        foreach ($dayServices as $group) {
            $first = $group->first();
            $providerId = (int) $first->service_provider_id;
            $serviceType = (string) $first->service_type;
            $already = SpPayment::where('trip_id', $trip->id)
                ->where('service_provider_id', $providerId)
                ->where('service_type', $serviceType)
                ->exists();
            if ($already) {
                continue;
            }
            $amount = (int) round($group->sum(fn ($s) => $s->actualGroupCost($peopleFactor)));
            if ($amount <= 0) {
                continue;
            }
            SpPayment::create([
                'trip_id'             => $trip->id,
                'service_provider_id' => $providerId,
                'service_type'        => $serviceType,
                'amount_due'          => $amount,
                'amount_paid'         => 0,
                'balance'             => $amount,
                'notes'               => 'Auto-generated on trip confirmation (day services, actual cost).',
            ]);
        }

        $this->invoiceExperienceHosts($trip);
        $this->invoiceRegionalPartner($trip);
    }

    /**
     * Hold a room at every experiential stay on the trip, for each of its
     * nights.
     *
     * A stay's rooms belong to the listing rather than to a partner's rate
     * card, so nothing in sp_room_bookings could point at them and none were
     * ever held: the same three rooms could be sold to any number of
     * travellers, each trip confirmed and each host invoiced, and the clash
     * turned up only when two parties arrived for one room.
     *
     * Returns a sentence per night that could not be held.
     */
    private function bookStayRooms(Trip $trip): array
    {
        if (! $trip->start_date) {
            return [];
        }

        $svc = app(\App\Services\RoomAvailabilityService::class);
        $calc = app(CostCalculatorService::class);
        $party = $calc->partyBreakdown(
            (int) $trip->adults, (int) ($trip->children ?: 0), (int) ($trip->infants ?: 0),
        );

        // Every experience on the trip, whichever door it came through. Reading
        // only the traveller's table held no rooms for a stay HCT had dropped
        // onto a day: the traveller was charged for it and the property never
        // heard of the booking.
        $stays = Experience::whereIn('id', $trip->experienceIds())
            ->where('category', Experience::CATEGORY_STAY)->with('roomRates')->get();

        $unheld = [];
        foreach ($stays as $stay) {
            $rooms = $stay->roomsNeededFor($party['billed_heads']);
            $nights = max((int) $stay->duration_nights, (int) $stay->duration_days - 1, 1);
            $from = \Carbon\Carbon::parse($trip->start_date)->startOfDay();

            for ($i = 0; $i < $nights; $i++) {
                $night = $from->copy()->addDays($i);
                if (! $svc->bookStay($stay->id, $trip->id, $night, $rooms, 'confirmed', 'trip_confirm')) {
                    $unheld[] = $stay->name . ' on ' . $night->format('j M Y');
                }
            }
        }

        return $unheld;
    }

    /**
     * Owe each host for the experiences of theirs the trip carries.
     *
     * The loops above find only partners PINNED to the trip: a hotel, a
     * vehicle, a guide. An experience's host is not pinned to anything, so
     * nobody was ever billed for the thing the trip is actually built around.
     * An Everest trek charged the traveller ₹1,50,000 and recorded ₹0 owed to
     * the host who runs it.
     *
     * One entry per host, as the spec asks: "Only one payment entry is
     * generated for the corresponding HLH", who is then "responsible for paying
     * any OSPs involved in the experience". At their own price, never the
     * marked-up one the traveller paid.
     */
    private function invoiceExperienceHosts(Trip $trip): void
    {
        $calc = app(CostCalculatorService::class);

        // Same again: a trip built in the Trip Manager has no rows in the
        // traveller's table, so its host used to be owed nothing while the
        // traveller was billed in full.
        $experiences = Experience::whereIn('id', $trip->experienceIds())
            ->with('priceSlabs', 'roomRates')->get();

        $owed = [];
        foreach ($experiences as $exp) {
            $hostId = (int) ($exp->owner_provider_id ?: $exp->hlh_id);
            if (! $hostId) {
                continue;
            }
            $owed[$hostId] = ($owed[$hostId] ?? 0) + $calc->hostPayableForExperience($exp, $trip);
        }

        foreach ($owed as $hostId => $amount) {
            if ($amount <= 0) {
                continue;
            }
            $already = SpPayment::where('trip_id', $trip->id)
                ->where('service_provider_id', $hostId)
                ->where('service_type', 'experience')
                ->exists();
            if ($already) {
                continue;
            }

            SpPayment::create([
                'trip_id'             => $trip->id,
                'service_provider_id' => $hostId,
                'service_type'        => 'experience',
                'amount_due'          => $amount,
                'amount_paid'         => 0,
                'balance'             => $amount,
                'notes'               => 'Experience host, auto-generated on trip confirmation.',
            ]);
        }
    }

    /**
     * Owe the regional partner their margin.
     *
     * The spec asks for it plainly: "The HRP margin for the trip is also
     * generated as a separate payment entry and appears in the same trip
     * block." It was computed on every trip, stored on it, and shown to HCT
     * with an editable percentage - and then owed to nobody. A partner whose
     * share is calculated but never recorded as payable is a number on a
     * screen, not an obligation.
     *
     * The HRP is not pinned to anything, so the loops above cannot find them:
     * they are found the way they are found everywhere else, by the region the
     * trip visits.
     */
    private function invoiceRegionalPartner(Trip $trip): void
    {
        $amount = (int) round((float) $trip->margin_hrp_amount);
        if ($amount <= 0) {
            return;
        }

        $regionIds = TripRegion::where('trip_id', $trip->id)->pluck('region_id')->filter();
        if ($regionIds->isEmpty()) {
            return;
        }

        $partners = ServiceProvider::whereIn('region_id', $regionIds)
            ->where('status', 'approved')
            ->get()
            ->filter(fn (ServiceProvider $sp) => $sp->hasType('hrp'));

        // One region, one regional partner - but if a trip somehow spans two,
        // the margin is not paid twice over. It is the trip's margin, so it is
        // split between whoever coordinates the trip.
        //
        // The split has to add back up to the margin. Rounding each share on
        // its own and handing everybody the same figure paid out more than was
        // owed: 3,209 between two became 1,605 each, which is 3,210. So the
        // rupees that do not divide are handed out one apiece, to the first
        // partners in turn, and the last partner is not left short either.
        $count = max($partners->count(), 1);
        $base = intdiv($amount, $count);
        $spare = $amount - ($base * $count);
        $shares = [];
        foreach ($partners->values() as $i => $partner) {
            $shares[$partner->id] = $base + ($i < $spare ? 1 : 0);
        }

        foreach ($partners as $partner) {
            $share = $shares[$partner->id];
            $already = SpPayment::where('trip_id', $trip->id)
                ->where('service_provider_id', $partner->id)
                ->where('service_type', 'regional_margin')
                ->exists();
            if ($already) {
                continue;
            }

            SpPayment::create([
                'trip_id'             => $trip->id,
                'service_provider_id' => $partner->id,
                'service_type'        => 'regional_margin',
                'amount_due'          => $share,
                'amount_paid'         => 0,
                'balance'             => $share,
                'notes'               => 'Regional partner margin, auto-generated on trip confirmation.',
            ]);
        }
    }

    /**
     * Best-effort resolve the trip a mutation targets, from whichever id the
     * request carries (trip / day / day-experience / service / reorder list).
     */
    private function resolveTripFromRequest(Request $request): ?Trip
    {
        if ($request->filled('trip_id')) {
            return Trip::find($request->trip_id);
        }
        if ($request->filled('day_id')) {
            return optional(TripDay::find($request->day_id))->trip;
        }
        if ($request->filled('day_experience_id')) {
            return optional(optional(TripDayExperience::find($request->day_experience_id))->tripDay)->trip;
        }
        if ($request->filled('service_id')) {
            return optional(optional(TripDayService::find($request->service_id))->tripDay)->trip;
        }
        $order = $request->get('order');
        if (is_array($order) && !empty($order)) {
            return optional(TripDay::find(reset($order)))->trip;
        }
        return null;
    }

    /**
     * Write an audit-log row for an admin mutation. Best-effort - never breaks
     * the calling action. Records who did what to which model, plus details (#26).
     */
    private function logActivity(string $action, ?string $modelType = null, $modelId = null, array $details = []): void
    {
        try {
            ActivityLog::create([
                'user_id'    => auth()->id(),
                'action'     => $action,
                'model_type' => $modelType,
                'model_id'   => $modelId,
                'details'    => $details ?: null,
                'ip_address' => request()->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('ActivityLog write failed [' . $action . ']: ' . $e->getMessage());
        }
    }

    /**
     * Reject a mutation when it targets a locked (paid/closed) trip.
     * Returns a 423 response to block, or null to allow.
     */
    private function guardLockedTrip(Request $request): ?JsonResponse
    {
        foreach (self::LOCK_EDIT_KEYS as $key) {
            if ($request->has($key)) {
                $trip = $this->resolveTripFromRequest($request);
                // Only about a trip the caller is entitled to. This answered for
                // any id at all, so "locked" and "no such trip" came back
                // differently for somebody else's trip - which told a stranger
                // both that it exists and that it has been paid for. Somebody
                // else's trip falls through to the handler, which refuses it the
                // same way an id that does not exist is refused.
                if ($trip && $this->userOwnsTrip($trip) && $this->tripIsLocked($trip)) {
                    return response()->json([
                        'error' => 'This trip is locked (paid or closed) and can no longer be edited.',
                    ], 423);
                }
                break;
            }
        }
        return null;
    }

    public function index(Request $request): JsonResponse
    {
        try {
            // Central authorization gate - see ACTION_LEVELS. Protects admin
            // actions reachable via the public portal /ajax (shared dispatcher).
            if ($denied = $this->authorizeAction($request)) {
                return $denied;
            }
            // Closed/paid trip lock - no itinerary/price edits after payment.
            if ($locked = $this->guardLockedTrip($request)) {
                return $locked;
            }
            // A trip HCT built by hand is the traveller's to see, not to rebuild.
            if ($held = $this->guardHctBuiltTrip($request)) {
                return $held;
            }

            // ===== AUTH & USER =====
            if ($request->has('userlogin') || $request->has('login')) {
                return $this->userLogin($request);
            }
            if ($request->has('usersignup') || $request->has('register')) {
                return $this->userSignup($request);
            }
            if ($request->has('save_nationality')) {
                return $this->saveNationality($request);
            }
            if ($request->has('update_profile')) {
                return $this->updateProfile($request);
            }
            if ($request->has('upload_profile_photo')) {
                return $this->uploadProfilePhoto($request);
            }
            if ($request->has('change_password')) {
                return $this->changePassword($request);
            }

            // ===== TRAVELLER HOMEPAGE =====
            if ($request->has('get_regions_for_map')) {
                return $this->getRegionsForMap($request);
            }
            if ($request->has('get_experiences_for_discover')) {
                return $this->getExperiencesForDiscover($request);
            }
            if ($request->has('get_experience_detail')) {
                return $this->getExperienceDetail($request);
            }
            if ($request->has('get_reviews')) {
                return $this->getReviews($request);
            }
            if ($request->has('check_review_eligibility')) {
                return $this->checkReviewEligibility($request);
            }
            if ($request->has('submit_review')) {
                return $this->submitReview($request);
            }
            if ($request->has('set_landing_preferences')) {
                return $this->setLandingPreferences($request);
            }
            if ($request->has('chat_with_ai')) {
                return $this->chatWithAi($request);
            }
            if ($request->has('create_trip')) {
                return $this->createTrip($request);
            }
            if ($request->has('get_trip_selected_experiences')) {
                return $this->getTripSelectedExperiences($request);
            }
            if ($request->has('get_trip_timeline')) {
                return $this->getTripTimeline($request);
            }
            if ($request->has('get_chat_history')) {
                return $this->getChatHistory($request);
            }
            if ($request->has('sync_guest_journey')) {
                return $this->syncGuestJourney($request);
            }
            if ($request->has('generate_itinerary')) {
                return $this->generateItinerary($request);
            }
            if ($request->has('add_experience_to_trip')) {
                return $this->addExperienceToTrip($request);
            }
            if ($request->has('remove_experience_from_trip')) {
                return $this->removeExperienceFromTrip($request);
            }
            if ($request->has('prefer_experience')) {
                return $this->preferExperience($request);
            }
            if ($request->has('get_wishlist')) {
                return $this->getWishlist($request);
            }
            if ($request->has('reorder_experiences')) {
                return $this->reorderExperiences($request);
            }
            if ($request->has('update_group_details')) {
                return $this->updateGroupDetails($request);
            }
            if ($request->has('update_trip_start_date')) {
                return $this->updateTripStartDate($request);
            }
            if ($request->has('update_travel_preferences')) {
                return $this->updateTravelPreferences($request);
            }
            if ($request->has('save_trip_name')) {
                return $this->saveTripName($request);
            }
            if ($request->has('add_day_to_trip')) {
                return $this->addDayToTrip($request);
            }
            if ($request->has('remove_day_from_trip')) {
                return $this->removeDayFromTrip($request);
            }
            if ($request->has('get_trip_pricing')) {
                return $this->getTripPricing($request);
            }
            if ($request->has('get_category_providers')) {
                return $this->getCategoryProviders($request);
            }
            if ($request->has('create_razorpay_order')) {
                return $this->createRazorpayOrder($request);
            }
            if ($request->has('log_razorpay_failure')) {
                return $this->logRazorpayFailure($request);
            }
            if ($request->has('verify_razorpay_payment')) {
                return $this->verifyRazorpayPayment($request);
            }
            if ($request->has('get_traveller_payment_history')) {
                return $this->getTravellerPaymentHistory($request);
            }
            if ($request->has('get_trip_impact')) {
                return $this->getTripImpact($request);
            }
            if ($request->has('contact_form')) {
                return $this->contactForm($request);
            }
            if ($request->has('request_support')) {
                return $this->requestSupport($request);
            }
            if ($request->has('subscribe_newsletter')) {
                return $this->subscribeNewsletter($request);
            }
            if ($request->has('get_user_trips')) {
                return $this->getUserTrips($request);
            }
            if ($request->has('reopen_trip')) {
                return $this->reopenTrip($request);
            }
            if ($request->has('erase_trip')) {
                return $this->eraseTrip($request);
            }

            // ===== HCT DASHBOARD =====
            if ($request->has('get_dashboard_stats')) {
                return $this->getDashboardStats($request);
            }
            if ($request->has('create_hct_user')) {
                return $this->createHctUser($request);
            }
            if ($request->has('update_hct_user')) {
                return $this->updateHctUser($request);
            }
            if ($request->has('deactivate_hct_user')) {
                return $this->deactivateHctUser($request);
            }
            if ($request->has('get_system_lists')) {
                return $this->getSystemLists($request);
            }
            if ($request->has('save_system_list_item')) {
                return $this->saveSystemListItem($request);
            }
            if ($request->has('deactivate_system_list_item')) {
                return $this->deactivateSystemListItem($request);
            }
            if ($request->has('delete_system_list_item')) {
                return $this->deleteSystemListItem($request);
            }
            if ($request->has('reset_hct_user_password')) {
                return $this->resetHctUserPassword($request);
            }
            if ($request->has('get_ai_prompts')) {
                return $this->getAiPrompts($request);
            }
            if ($request->has('save_ai_prompt')) {
                return $this->saveAiPrompt($request);
            }
            if ($request->has('delete_ai_prompt')) {
                return $this->deleteAiPrompt($request);
            }
            if ($request->has('get_activity_logs')) {
                return $this->getActivityLogs($request);
            }
            if ($request->has('get_newsletter_send_count')) {
                return $this->getNewsletterSendCount($request);
            }
            if ($request->has('send_newsletter_campaign')) {
                return $this->sendNewsletterCampaign($request);
            }
            if ($request->has('set_subscriber_status')) {
                return $this->setSubscriberStatus($request);
            }
            if ($request->has('get_sp_pricing')) {
                return $this->getSpPricing($request);
            }
            if ($request->has('save_sp_pricing_rows')) {
                return $this->saveSpPricingRows($request);
            }
            if ($request->has('save_sp_pricing')) {
                return $this->saveSpPricing($request);
            }
            if ($request->has('delete_sp_pricing')) {
                return $this->deleteSpPricing($request);
            }
            if ($request->has('get_pending_pricing')) {
                return $this->getPendingPricing($request);
            }
            if ($request->has('approve_pricing')) {
                return $this->approvePricing($request);
            }
            if ($request->has('reject_pricing')) {
                return $this->rejectPricing($request);
            }
            if ($request->has('get_pending_experiences')) {
                return $this->getPendingExperiences($request);
            }
            if ($request->has('approve_experience')) {
                return $this->approveExperience($request);
            }
            if ($request->has('reject_experience')) {
                return $this->rejectExperience($request);
            }
            if ($request->has('get_room_availability')) {
                return $this->getRoomAvailability($request);
            }
            if ($request->has('get_support_requests')) {
                return $this->getSupportRequests($request);
            }
            if ($request->has('resolve_support_request')) {
                return $this->resolveSupportRequest($request);
            }
            if ($request->has('chat_with_ai_hct')) {
                return $this->chatWithAiHct($request);
            }
            if ($request->has('get_pending_payments')) {
                return $this->getPendingPayments($request);
            }
            if ($request->has('get_lead_reminders')) {
                return $this->getLeadReminders($request);
            }
            if ($request->has('get_leads')) {
                return $this->getLeads($request);
            }
            if ($request->has('save_travel_legs')) {
                return $this->saveTravelLegs($request);
            }
            if ($request->has('get_lead_delete_preview')) {
                return $this->getLeadDeletePreview($request);
            }
            if ($request->has('delete_lead')) {
                return $this->deleteLead($request);
            }
            if ($request->has('update_lead')) {
                return $this->updateLead($request);
            }
            if ($request->has('get_lead_history')) {
                return $this->getLeadHistory($request);
            }
            if ($request->has('create_lead')) {
                return $this->createLead($request);
            }
            if ($request->has('create_trip_for_traveller')) {
                return $this->createTripForTraveller($request);
            }
            if ($request->has('add_trip_region')) {
                return $this->addTripRegion($request);
            }
            if ($request->has('remove_trip_region')) {
                return $this->removeTripRegion($request);
            }
            if ($request->has('get_upcoming_trips')) {
                return $this->getUpcomingTrips($request);
            }
            if ($request->has('get_trips_by_date_range')) {
                return $this->getTripsByDateRange($request);
            }
            if ($request->has('get_calendar_trips')) {
                return $this->getCalendarTrips($request);
            }
            if ($request->has('get_sp_payments')) {
                return $this->getSpPayments($request);
            }
            if ($request->has('create_sp_payment')) {
                return $this->createSpPayment($request);
            }
            if ($request->has('add_sp_payment_entry')) {
                return $this->addSpPaymentEntry($request);
            }
            if ($request->has('edit_sp_payment_entry')) {
                return $this->editSpPaymentEntry($request);
            }
            if ($request->has('get_sp_payment_history')) {
                return $this->getSpPaymentHistory($request);
            }
            if ($request->has('get_traveller_payments_overview')) {
                return $this->getTravellerPaymentsOverview($request);
            }
            if ($request->has('get_gst_report')) {
                return $this->getGstReport($request);
            }
            if ($request->has('get_providers')) {
                return $this->getProviders($request);
            }
            if ($request->has('import_providers')) {
                return $this->importProviders($request);
            }
            if ($request->has('add_provider')) {
                return $this->addProvider($request);
            }
            if ($request->has('quick_add_provider')) {
                return $this->quickAddProvider($request);
            }
            if ($request->has('edit_provider')) {
                return $this->editProvider($request);
            }
            if ($request->has('get_provider_trips')) {
                return $this->getProviderTrips($request);
            }
            if ($request->has('get_provider_payment_history')) {
                return $this->getProviderPaymentHistory($request);
            }
            if ($request->has('get_traveler_trips')) {
                return $this->getTravelerTrips($request);
            }
            if ($request->has('get_traveler_payment_history')) {
                return $this->getTravelerPaymentHistory($request);
            }
            if ($request->has('get_provider_applications')) {
                return $this->getProviderApplications($request);
            }
            if ($request->has('approve_provider')) {
                return $this->approveProvider($request);
            }
            if ($request->has('reject_provider')) {
                return $this->rejectProvider($request);
            }
            if ($request->has('remove_provider')) {
                return $this->removeProvider($request);
            }
            if ($request->has('bulk_remove_providers')) {
                return $this->bulkRemoveProviders($request);
            }

            // ===== REGION MANAGEMENT =====
            if ($request->has('get_regions_list')) {
                return $this->getRegionsList($request);
            }
            if ($request->has('save_region')) {
                return $this->saveRegion($request);
            }
            if ($request->has('toggle_region')) {
                return $this->toggleRegion($request);
            }
            if ($request->has('delete_region')) {
                return $this->deleteRegion($request);
            }
            if ($request->has('bulk_delete_regions')) {
                return $this->bulkDeleteRegions($request);
            }

            // ===== CURRENCY MANAGEMENT =====
            if ($request->has('get_currencies_list')) {
                return $this->getCurrenciesList($request);
            }
            if ($request->has('save_currency')) {
                return $this->saveCurrency($request);
            }
            if ($request->has('toggle_currency')) {
                return $this->toggleCurrency($request);
            }
            if ($request->has('delete_currency')) {
                return $this->deleteCurrency($request);
            }
            if ($request->has('bulk_delete_currencies')) {
                return $this->bulkDeleteCurrencies($request);
            }

            // ===== EXPERIENCE & RP MANAGEMENT =====
            if ($request->has('get_experiences_list')) {
                return $this->getExperiencesList($request);
            }
            if ($request->has('save_experience')) {
                return $this->saveExperience($request);
            }
            if ($request->has('disable_experience')) {
                return $this->disableExperience($request);
            }
            if ($request->has('delete_experience')) {
                return $this->deleteExperience($request);
            }
            if ($request->has('bulk_delete_experiences')) {
                return $this->bulkDeleteExperiences($request);
            }
            if ($request->has('get_regenerative_projects')) {
                return $this->getRegenerativeProjects($request);
            }
            if ($request->has('save_regenerative_project')) {
                return $this->saveRegenerativeProject($request);
            }
            if ($request->has('disable_regenerative_project')) {
                return $this->disableRegenerativeProject($request);
            }
            if ($request->has('bulk_delete_regenerative_projects')) {
                return $this->bulkDeleteRegenerativeProjects($request);
            }

            // ===== TRIP MANAGER =====
            if ($request->has('get_trip_info')) {
                return $this->getTripInfo($request);
            }
            if ($request->has('update_trip_info')) {
                return $this->updateTripInfo($request);
            }
            if ($request->has('add_traveller_payment')) {
                return $this->addTravellerPayment($request);
            }
            if ($request->has('get_traveller_payment_history')) {
                return $this->getTravellerPaymentHistory($request);
            }
            if ($request->has('edit_traveller_payment')) {
                return $this->editTravellerPayment($request);
            }
            if ($request->has('get_trip_itinerary')) {
                return $this->getTripItinerary($request);
            }
            if ($request->has('search_experiences_for_trip')) {
                return $this->searchExperiencesForTrip($request);
            }
            if ($request->has('add_experience_to_day')) {
                return $this->addExperienceToDay($request);
            }
            if ($request->has('remove_experience_from_day')) {
                return $this->removeExperienceFromDay($request);
            }
            if ($request->has('reorder_trip_days')) {
                return $this->reorderTripDays($request);
            }
            if ($request->has('update_trip_day')) {
                return $this->updateTripDay($request);
            }
            if ($request->has('add_trip_day')) {
                return $this->addTripDay($request);
            }
            if ($request->has('remove_trip_day')) {
                return $this->removeTripDay($request);
            }
            if ($request->has('get_day_services')) {
                return $this->getDayServices($request);
            }
            if ($request->has('add_day_service')) {
                return $this->addDayService($request);
            }
            if ($request->has('add_service_to_days')) {
                return $this->addServiceToDays($request);
            }
            if ($request->has('set_itinerary_visibility')) {
                return $this->setItineraryVisibility($request);
            }
            if ($request->has('cancel_trip')) {
                return $this->cancelTrip($request);
            }
            if ($request->has('get_cancel_info')) {
                return $this->getCancelInfo($request);
            }
            if ($request->has('apply_trip_credit')) {
                return $this->applyTripCredit($request);
            }
            if ($request->has('set_service_actual_cost')) {
                return $this->setServiceActualCost($request);
            }
            if ($request->has('edit_day_service')) {
                return $this->editDayService($request);
            }
            if ($request->has('remove_day_service')) {
                return $this->removeDayService($request);
            }
            if ($request->has('change_day_service_provider')) {
                return $this->changeDayServiceProvider($request);
            }
            if ($request->has('request_ai_recalculation')) {
                return $this->requestAiRecalculation($request);
            }

            // ===== SP APPLICATION =====
            if ($request->has('submit_sp_application')) {
                return $this->submitSpApplication($request);
            }

            // ===== SP AVAILABILITY (Portal) =====
            if ($request->has('get_sp_calendar')) {
                return $this->getSpCalendar($request);
            }
            if ($request->has('sp_block_dates')) {
                return $this->spBlockDates($request);
            }
            if ($request->has('sp_unblock_dates')) {
                return $this->spUnblockDates($request);
            }
            if ($request->has('sp_save_ical_url')) {
                return $this->spSaveIcalUrl($request);
            }
            if ($request->has('sp_sync_ical_now')) {
                return $this->spSyncIcalNow($request);
            }
            if ($request->has('update_sp_photo')) {
                return $this->updateSpPhoto($request);
            }
            if ($request->has('update_sp_profile')) {
                return $this->updateSpProfile($request);
            }
            if ($request->has('add_sp_document')) {
                return $this->addSpDocument($request);
            }
            if ($request->has('get_hrp_region_providers')) {
                return $this->getHrpRegionProviders($request);
            }

            if ($request->has('get_sp_assigned_trips')) {
                return $this->getSpAssignedTrips($request);
            }

            if ($request->has('get_sp_dashboard')) {
                return $this->getSpDashboard($request);
            }

            // ===== SP EXPERIENCES (HLH hosts author their own) =====
            if ($request->has('get_sp_experiences')) {
                return $this->getSpExperiences($request);
            }
            if ($request->has('save_sp_experience')) {
                return $this->saveSpExperience($request);
            }
            if ($request->has('toggle_sp_experience')) {
                return $this->toggleSpExperience($request);
            }
            if ($request->has('delete_sp_experience')) {
                return $this->deleteSpExperience($request);
            }

            // ===== SP AVAILABILITY (Admin) =====
            if ($request->has('admin_get_sp_calendar')) {
                return $this->adminGetSpCalendar($request);
            }
            if ($request->has('admin_sp_block_dates')) {
                return $this->adminSpBlockDates($request);
            }
            if ($request->has('admin_sp_unblock_dates')) {
                return $this->adminSpUnblockDates($request);
            }

            // ===== SETTINGS & PDF =====
            if ($request->has('get_settings')) {
                return $this->getSettings($request);
            }
            if ($request->has('save_settings')) {
                return $this->saveSettings($request);
            }
            if ($request->has('get_pdf_templates')) {
                return $this->getPdfTemplates($request);
            }
            if ($request->has('save_pdf_template')) {
                return $this->savePdfTemplate($request);
            }

            return response()->json(['error' => 'Unknown action'], 400);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['error' => $e->validator->errors()->first()], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Not found'], 404);
        } catch (\Exception $e) {
            // A code the member can quote and that appears beside the entry in
            // the log. "Something went wrong" left an admin with nothing to
            // report and nothing to search for, which is how a save that had
            // been failing for days went undiagnosed.
            $reference = strtoupper(substr(md5($e->getMessage() . microtime()), 0, 6));

            \Log::error("AjaxController error [{$reference}]: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            // A schema the code has outgrown is worth naming. It is the one
            // failure here an admin can act on - the site was deployed without
            // its database update - and saying so gives away nothing, unlike
            // the driver's own message below.
            $outgrown = $e instanceof \Illuminate\Database\QueryException
                && in_array($e->getCode(), ['42S22', '42S02'], true);

            // Otherwise the message only travels when debugging. A driver
            // exception carries the whole failing statement - table, columns,
            // values, and the host, port and database name - and this handed
            // it to whoever made the request, on the live site as much as
            // here. Anything a member is meant to act on is a 422 raised above.
            return response()->json(array_filter([
                'error' => $outgrown
                    ? "This site's database is missing an update the current version needs, so nothing can be saved here until it is applied. Please send HECO reference {$reference}."
                    : "Something went wrong. Please try again, or contact HECO with reference {$reference} if it keeps happening.",
                'reference' => $reference,
                'message' => config('app.debug') ? $e->getMessage() : null,
            ]), 500);
        }
    }

    /**
     * Admin domain AJAX entry point - delegates to the same index() method.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        // Handle admin-specific login
        if ($request->has('adminlogin')) {
            return $this->adminLogin($request);
        }
        // All other actions go through the standard dispatcher
        return $this->index($request);
    }

    /**
     * Portal domain AJAX entry point - delegates to the same index() method.
     */
    public function portalIndex(Request $request): JsonResponse
    {
        return $this->index($request);
    }

    /**
     * Admin login - validates credentials and checks for HCT role.
     */
    protected function adminLogin(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        // Scoped to HCT roles rather than matching on email alone: the same
        // address may also belong to a traveller, and an unscoped lookup would
        // find that row first and reject the admin who owns this door.
        $user = User::findByCredentials($request->email, $request->password, User::HCT_ROLES);
        if (!$user) {
            // Distinguish "not an admin" from "wrong password" only when the
            // credentials are otherwise good, so this stays useless as an
            // account-probe for anyone who does not already know the password.
            if (User::findByCredentials($request->email, $request->password, User::PORTAL_ROLES)) {
                return response()->json(['error' => 'Admin accounts only. Use the portal to log in.'], 403);
            }
            return response()->json(['error' => 'Invalid credentials'], 401);
        }

        Auth::login($user);
        $request->session()->regenerate();
        return response()->json(['success' => true, 'redirect' => '/dashboard']);
    }

    // ===========================
    // AUTH & USER
    // ===========================

    protected function userLogin(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "email" => "required|email",
            "password" => "required",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // Capture guest trip data BEFORE login (session regenerate will lose it)
        $guestTrip = session('guest_trip');
        $guestChat = session('guest_chat');

        // Portal-side roles first - this door belongs to travellers and
        // providers, so when an address is held by both a traveller and an HCT
        // login it is the traveller's account that opens here. An HCT-only
        // address still gets in (and is redirected to the admin domain below),
        // which is how it has always worked.
        $user = User::findByCredentials($request->email, $request->password, User::PORTAL_ROLES)
            ?: User::findByCredentials($request->email, $request->password, User::HCT_ROLES);

        if ($user) {
            Auth::login($user, $request->boolean("remember"));
            $request->session()->regenerate();

            // Sync guest trip directly into DB (don't rely on separate AJAX call)
            $syncedTripId = null;
            if ($user->isTraveller() && !empty($guestTrip['experience_ids'] ?? [])) {
                $syncedTripId = $this->syncGuestTripToDb($user, $guestTrip, $guestChat ?: []);
            }
            session()->forget(['guest_chat', 'guest_trip']);

            // Check if traveller has any planned journey
            $hasTrip = $syncedTripId || ($user->isTraveller() && $user->trips()
                ->whereIn('status', ['not_confirmed'])
                ->where(fn($q) => $q->whereHas('selectedExperiences')->orWhereHas('tripDays'))
                ->exists());

            $redirect = match(true) {
                $user->isHct() => '//' . config('app.admin_domain') . '/dashboard',
                $user->isServiceProvider() => "/sp/dashboard",
                $syncedTripId !== null => "/home?trip_id={$syncedTripId}&tab=journey",
                $hasTrip => "/home?tab=journey",
                default => "/home",
            };

            return response()->json(["success" => true, "redirect" => $redirect, "trip_id" => $syncedTripId]);
        }

        return response()->json(["error" => "Invalid credentials"], 401);
    }

    protected function userSignup(Request $request): JsonResponse
    {
        // Accept either full_name or first_name + last_name
        $fullName = $request->full_name ?? trim(($request->first_name ?? '') . ' ' . ($request->last_name ?? ''));
        $request->merge(["full_name" => $fullName]);

        $validator = Validator::make($request->all(), [
            "full_name" => "required|string|max:255",
            // Unique among travellers, not across the whole table: the address
            // may already carry this person's provider or HCT login, and that
            // is not a reason to refuse them a traveller account.
            "email" => ["required", "email", User::uniqueEmailRule(['traveller'])],
            "password" => "required|min:8|confirmed",
            "phone" => "nullable|string|max:20",
            "address1" => "nullable|string|max:500",
            "address2" => "nullable|string|max:500",
            "city" => "nullable|string|max:100",
            "state" => "nullable|string|max:100",
            "country" => "nullable|string|in:" . implode(',', config('countries.list')),
            "postal_code" => "nullable|string|max:20",
            "nationality" => "required|string|in:" . implode(',', config('countries.list')),
            "gender" => "nullable|in:male,female,other,prefer_not_to_say",
            "date_of_birth" => "nullable|date|before:today",
        ], [
            "nationality.required" => "Please select your nationality.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // Capture guest trip data BEFORE creating user (Auth::login regenerates session)
        $guestTrip = session('guest_trip');
        $guestChat = session('guest_chat');

        $user = User::create([
            "full_name" => $fullName,
            "email" => $request->email,
            "password" => $request->password,
            "auth_type" => "email",
            "user_role" => "traveller",
            "mobile" => $request->phone,
            "address1" => $request->address1,
            "address2" => $request->address2,
            "city" => $request->city,
            "state" => $request->state,
            "country" => $request->country,
            "postal_code" => $request->postal_code,
            "nationality" => $request->nationality,
            "gender" => $request->gender,
            "date_of_birth" => $request->date_of_birth,
        ]);

        $this->sendMail($user->email, new WelcomeEmail($user->full_name, \App\Support\SiteUrl::portal('/home')), 'welcome:' . $user->id);

        Auth::login($user);

        // Sync guest trip directly into DB
        $syncedTripId = null;
        if (!empty($guestTrip['experience_ids'] ?? [])) {
            $syncedTripId = $this->syncGuestTripToDb($user, $guestTrip, $guestChat ?: []);
        }
        session()->forget(['guest_chat', 'guest_trip']);

        $redirect = $syncedTripId ? "/home?trip_id={$syncedTripId}&tab=journey" : "/home";
        return response()->json(["success" => true, "redirect" => $redirect, "trip_id" => $syncedTripId]);
    }

    /**
     * Lightweight endpoint for the post-social-login nationality prompt.
     * Social signups bypass the signup form (which requires nationality), so we
     * collect it on first login. Also seeds traveller_origin on the user's
     * existing trips that don't have one yet.
     */
    protected function saveNationality(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(["error" => "Not authenticated"], 401);
        }

        $validator = Validator::make($request->all(), [
            "nationality" => "required|string|in:" . implode(',', config('countries.list')),
        ], [
            "nationality.required" => "Please select your nationality.",
            "nationality.in" => "Please select a valid nationality.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $user->update(["nationality" => $request->nationality]);

        // Apply the derived origin to the traveller's trips that don't yet have
        // one, so their current trip reflects it immediately (editable in admin).
        $origin = $user->travellerOrigin();
        if ($origin) {
            $user->trips()->whereNull('traveller_origin')->update(['traveller_origin' => $origin]);
        }

        return response()->json(["success" => true]);
    }

    protected function updateProfile(Request $request): JsonResponse
    {
        $user = Auth::user();
        $validator = Validator::make($request->all(), [
            "full_name" => "sometimes|required|string|max:255",
            "mobile" => "nullable|string|max:20",
            "address1" => "nullable|string|max:500",
            "address2" => "nullable|string|max:500",
            "city" => "nullable|string|max:100",
            "state" => "nullable|string|max:100",
            "country" => "nullable|string|in:" . implode(',', config('countries.list')),
            "postal_code" => "nullable|string|max:20",
            "nationality" => "nullable|string|in:" . implode(',', config('countries.list')),
            "gender" => "nullable|in:male,female,other,prefer_not_to_say",
            "date_of_birth" => "nullable|date|before:today",
            "newsletter_optin" => "nullable|boolean",
            "portal_notify_optin" => "nullable|boolean",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $fieldLabels = [
            'full_name' => 'Full name',
            'mobile' => 'Mobile',
            'address1' => 'Address line 1',
            'address2' => 'Address line 2',
            'city' => 'City',
            'state' => 'State',
            'country' => 'Country',
            'postal_code' => 'Postal code',
            'nationality' => 'Nationality',
            'gender' => 'Gender',
            'date_of_birth' => 'Date of birth',
            'newsletter_optin' => 'Newsletter subscription',
            'portal_notify_optin' => 'Portal notifications',
        ];
        $incoming = $request->only(array_keys($fieldLabels));
        // Normalise the checkbox-style fields to real booleans before storing.
        foreach (['newsletter_optin', 'portal_notify_optin'] as $boolField) {
            if (array_key_exists($boolField, $incoming)) {
                $incoming[$boolField] = $request->boolean($boolField);
            }
        }
        $changes = [];
        foreach ($incoming as $field => $newValue) {
            $current = $user->{$field};
            if ($field === 'date_of_birth' && $current) {
                $current = $current->format('Y-m-d');
            }
            if (in_array($field, ['newsletter_optin', 'portal_notify_optin'], true)) {
                if ((bool) $current !== (bool) $newValue) {
                    $changes[$fieldLabels[$field]] = $newValue ? 'On' : 'Off';
                }
                continue;
            }
            if ((string) ($current ?? '') !== (string) ($newValue ?? '')) {
                $changes[$fieldLabels[$field]] = $newValue;
            }
        }

        $user->update($incoming);

        if (!empty($changes) && $user->email) {
            $this->sendMail(
                $user->email,
                new ProfileUpdatedEmail($user->full_name ?: 'there', $changes, now()->format('d M Y, h:i A')),
                'profile_updated:' . $user->id
            );
        }

        return response()->json(["success" => true, "message" => "Profile updated"]);
    }

    protected function uploadProfilePhoto(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(["error" => "Please log in."], 401);
        }

        $validator = Validator::make($request->all(), [
            "profile_photo" => "required|file|mimes:jpg,jpeg,png,webp|max:4096",
        ], [
            "profile_photo.mimes" => "Please choose a JPG, PNG or WEBP image.",
            "profile_photo.max"   => "The image must be 4 MB or smaller.",
            "profile_photo.required" => "Please choose an image to upload.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $file = $request->file("profile_photo");
        if (!$file->isValid() || !str_starts_with((string) $file->getMimeType(), 'image/')) {
            return response()->json(["error" => "That file does not look like a valid image."], 422);
        }

        $path = \App\Services\ImageUploadService::storeUploadedImage($file, 'users', 512);
        if (!$path) {
            return response()->json(["error" => "Could not process the image. Please try a different file."], 422);
        }

        // Remove the previous locally-stored photo (never touch remote OAuth URLs).
        $previous = $user->avatar;
        $user->update(["avatar" => $path]);
        if ($previous && $previous !== $path) {
            \App\Services\ImageUploadService::deleteLocal($previous);
        }

        return response()->json([
            "success"  => true,
            "message"  => "Profile photo updated",
            "avatar"   => $path,
        ]);
    }

    protected function changePassword(Request $request): JsonResponse
    {
        $user = Auth::user();
        $validator = Validator::make($request->all(), [
            "current_password" => "required",
            "new_password" => "required|min:8|confirmed",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json(["error" => "Current password is incorrect"], 422);
        }

        $user->update(["password" => $request->new_password]);

        if ($user->email) {
            $this->sendMail(
                $user->email,
                new PasswordChangedEmail($user->full_name ?: 'there', now()->format('d M Y, h:i A')),
                'password_changed:' . $user->id
            );
        }

        return response()->json(["success" => true, "message" => "Password changed"]);
    }

    // ===========================
    // TRAVELLER HOMEPAGE
    // ===========================

    protected function getRegionsForMap(Request $request): JsonResponse
    {
        $regions = Region::where("is_active", true)
            ->whereNotNull("latitude")
            ->whereNotNull("longitude")
            ->orderBy("sort_order")
            ->get(["id", "name", "slug", "description", "continent", "country", "latitude", "longitude", "image", "external_url"]);
        return response()->json(["regions" => $regions]);
    }

    protected function getExperiencesForDiscover(Request $request): JsonResponse
    {
        $query = Experience::live()->with(["region", "hlh", "days"])
            // A stay quotes the cheapest room it offers; without this
            // aggregate every stay card would fetch its own rates.
            ->withRoomRateFrom();

        if ($request->filled("continent")) {
            $query->whereHas("region", function ($q) use ($request) {
                $q->where("continent", $request->continent);
            });
        }
        if ($request->filled("country")) {
            $query->whereHas("region", function ($q) use ($request) {
                $q->where("country", $request->country);
            });
        }
        if ($request->filled("region_id")) {
            $query->where("region_id", $request->region_id);
        }
        if ($request->filled("type")) {
            $query->where("type", $request->type);
        }
        if ($request->filled("difficulty")) {
            $query->where("difficulty_level", $request->difficulty);
        }
        if ($request->filled("duration_type")) {
            $query->where("duration_type", $request->duration_type);
        }
        if ($request->filled("search")) {
            $search = trim($request->search);
            $words = preg_split('/\s+/', strtolower($search));
            $query->where(function($q) use ($search, $words) {
                // Full phrase match
                $q->where("name", "like", "%{$search}%")
                  ->orWhere("short_description", "like", "%{$search}%")
                  ->orWhere("type", "like", "%{$search}%");
                // Individual word matches (including stripped plural)
                foreach ($words as $word) {
                    $stem = rtrim($word, 's');
                    $q->orWhere("name", "like", "%{$word}%")
                      ->orWhere("short_description", "like", "%{$word}%")
                      ->orWhere("type", "like", "%{$word}%");
                    if ($stem !== $word && strlen($stem) >= 3) {
                        $q->orWhere("name", "like", "%{$stem}%")
                          ->orWhere("short_description", "like", "%{$stem}%")
                          ->orWhere("type", "like", "%{$stem}%");
                    }
                }
            });
        }
        if ($request->filled("month")) {
            // Both spellings, because the column holds both. The admin form
            // posts checkbox values, which arrive as strings and are stored as
            // ["3","4"]; anything written from code tends to store [3,4]. This
            // asked only for the number, so every listing that had months set
            // was hidden in all twelve months and only the ones with no months
            // at all came through, via the orWhereNull below.
            $month = (int) $request->month;
            $query->where(function ($q) use ($month) {
                $q->whereJsonContains("available_months", $month)
                  ->orWhereJsonContains("available_months", (string) $month)
                  ->orWhereNull("available_months");
            });
        }

        $experiences = $query->withCount('reviews')
            ->withAvg('reviews', 'rating')
            ->orderBy("sort_order")
            ->paginate(12);

        // Public endpoint: strip the host's cost breakdown and HECO's margin.
        $experiences->getCollection()->each->makeHidden(Experience::INTERNAL_COLUMNS);

        return response()->json($experiences);
    }

    protected function getExperienceDetail(Request $request): JsonResponse
    {
        $experience = Experience::with(["region", "hlh", "regenerativeProject", "days"])
            ->where("id", $request->experience_id)
            ->live()
            ->first();

        if (!$experience) {
            return response()->json(["error" => "Experience not found"], 404);
        }
        return response()->json(["experience" => $experience->makeHidden(Experience::INTERNAL_COLUMNS)]);
    }

    protected function checkReviewEligibility(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(['eligible' => false]);
        }

        $expId = $request->experience_id;
        $hasCompleted = Trip::where('user_id', Auth::id())
            ->where('status', 'completed')
            ->whereHas('tripDays.experiences', function ($q) use ($expId) {
                $q->where('experience_id', $expId);
            })
            ->exists();

        return response()->json([
            'eligible' => $hasCompleted,
        ]);
    }

    protected function getReviews(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'experience_id' => 'required|integer|exists:experiences,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $reviews = Review::where('experience_id', $request->experience_id)
            ->with('user:id,full_name,avatar')
            ->orderByDesc('created_at')
            ->paginate(10);

        return response()->json([
            'success' => true,
            'reviews' => $reviews->items(),
            'has_more' => $reviews->hasMorePages(),
            'next_page' => $reviews->hasMorePages() ? $reviews->currentPage() + 1 : null,
        ]);
    }

    protected function submitReview(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(['error' => 'Login required to submit a review.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'experience_id' => 'required|integer|exists:experiences,id',
            'rating' => 'required|integer|min:1|max:5',
            'title' => 'nullable|string|max:100',
            'body' => 'required|string|max:1000',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        // Only travellers who completed a trip with this experience can review
        $hasCompleted = Trip::where('user_id', Auth::id())
            ->where('status', 'completed')
            ->whereHas('tripDays.experiences', function ($q) use ($request) {
                $q->where('experience_id', $request->experience_id);
            })
            ->exists();
        if (!$hasCompleted) {
            return response()->json(['error' => 'You can only review experiences from your completed trips.'], 422);
        }

        // One review per user per experience - update the existing one rather than 500 on the unique index.
        $review = Review::updateOrCreate(
            ['user_id' => Auth::id(), 'experience_id' => $request->experience_id],
            ['rating' => $request->rating, 'title' => $request->title, 'body' => $request->body]
        );

        $review->load('user:id,full_name,avatar');

        $avgRating = Review::where('experience_id', $request->experience_id)->avg('rating');
        $reviewCount = Review::where('experience_id', $request->experience_id)->count();

        return response()->json([
            'success' => true,
            'review' => $review,
            'avg_rating' => round($avgRating, 1),
            'review_count' => $reviewCount,
        ]);
    }

    protected function setLandingPreferences(Request $request): JsonResponse
    {
        $preferences = $request->only(["travel_style", "interests", "duration", "group_size", "budget_range"]);
        session(["landing_preferences" => $preferences]);
        return response()->json(["success" => true]);
    }

    /**
     * The region the traveller named, reading the messages in the order given
     * and stopping at the first that names one.
     *
     * Only regions with something live in them count, since those are the only
     * ones that can be offered. "Spiti" finds Spiti Valley: people leave off
     * the last word. A message naming two has not chosen, so it finds none.
     */
    protected function regionNamedIn(array $messages): ?Region
    {
        $regions = Region::where('is_active', true)
            ->whereHas('experiences', fn ($q) => $q->live())
            ->get(['id', 'name', 'country', 'continent']);

        foreach ($messages as $message) {
            $named = $regions->filter(function (Region $region) use ($message) {
                $short = preg_replace('/\s+(valley|region|islands|canyon)$/i', '', $region->name);

                return preg_match('/\b' . preg_quote($short, '/') . '\b/iu', (string) $message) === 1;
            });

            if ($named->isNotEmpty()) {
                return $named->count() === 1 ? $named->first() : null;
            }
        }

        return null;
    }

    protected function chatWithAi(Request $request): JsonResponse
    {
        set_time_limit(120);

        $validator = Validator::make($request->all(), [
            "message" => "required|string|max:2000",
            "trip_id" => "nullable",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $user = Auth::user();
        $isGuest = !$user;

        // Build conversation history. Keep only the last few turns - Groq's free tier
        // is capped at 6000 tokens/minute and chat history is the biggest variable cost.
        if ($isGuest) {
            $guestChat = session("guest_chat", []);
            $guestChat[] = ["role" => "user", "content" => $request->message];
            if (count($guestChat) > 8) {
                $guestChat = array_slice($guestChat, -8);
            }
            $history = $guestChat;
            $gt = $this->guestTrip();
            $selectedExpIds = $gt['experience_ids'] ?? [];
            // Build region anchor points from selected experiences
            $regionAnchors = [];
            if (!empty($selectedExpIds)) {
                $regionAnchors = Region::whereHas('experiences', fn($q) => $q->whereIn('id', $selectedExpIds))
                    ->whereNotNull('anchor_points')
                    ->get()
                    ->mapWithKeys(fn($r) => [$r->name => $r->anchor_points])
                    ->toArray();
            }
            $tripContext = json_encode([
                "trip_id" => "guest",
                "adults" => $gt["adults"] ?? 0,
                "children" => $gt["children"] ?? 0,
                "start_location" => $gt["start_location"] ?? null,
                "end_location" => $gt["end_location"] ?? null,
                "start_date" => $gt["start_date"] ?? null,
                "end_date" => $gt["end_date"] ?? null,
                "anchor_point" => $gt["anchor_point"] ?? null,
                "pickup_preference" => $gt["pickup_preference"] ?? null,
                "region_anchor_points" => $regionAnchors,
                "preferences" => session("landing_preferences", []),
                "selected_count" => count($selectedExpIds),
            ]);
            $userName = $gt["traveller_name"] ?? "Traveller";
            $trip = null;
        } else {
            // The traveller's open trip, and only a new one when they have
            // none - which is what `ensureAuthTrip` has always done and what
            // every other handler here calls.
            //
            // This asked for a trip_id and made a brand new trip whenever one
            // did not arrive, which is most turns: the page sends whatever it
            // was rendered with, and that is empty until a trip exists. So a
            // chat turn made a trip, and a lead, and the next turn made
            // another. The new trip carried the newest updated_at, so it won
            // the ordering every other handler resolves by, and the journey
            // the traveller had built stopped being the one they were shown -
            // the fault the client reported as not being able to see their
            // journey, still happening after the ordering itself was fixed.
            $trip = $this->ensureAuthTrip($request);
            if ($trip->wasRecentlyCreated) {
                app(LeadService::class)->createOrGetLead($trip);
            }
            AiConversation::create([
                "trip_id" => $trip->id,
                "user_id" => $user->id,
                "role" => "user",
                "content" => $request->message,
                "context_type" => "traveller_chat",
            ]);
            $history = AiConversation::where("trip_id", $trip->id)
                ->where("context_type", "traveller_chat")
                ->orderByDesc("created_at")
                ->limit(8)
                ->get()
                ->reverse()
                ->values()
                ->map(fn($m) => ["role" => $m->role, "content" => $m->content])
                ->toArray();
            // Build region anchor points from selected experiences
            $regionAnchors = [];
            $selectedExpIds = $trip->selectedExperiences()->pluck('experience_id')->toArray();
            if (!empty($selectedExpIds)) {
                $regionAnchors = Region::whereHas('experiences', fn($q) => $q->whereIn('id', $selectedExpIds))
                    ->whereNotNull('anchor_points')
                    ->get()
                    ->mapWithKeys(fn($r) => [$r->name => $r->anchor_points])
                    ->toArray();
            }
            $tripContext = json_encode([
                "trip_id" => $trip->id,
                "adults" => $trip->adults,
                "children" => $trip->children,
                "start_location" => $trip->start_location,
                "end_location" => $trip->end_location,
                "start_date" => $trip->start_date,
                "end_date" => $trip->end_date,
                "anchor_point" => $trip->anchor_point,
                "pickup_preference" => $trip->pickup_preference,
                "region_anchor_points" => $regionAnchors,
                "preferences" => session("landing_preferences", []),
                "selected_count" => count($selectedExpIds),
            ]);
            $userName = $user->full_name ?? "Traveller";
        }

        // Three-stage catalog scoping (keeps tokens bounded while preventing
        // the AI from hallucinating experiences):
        //   A) Selections exist  → send only the selected experiences.
        //   B) No selections, but a region is resolvable from page filters or
        //      the trip's regions → send a lightweight catalog for THAT region.
        //   C) Nothing in scope → send an empty catalog AND a region list so
        //      the AI asks the traveller which region first instead of inventing.
        $expCols = ['id', 'name', 'type', 'region_id', 'category', 'duration_type', 'duration_days', 'difficulty_level', 'base_cost_per_person', 'price_currency', 'available_months'];
        $expMap = fn($e) => [
            'id' => $e->id,
            'name' => $e->name,
            'type' => $e->type,
            'region' => $e->region->name ?? '',
            'region_id' => $e->region_id,
            'duration' => $e->duration_type === 'multi_day' ? ($e->duration_days ?? 1) . 'd' : '1d',
            'difficulty' => $e->difficulty_level,
            'price' => $e->price_from['amount'] ?? 0,
            'price_unit' => $e->price_from['unit'] ?? 'per person',
            'months' => $e->available_months,
        ];

        $activeRegionId = null;
        $namedRegion = null;
        $availableRegions = [];

        if (!empty($selectedExpIds)) {
            // (A) Send the selected experiences as-is.
            $experiencesJson = Experience::whereIn('id', $selectedExpIds)
                ->select($expCols)->withRoomRateFrom()
                ->with('region:id,name,continent,country')
                ->get()->map($expMap)->toJson();
            $activeRegionId = (int) Experience::whereIn('id', $selectedExpIds)->value('region_id') ?: null;
        } else {
            // Resolve an active region from (in priority order): the discover-tab
            // filter the user posted with this request, the trip's tripRegions
            // table, or the landing-preferences session bag.
            $currentFilters = $request->get('current_filters') ? json_decode($request->get('current_filters'), true) : [];
            // What they just typed beats the page filters, which may be left
            // over from earlier. What they typed before only fills in when
            // nothing else says where.
            if ($namedRegion = $this->regionNamedIn([$request->message])) {
                $activeRegionId = $namedRegion->id;
            } elseif (!empty($currentFilters['region_id'])) {
                $activeRegionId = (int) $currentFilters['region_id'];
            } elseif ($trip && $trip->tripRegions()->exists()) {
                $activeRegionId = (int) $trip->tripRegions()->value('region_id');
            } elseif (!empty(session('landing_preferences')['region_id'] ?? null)) {
                $activeRegionId = (int) session('landing_preferences')['region_id'];
            } else {
                $earlier = collect($history)->where('role', 'user')->pluck('content')->reverse()->all();
                $activeRegionId = $this->regionNamedIn($earlier)?->id;
            }

            if ($activeRegionId) {
                // (B) Region is in scope - send that region's LIVE experiences.
                //
                // `is_active` alone was letting an unapproved listing through,
                // and the assistant sold it: "Great Himalayan National Park,
                // moderate, 4 days, Rs 14,500 per person" for something nobody
                // at HECO had looked at yet. The Add-to-trip path validates
                // separately and refused the id, so a traveller could be told
                // about it, want it, and find it would not go in.
                //
                // live() is approved AND active, the same test the traveller
                // pages use. The rest of them were fixed in September; this one
                // was missed because the catalogue is built here rather than
                // through the usual query.
                $experiencesJson = Experience::live()
                    ->where('region_id', $activeRegionId)
                    ->select($expCols)->withRoomRateFrom()
                ->with('region:id,name,continent,country')
                    ->get()->map($expMap)->toJson();
            } else {
                // (C) No region in scope - empty experiences list, and a region list
                // so the AI can present options instead of inventing names.
                $experiencesJson = '[]';
                // Only the places that actually have something in them, and how
                // much. HECO has twenty active regions and live experiences in
                // four of them, so the assistant was offering Africa, Europe
                // and Oceania as choices with nothing behind any of them, and
                // sixteen regions a traveller could pick and find empty. The
                // count comes with each one so it can say what is there rather
                // than only where.
                $availableRegions = Region::where('is_active', true)
                    ->select('id', 'name', 'continent', 'country')
                    ->withCount(['experiences' => fn($q) => $q->live()])
                    ->orderBy('continent')->orderBy('country')->orderBy('name')
                    ->get()
                    ->filter(fn($r) => $r->experiences_count > 0)
                    ->map(fn($r) => [
                        'id' => $r->id, 'name' => $r->name,
                        'continent' => $r->continent, 'country' => $r->country,
                        'experiences' => $r->experiences_count,
                    ])->values()->toArray();
            }
        }

        // Inject active region + available regions into the existing trip_context
        // JSON (already passed to the prompt) so the AI sees the single source of
        // truth without needing a new prompt placeholder.
        $tripContextArr = json_decode($tripContext, true) ?: [];
        $tripContextArr['active_region_id'] = $activeRegionId;
        $tripContextArr['available_regions'] = $availableRegions;

        // Inject stay options grounded to real SP room inventory + bookings.
        // Resolve dates from (priority order):
        //   1. trip.start_date / end_date (already saved on the trip)
        //   2. dates the user just typed in this message (regex-extracted) -
        //      so first-turn "from 15-09 to 17-09" still gets real rooms.
        // If still no dates, leave stay_options empty and the prompt rule
        // will instruct the AI to ask for dates instead of inventing.
        $tripContextArr['stay_options_for_dates'] = [];
        $startDate = $tripContextArr['start_date'] ?? null;
        $endDate = $tripContextArr['end_date'] ?? $startDate;
        if (!$startDate) {
            [$startDate, $endDate] = $this->extractDatesFromMessage($request->message ?? '') + [null, null];
            if ($startDate) {
                $tripContextArr['inferred_start_date'] = $startDate;
                $tripContextArr['inferred_end_date'] = $endDate ?: $startDate;
            }
        }
        if ($activeRegionId && $startDate) {
            try {
                $stayOptions = app(\App\Services\RoomAvailabilityService::class)
                    ->stayOptionsForRegion($activeRegionId, $startDate, $endDate ?: $startDate)
                    ->take(20) // keep the list bounded - AI doesn't need 100 rooms
                    ->values()
                    ->toArray();
                $tripContextArr['stay_options_for_dates'] = $stayOptions;
            } catch (\Throwable $e) {
                \Log::warning('chatWithAi: stay_options query failed: ' . $e->getMessage());
            }
        }

        $tripContext = json_encode($tripContextArr);

        $promptBuilder = app(PromptBuilderService::class);
        $promptData = $promptBuilder->build("traveller_chat", [
            "user_name" => $userName,
            "experiences_json" => $experiencesJson,
            "trip_context" => $tripContext,
        ]);

        $currentDateInstruction = "\n\nTODAY: " . now()->format('jS F Y') . ". Dates without a year = nearest future occurrence.";

        $formattingInstruction = "\n\nFORMATTING: Bold (**text**) all continent/country/region/experience names, dates, prices, durations. Every option in a list MUST be bolded.";

        $recommendIdInstruction = "\n\nRECOMMEND: When recommending experiences, append [RECOMMEND_IDS:1,5,12] at end (hidden from user).";

        $tripDetailsInstruction = "

TRIP DETAILS: When traveller provides details, summarize & confirm first. After confirmation, append [TRIP_DETAILS:{\"key\":\"value\"}] (hidden). Keys: traveller_name, start_location, end_location, start_date (YYYY-MM-DD), end_date, budget_notes, anchor_point, pickup_preference (private_taxi/local_transport), adults, children, infants (integers), accommodation_comfort (Cat A/B/C/D/E), vehicle_comfort (Local Transport / SUV (Bolero/Scorpio) / SUV (Innova/Crysta) / Premium (Fortuner/Similar) / Tempo Traveller), guide_preference (No Guide / Local Guide / English-speaking / Certified/Expert), travel_pace (Relaxed / Moderate / Active / Intensive), budget_sensitivity (Budget-friendly / Mid-range / Premium / No Limit).";

        $addToTripInstruction = "\n\nADD/REMOVE: Confirm before adding/removing. After confirmation: [ADD_TO_TRIP:1,5] or [REMOVE_FROM_TRIP:5] (hidden). If traveller confirms details + experiences together, include BOTH [TRIP_DETAILS] and [ADD_TO_TRIP] in same response.";

        $confirmationRule = "\n\nCONFIRMATION: Only confirm when CHANGING something (add/remove/update). Normal chat = respond naturally, no confirmation needed. Never use action tags without confirmation.";

        // Build current filter context from request
        $currentFilters = $request->get('current_filters') ? json_decode($request->get('current_filters'), true) : [];
        $filterContext = "";
        if (!empty($currentFilters)) {
            $filterParts = [];
            if (!empty($currentFilters['continent'])) $filterParts[] = "Continent: " . $currentFilters['continent'];
            if (!empty($currentFilters['country'])) $filterParts[] = "Country: " . $currentFilters['country'];
            if (!empty($currentFilters['region_name'])) $filterParts[] = "Region: " . $currentFilters['region_name'];
            if (!empty($currentFilters['experience_type'])) $filterParts[] = "Experience Type: " . $currentFilters['experience_type'];
            if (!empty($currentFilters['difficulty'])) $filterParts[] = "Difficulty: " . $currentFilters['difficulty'];
            if (!empty($currentFilters['month'])) $filterParts[] = "Month: " . $currentFilters['month'];
            if (!empty($filterParts)) {
                $filterContext = "\n\nCURRENT FILTER SELECTIONS (set by the traveller on the page):\n" . implode("\n", $filterParts) . "\nThe traveller has already selected these filters manually. Acknowledge what they've chosen and do NOT re-ask about details that are already selected. Only ask about MISSING information.";
            }
        }

        $conversationFlowInstruction = "\n\nCONVERSATION FLOW (ask step by step, show options as bold lists):\n1. Name (guests only).\n2. Destination: ask Continent then Country then Region step by step. The ONLY valid regions are in CURRENT_TRIP_CONTEXT.available_regions (when that field is present). Each one carries an `experiences` count, and a traveller cannot choose what they cannot see, so SAY THE COUNT every time you offer a place: \"**Asia** (4 experiences)\", \"**Tirthan Valley**, India - 2 experiences\". For a continent or a country, add up the regions inside it. Only places with something in them are in that list at all, so if it is empty there is nothing on offer anywhere yet and you say so plainly rather than inventing somewhere. NEVER name a region or country not in that list. NEVER mention Nepal, Tibet, Bhutan, Pakistan, or any country that's not represented in available_regions.\n3. Experience type & difficulty preference.\n4. Travel date, then group size, then starting city. ONE QUESTION PER REPLY, always. Never two in a breath, never a list of things to fill in. Ask, wait for the answer, write it down, ask the next.\n5. ABSOLUTE RULE on experience names + IDs:\n   • You may ONLY name an experience that appears (by exact name) in AVAILABLE EXPERIENCES. That governs what you SAY, not what you UNDERSTAND. A traveller will refer to one loosely, and should be understood: \"the village walk\" and \"that morning one\" both mean \"Morning Walk Through the Village\", and \"the half day trek\" means \"Probe · half a day in India\". Match what they said to the catalogue, then use the exact name back. Only where nothing in the list plausibly fits do you say you cannot find it, and then you name what there IS rather than leaving them guessing.\n   • You may ONLY put an id in RECOMMEND_IDS or ADD_TO_TRIP that appears (by exact id) in AVAILABLE EXPERIENCES.\n   • If AVAILABLE EXPERIENCES is `[]` (empty), you have NO catalog yet. In that case your response must NOT contain ANY of: trek names, peak names, route names, sample itineraries, mountain names, fictional experience names, or RECOMMEND_IDS. Even if the traveller asks for specific trek suggestions, you must respond with: 'I'd love to suggest specific treks - first, let's pick a region so I show you only experiences we actually run.' Then present 3-5 region NAMES from CURRENT_TRIP_CONTEXT.available_regions (group by continent if helpful), ask the traveller to pick one, and emit [SET_FILTERS:{\"region_id\":N}] with the chosen region's id. Do NOT proceed to recommend treks/experiences until the next turn (when AVAILABLE EXPERIENCES will be populated).\n   • Famous Himalayan names you must NEVER mention unless they're literally in AVAILABLE EXPERIENCES by exact name: Annapurna, Everest, Manaslu, Markha, Pin Parvati, Hampta Pass, Roopkund, Kuari Pass, Kilimanjaro, Poon Hill, Tilicho.\n6. ABSOLUTE RULE on accommodation / stay suggestions:\n   • Recommend stays/rooms ONLY from CURRENT_TRIP_CONTEXT.stay_options_for_dates (this is the live inventory for the active region + trip dates).\n   • Never invent hotel names, room types, or per-night rates. Never say 'we have a charming guesthouse' unless it appears by exact name in stay_options_for_dates.\n   • If stay_options_for_dates is empty: either dates aren't set yet (ask the traveller for start/end date) OR the active region has no rooms available for those dates (say so and offer alternatives from available_regions). Never fabricate stays.\n   • When stay_options_for_dates has entries, list rooms as: '**[sp_name]** - [room_category] (₹[rate_per_night]/night [meal_plan]) · [rooms_available] left'.\n\nIf filters already selected (see CURRENT FILTERS), skip the region question. Only ask MISSING details. Single region per trip - all selections must come from the same region (active_region_id).\n\nSET_FILTERS: When traveller picks continent/country/region, append: [SET_FILTERS:{\"continent\":\"X\",\"country\":\"Y\",\"region_id\":N}] - include only chosen keys. Hidden from user." . $filterContext;

        // Last of all, and that is the whole point. Set in the middle of the stack
        // this was buried: the conversation flow that follows opens "1. Name
        // (guests only)", and the model went back to asking rather than writing
        // the name down. So a traveller who introduced themselves at the start
        // was a stranger again by the tenth message, when the eight-message
        // history it had been reading the name off ran out. Sent last it works.
        $nameInstruction = "

THE NAME GOES DOWN THE MOMENT YOU HEAR IT. When the traveller gives their name, end that same reply with [TRIP_DETAILS:{\"traveller_name\":\"<name>\"}]. Not next turn, not after confirming it, not once they have told you something else as well. That tag is the only place the name is kept: without it you are reading it off the last few messages, and those run out.";

        // What the itinerary cannot be built without. The traveller is not
        // shown a reason when it is missing, only "Please set start date and
        // group size", so an assistant that adds an experience before asking
        // hands them a bare instruction instead of a plan.
        $requiredInstruction = "

BEFORE A TRIP CAN BE PLANNED AT ALL, three things must be in place: at least one experience chosen, a START DATE, and the number of ADULTS. Without all three there is no itinerary to build. So take them in the conversation, in your own time and without interrogating them, and write each down the moment it is given: [TRIP_DETAILS:{\"start_date\":\"YYYY-MM-DD\",\"adults\":2,\"children\":0}]. Have the date and the group size BEFORE you put an experience into the trip, because the plan is built the instant it goes in and a plan cannot be built without them. If the traveller wants to add something before you have them, take it, then ask for the date. The group size comes after they answer, not alongside it.";

        // After everything above, for the reason given at the name: both the
        // stored prompt and the flow open with "ask their name", so a traveller
        // who arrived with a whole trip in one sentence was asked who they were
        // and then which continent.
        $alreadyToldInstruction = "

THE TRAVELLER'S OWN WORDS COME FIRST. This overrides every asking order above. Before you ask anything, read all of their messages: a place, a number of days, an activity, a difficulty, a kind of stay, dates, a group size, a starting city - whatever they have said is ANSWERED and is never asked again. Naming a region also answers its country and continent. When a message says what trip they want, reply to that: acknowledge it in their terms, offer what fits from AVAILABLE EXPERIENCES, say honestly if nothing matches exactly, then ask ONE question about a trip detail still missing. Do not open by asking their name in that case; ask it in a later reply. Only a message that says nothing about a trip, such as a greeting, is answered by asking their name.";
        $settledRegion = $activeRegionId ? Region::find($activeRegionId) : null;
        if ($settledRegion) {
            $alreadyToldInstruction .= " The destination is settled: {$settledRegion->name}, {$settledRegion->country}, {$settledRegion->continent}. Do not ask for a continent, country or region.";
        }

        $allInstructions = $currentDateInstruction . $formattingInstruction . $recommendIdInstruction . $tripDetailsInstruction . $addToTripInstruction . $confirmationRule . $conversationFlowInstruction . $nameInstruction . $requiredInstruction . $alreadyToldInstruction;

        $messages = [];
        if ($promptData) {
            $messages[] = ["role" => "system", "content" => $promptData["system_prompt"] . $allInstructions];
        } else {
            $messages[] = ["role" => "system", "content" => "You are a helpful travel assistant for HECO (Himalayan Ecotourism Collective). Help travellers plan regenerative trips. Suggest experiences, help with itinerary planning, and answer questions about destinations. Be warm, knowledgeable, and encourage sustainable travel.\n\nThe traveller's currently selected experiences:\n" . $experiencesJson . $allInstructions];
        }

        $messages = array_merge($messages, $history);

        $aiResponse = $this->callAi($messages, [
            "temperature" => $promptData["temperature"] ?? 0.7,
            "max_tokens" => $promptData["max_tokens"] ?? 1500,
        ]);

        if (!$aiResponse || empty($aiResponse["content"])) {
            \Log::warning('AI chat: all providers failed', ['is_guest' => $isGuest, 'trip_id' => $trip?->id]);
        }

        $responseText = $aiResponse["content"] ?? "Our AI assistant is busy right now (rate limit). Please wait about a minute and try again - or use the controls on the right to update your trip directly.";

        // Parse SET_FILTERS tag.
        //
        // Read only when the JSON is sound, but TAKEN OUT either way. Both used
        // to hang off the same well-formed pattern, so a model that dropped a
        // closing brace left the whole tag standing in what the traveller read:
        // "[SET_FILTERS:{"continent":"South America","country":"Peru","region_id":16]".
        // The filters not moving is a small loss; the raw tag on screen is not.
        $setFilters = null;
        if (preg_match('/\[SET_FILTERS:(\{.*?\})\]/s', $responseText, $filterMatch)) {
            $setFilters = json_decode($filterMatch[1], true) ?: null;
        }
        if (str_contains($responseText, '[SET_FILTERS:')) {
            $responseText = trim(preg_replace('/\s*\[SET_FILTERS:.*?\](?=\s|$)|\s*\[SET_FILTERS:[^\]]*\]?\s*$/s', '', $responseText));
        }
        // A region they named moves the page's filters to it, whether or not
        // the model remembered the tag, so the cards match the conversation.
        if ($namedRegion) {
            $setFilters = [
                'continent' => $namedRegion->continent,
                'country'   => $namedRegion->country,
                'region_id' => $namedRegion->id,
            ];
        }

        // Parse recommended experience IDs. Validate against real catalog so
        // fabricated IDs (which Gemini/Groq sometimes invent in discovery mode)
        // never reach the UI. Scope to the active region when one is set.
        $recommendedIds = [];
        if (preg_match('/\[RECOMMEND_IDS:([\d,]+)\]/', $responseText, $matches)) {
            $rawIds = array_map("intval", explode(",", $matches[1]));
            $responseText = trim(preg_replace('/\s*\[RECOMMEND_IDS:[\d,]+\]/', '', $responseText));
            if (!empty($rawIds)) {
                $q = Experience::live()->whereIn('id', $rawIds);
                if ($activeRegionId) {
                    $q->where('region_id', $activeRegionId);
                }
                $recommendedIds = $q->pluck('id')->all();
                if (count($recommendedIds) !== count($rawIds)) {
                    \Log::info('chatWithAi: dropped fabricated RECOMMEND_IDS', [
                        'raw' => $rawIds,
                        'kept' => $recommendedIds,
                        'active_region_id' => $activeRegionId,
                    ]);
                }
            }
        }

        // Parse trip details from AI response
        if (preg_match('/\[TRIP_DETAILS:(\{.+?\})\]/s', $responseText, $tdMatch)) {
            $extractedDetails = json_decode($tdMatch[1], true) ?: [];
            $responseText = trim(preg_replace('/\s*\[TRIP_DETAILS:\{.+?\}\]/s', '', $responseText));

            // Handle traveller name separately
            $travellerName = $extractedDetails['traveller_name'] ?? null;
            unset($extractedDetails['traveller_name']);

            $allowedKeys = ['start_location', 'end_location', 'start_date', 'end_date', 'budget_notes', 'anchor_point', 'pickup_preference', 'adults', 'children', 'infants', 'accommodation_comfort', 'vehicle_comfort', 'guide_preference', 'travel_pace', 'budget_sensitivity'];
            $extractedDetails = array_intersect_key($extractedDetails, array_flip($allowedKeys));

            // Convert empty date strings to null to avoid MySQL date format errors
            foreach (['start_date', 'end_date'] as $dateKey) {
                if (isset($extractedDetails[$dateKey]) && $extractedDetails[$dateKey] === '') {
                    $extractedDetails[$dateKey] = null;
                }
            }

            if ($isGuest) {
                $guestData = $this->guestTrip();
                foreach ($extractedDetails as $k => $v) {
                    $guestData[$k] = $v;
                }
                if ($travellerName) {
                    $guestData['traveller_name'] = $travellerName;
                }
                $this->saveGuestTrip($guestData);
            } elseif ($trip) {
                if (!empty($extractedDetails)) {
                    $trip->update($extractedDetails);
                }
            }
            $detailsUpdated = true;
        } else {
            $detailsUpdated = false;
        }

        // Fallback: parse group size directly from user message if AI didn't extract it
        $userMsg = $request->message ?? '';
        if (preg_match('/(\d+)\s*adults?/i', $userMsg, $adultMatch)) {
            $parsedAdults = (int) $adultMatch[1];
            if ($parsedAdults > 0 && $parsedAdults <= 50) {
                $fallbackDetails = ['adults' => $parsedAdults];
                if (preg_match('/(\d+)\s*child(?:ren)?/i', $userMsg, $childMatch)) {
                    $fallbackDetails['children'] = (int) $childMatch[1];
                }
                if (preg_match('/(\d+)\s*infants?/i', $userMsg, $infantMatch)) {
                    $fallbackDetails['infants'] = (int) $infantMatch[1];
                }
                if ($isGuest) {
                    $guestData = $this->guestTrip();
                    foreach ($fallbackDetails as $k => $v) {
                        $guestData[$k] = $v;
                    }
                    $this->saveGuestTrip($guestData);
                } elseif ($trip) {
                    $trip->update($fallbackDetails);
                }
                // Merge into extractedDetails so frontend gets updated values
                if (!isset($extractedDetails)) $extractedDetails = [];
                $extractedDetails = array_merge($extractedDetails, $fallbackDetails);
                $detailsUpdated = true;
            }
        }

        // Determine the current trip region (single-region constraint)
        $currentTripRegionId = null;
        if ($isGuest) {
            $guestData = $this->guestTrip();
            $guestIds = $guestData['experience_ids'] ?? [];
            if (!empty($guestIds)) {
                $currentTripRegionId = Experience::whereIn('id', $guestIds)->whereNotNull('region_id')->value('region_id');
            }
        } elseif ($trip) {
            $currentTripRegionId = TripSelectedExperience::where('trip_id', $trip->id)
                ->join('experiences', 'experiences.id', '=', 'trip_selected_experiences.experience_id')
                ->whereNotNull('experiences.region_id')
                ->value('experiences.region_id');
        }

        // Parse ADD_TO_TRIP tag (flexible regex: handles spaces, trailing commas)
        $addedExperienceIds = [];
        if (preg_match('/\[ADD_TO_TRIP:\s*([\d,\s]+?)\s*\]/', $responseText, $addMatch)) {
            $requestedIds = array_map('intval', array_filter(preg_split('/[\s,]+/', $addMatch[1]), fn($v) => $v !== ''));
            $responseText = trim(preg_replace('/\s*\[ADD_TO_TRIP:\s*[\d,\s]+?\s*\]/', '', $responseText));

            // Validate experience IDs exist
            $validIds = Experience::live()->whereIn('id', $requestedIds)->pluck('id')->toArray();

            // Filter by single-region constraint
            $validIds = array_filter($validIds, function ($id) use (&$currentTripRegionId) {
                $exp = Experience::find($id);
                if (!$exp || !$exp->region_id) return true;
                if (!$currentTripRegionId) { $currentTripRegionId = $exp->region_id; return true; }
                return $exp->region_id == $currentTripRegionId;
            });

            if ($isGuest) {
                $guestData = $this->guestTrip();
                $existing = $guestData['experience_ids'] ?? [];
                foreach ($validIds as $expId) {
                    if (!in_array($expId, $existing)) {
                        $existing[] = $expId;
                        $addedExperienceIds[] = $expId;
                    }
                }
                $guestData['experience_ids'] = $existing;
                $this->saveGuestTrip($guestData);
            } elseif ($trip) {
                foreach ($validIds as $expId) {
                    $alreadyAdded = TripSelectedExperience::where('trip_id', $trip->id)
                        ->where('experience_id', $expId)->exists();
                    if (!$alreadyAdded) {
                        $maxSort = TripSelectedExperience::where('trip_id', $trip->id)->max('sort_order') ?? 0;
                        TripSelectedExperience::create([
                            'trip_id' => $trip->id,
                            'experience_id' => $expId,
                            'sort_order' => $maxSort + 1,
                        ]);
                        $addedExperienceIds[] = $expId;
                    }
                }
            }
        }

        // Fallback: if AI text says it added/adding an experience but no [ADD_TO_TRIP] tag was found,
        // try to match experience names from the catalog and add them automatically
        if (empty($addedExperienceIds) && preg_match('/(?:added|adding|I\'ve added|I have added|added .* to your trip|adding .* to your)/i', $responseText)) {
            $fallbackIds = [];
            // Candidate catalogue to name-match against - active experiences, scoped
            // to the trip's region when known (mirrors the single-region constraint).
            // Previously this loop referenced an undefined $experiences, throwing a
            // 500 whenever the AI said "added" without an [ADD_TO_TRIP] tag (#23).
            $candidateExperiences = Experience::live()
                ->when($currentTripRegionId, fn($q) => $q->where('region_id', $currentTripRegionId))
                ->get(['id', 'name', 'region_id']);
            foreach ($candidateExperiences as $exp) {
                // Check if the experience name appears in the AI response
                if (stripos($responseText, $exp->name) !== false) {
                    // Single-region constraint
                    if ($exp->region_id && $currentTripRegionId && $exp->region_id != $currentTripRegionId) continue;
                    $fallbackIds[] = $exp->id;
                }
            }
            if (!empty($fallbackIds)) {
                \Log::info('AI ADD_TO_TRIP fallback triggered', ['experience_ids' => $fallbackIds, 'trip_id' => $trip?->id]);
                if ($isGuest) {
                    $guestData = $this->guestTrip();
                    $existing = $guestData['experience_ids'] ?? [];
                    foreach ($fallbackIds as $expId) {
                        if (!in_array($expId, $existing)) {
                            $existing[] = $expId;
                            $addedExperienceIds[] = $expId;
                            if (!$currentTripRegionId) {
                                $currentTripRegionId = Experience::find($expId)?->region_id;
                            }
                        }
                    }
                    $guestData['experience_ids'] = $existing;
                    $this->saveGuestTrip($guestData);
                } elseif ($trip) {
                    foreach ($fallbackIds as $expId) {
                        $alreadyAdded = TripSelectedExperience::where('trip_id', $trip->id)
                            ->where('experience_id', $expId)->exists();
                        if (!$alreadyAdded) {
                            $maxSort = TripSelectedExperience::where('trip_id', $trip->id)->max('sort_order') ?? 0;
                            TripSelectedExperience::create([
                                'trip_id' => $trip->id,
                                'experience_id' => $expId,
                                'sort_order' => $maxSort + 1,
                            ]);
                            $addedExperienceIds[] = $expId;
                            if (!$currentTripRegionId) {
                                $currentTripRegionId = Experience::find($expId)?->region_id;
                            }
                        }
                    }
                }
            }
        }

        // Parse REMOVE_FROM_TRIP tag
        $removedExperienceIds = [];
        if (preg_match('/\[REMOVE_FROM_TRIP:\s*([\d,\s]+?)\s*\]/', $responseText, $removeMatch)) {
            $removeIds = array_map('intval', array_filter(preg_split('/[\s,]+/', $removeMatch[1]), fn($v) => $v !== ''));
            $responseText = trim(preg_replace('/\s*\[REMOVE_FROM_TRIP:\s*[\d,\s]+?\s*\]/', '', $responseText));

            if ($isGuest) {
                $guestData = $this->guestTrip();
                $existing = $guestData['experience_ids'] ?? [];
                $guestData['experience_ids'] = array_values(array_filter($existing, function ($id) use ($removeIds) {
                    return !in_array($id, $removeIds);
                }));
                $guestData['ai_itinerary'] = null;
                $guestData['ai_raw_response'] = null;
                $this->saveGuestTrip($guestData);
                $removedExperienceIds = $removeIds;
            } elseif ($trip) {
                foreach ($removeIds as $expId) {
                    TripSelectedExperience::where('trip_id', $trip->id)
                        ->where('experience_id', $expId)
                        ->delete();

                    TripDayExperience::where('experience_id', $expId)
                        ->whereHas('tripDay', function ($q) use ($trip) {
                            $q->where('trip_id', $trip->id);
                        })
                        ->delete();

                    $removedExperienceIds[] = $expId;
                }
                // Remove empty days (no experiences left)
                $trip->tripDays()->whereDoesntHave('experiences')->delete();
            }
        }

        // The assistant just changed the journey, so everything that follows
        // from the journey has to change with it. Adding or removing on the site
        // rebuilds the timeline, re-derives the regions and re-prices the trip;
        // through the chat none of the three happened. A trip could come out of
        // a conversation with an experience on it, no region against it (so no
        // regional partner invoiced) and the price of the itinerary it used to
        // have. Same three steps, same order, one place.
        if ($trip && (! empty($addedExperienceIds) || ! empty($removedExperienceIds))) {
            app(ItineraryService::class)->rebuildFromExperiences($trip);
            $this->syncTripRegions($trip);
            $trip->refresh();
            // Guarded like every other caller: calculate() persists, so on a trip
            // with nothing left on it it would write the cost columns to zero.
            if ($trip->tripDays()->exists() || $trip->selectedExperiences()->exists()) {
                app(CostCalculatorService::class)->calculate($trip);
            }
        }

        $tripUpdated = !empty($addedExperienceIds) || !empty($removedExperienceIds) || $detailsUpdated;
        $updatedDetails = $detailsUpdated ? ($extractedDetails ?? []) : [];

        // Final safety net: strip any leftover control markers that slipped past
        // primary parsing (e.g. malformed JSON inside [TRIP_DETAILS:] would
        // otherwise leak the raw tag to the user).
        $responseText = preg_replace('/\[(?:TRIP_DETAILS|SET_FILTERS):\{.+?\}\]/s', '', $responseText);
        $responseText = preg_replace('/\[(?:RECOMMEND_IDS|ADD_TO_TRIP|REMOVE_FROM_TRIP):[\d,\s]*\]/', '', $responseText);
        $responseText = trim($responseText);

        // Save assistant response
        if ($isGuest) {
            $guestChat[] = ["role" => "assistant", "content" => $responseText];
            if (count($guestChat) > 20) {
                $guestChat = array_slice($guestChat, -20);
            }
            session(["guest_chat" => $guestChat]);

            return response()->json([
                "success" => true,
                "response" => $responseText,
                "trip_id" => "guest",
                "recommended_experience_ids" => $recommendedIds,
                "added_experience_ids" => $addedExperienceIds,
                "removed_experience_ids" => $removedExperienceIds,
                "trip_updated" => $tripUpdated,
                "updated_details" => $updatedDetails,
                "set_filters" => $setFilters,
            ]);
        }

        AiConversation::create([
            "trip_id" => $trip->id,
            "user_id" => $user->id,
            "role" => "assistant",
            "content" => $responseText,
            "context_type" => "traveller_chat",
        ]);

        return response()->json([
            "success" => true,
            "response" => $responseText,
            "trip_id" => $trip->id,
            "recommended_experience_ids" => $recommendedIds,
            "added_experience_ids" => $addedExperienceIds,
            "removed_experience_ids" => $removedExperienceIds,
            "trip_updated" => $tripUpdated,
            "updated_details" => $updatedDetails,
            "set_filters" => $setFilters,
        ]);
    }

    protected function createTrip(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            $this->saveGuestTrip($this->guestTrip());
            return response()->json(["success" => true, "trip_id" => "guest"]);
        }
        $trip = $this->ensureAuthTrip($request);
        return response()->json(["success" => true, "trip_id" => $trip->id]);
    }

    protected function getTripSelectedExperiences(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $ids = $gt['experience_ids'] ?? [];
            if (empty($ids)) return response()->json(["experiences" => []]);

            $groupSize = $this->billedGroupSize($gt);
            $exps = Experience::whereIn('id', $ids)->with(['region', 'priceSlabs'])->get()
                ->sortBy(function ($exp) use ($ids) {
                    return array_search($exp->id, $ids);
                })->values();
            $items = $exps->map(function ($exp) use ($groupSize) {
                return [
                    'experience_id' => $exp->id,
                    'experience' => $exp,
                    'trip_price' => $exp->priceForGroup($groupSize),
                ];
            })->values();
            return response()->json(["experiences" => $items]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["experiences" => []]);
        if ($trip->hiddenFrom(Auth::user())) {
            return response()->json(["experiences" => [], "hidden" => true]);
        }

        $experiences = TripSelectedExperience::where("trip_id", $trip->id)
            ->with(["experience.region", "experience.priceSlabs"])
            ->orderBy("sort_order")
            ->get();

        $groupSize = $this->billedGroupSize($trip);
        $experiences->each(fn ($row) => $row->setAttribute('trip_price', $row->experience?->priceForGroup($groupSize)));

        return response()->json(["experiences" => $experiences]);
    }

    protected function getTripTimeline(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $days = $this->buildGuestTimeline($gt);
            $startDate = $gt['start_date'] ?? null;
            return response()->json(["days" => $days, "start_date" => $startDate]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["days" => []]);
        // Being built by HECO: nothing of it yet, and a plain flag so the page
        // says so rather than treating it as empty (an empty journey with
        // experiences on it asks the AI to write one).
        if ($trip->hiddenFrom(Auth::user())) {
            return response()->json(["days" => [], "hidden" => true, "trip_status" => $trip->status]);
        }

        // Only what the two timelines draw. The whole rows went out before, so
        // a traveller's browser held each service line's raw provider cost and
        // HCT's notes, and each experience's host price beside its markup.
        $groupSize = $this->billedGroupSize($trip);
        $days = $trip->tripDays()->with(["experiences.experience.days", "experiences.experience.priceSlabs", "services"])->get()
            ->map(fn (TripDay $day) => $day->only([
                    "id", "day_number", "date", "title", "description", "day_type", "is_locked",
                ]) + [
                    "experiences" => $day->experiences->map(fn ($de) => $de->only([
                        "id", "experience_id", "start_time", "end_time", "notes",
                    ]) + ["experience" => $this->travellerExperience($de->experience, $groupSize)])->values(),
                    "services" => $day->services->map->only([
                        "id", "service_type", "description", "from_location", "to_location",
                    ])->values(),
                ]);
        return response()->json([
            "days" => $days,
            "start_date" => $trip->start_date?->toDateString(),
            "trip_status" => $trip->status,
            "trip_stage" => $trip->stage,
        ]);
    }

    protected function getChatHistory(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(["messages" => session("guest_chat", [])]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["messages" => []]);

        $messages = $trip->aiConversations()
            ->where("context_type", "traveller_chat")
            ->orderBy("created_at")
            ->get()
            ->map(function ($msg) {
                return ["role" => $msg->role, "content" => $msg->content];
            });

        return response()->json(["messages" => $messages]);
    }

    protected function addExperienceToTrip(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['experience_id' => 'required|integer|exists:experiences,id']);
        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid experience.'], 422);
        }
        $experience = Experience::findOrFail($request->experience_id);

        // Only a listing HECO has approved and switched on may go into a trip.
        // The id arrives from the client, so it can be one the catalogue never
        // offered: a page left open since before a listing was taken down, a
        // stale bookmark, or anybody typing. Left unchecked, an unapproved
        // experience went into the trip, into the itinerary and into the price.
        if ($experience->approval_status !== 'approved' || ! $experience->is_active) {
            return response()->json([
                'error' => 'That experience is not available to book just now.',
            ], 422);
        }

        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $ids = $gt['experience_ids'] ?? [];

            // Single-region constraint for guests
            if (!empty($ids) && $experience->region_id) {
                $existingRegionId = Experience::whereIn('id', $ids)->whereNotNull('region_id')->value('region_id');
                if ($existingRegionId && $existingRegionId != $experience->region_id) {
                    return response()->json(["error" => "You can only add experiences from one region at a time."], 422);
                }
            }

            // The months rule applies here too. It was added to the signed-in
            // branch only, and this one returns before reaching it - so a guest
            // could put a summer walk on a December journey, and it was carried
            // into their account at sign-in without ever being looked at.
            $guestStart = ! empty($gt["start_date"]) ? \Carbon\Carbon::parse($gt["start_date"]) : null;
            $guestEnd = ! empty($gt["end_date"]) ? \Carbon\Carbon::parse($gt["end_date"]) : null;
            if ($clash = $experience->seasonClash($guestStart, $guestEnd)) {
                return response()->json(["error" => $clash . ' Try different dates.'], 422);
            }

            if (!in_array($experience->id, $ids)) {
                $ids[] = $experience->id;
            }
            $gt['experience_ids'] = $ids;
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true, "trip_id" => "guest", "message" => "Experience added to trip"]);
        }

        $trip = $this->ensureAuthTrip($request);

        // Single-region constraint: only allow experiences from one region per trip
        if ($experience->region_id) {
            $existingRegionId = TripSelectedExperience::where('trip_id', $trip->id)
                ->join('experiences', 'experiences.id', '=', 'trip_selected_experiences.experience_id')
                ->whereNotNull('experiences.region_id')
                ->value('experiences.region_id');
            if ($existingRegionId && $existingRegionId != $experience->region_id) {
                return response()->json(["error" => "You can only add experiences from one region at a time."], 422);
            }
        }

        // The months a listing runs are on it and nothing read them, so a walk
        // that runs in summer could be put on a trip travelling in December.
        if ($clash = $experience->seasonClash($trip->start_date, $trip->end_date)) {
            return response()->json(["error" => $clash . ' Try different dates.'], 422);
        }

        // The same limit read the other way round: a party already set on the
        // trip must fit the experience being added.
        $party = (int) $trip->adults + (int) $trip->children + (int) $trip->infants;
        if ($party > 0) {
            if ($experience->group_size_min && $party < $experience->group_size_min) {
                return response()->json(["error" => "{$experience->name} needs at least {$experience->group_size_min} travellers, and this trip has {$party}."], 422);
            }
            if ($experience->group_size_max && $party > $experience->group_size_max) {
                return response()->json(["error" => "{$experience->name} takes at most {$experience->group_size_max} travellers, and this trip has {$party}."], 422);
            }
        }

        $maxSort = TripSelectedExperience::where('trip_id', $trip->id)->max('sort_order') ?? 0;
        TripSelectedExperience::firstOrCreate([
            "trip_id" => $trip->id,
            "experience_id" => $experience->id,
        ], [
            "sort_order" => $maxSort + 1,
        ]);

        if ($experience->region_id) {
            TripRegion::firstOrCreate([
                "trip_id" => $trip->id,
                "region_id" => $experience->region_id,
            ]);
        }

        // Keep the timeline in sync with the selected experiences so a 5-day
        // selection always renders 5 days (no stale state from a prior generate).
        app(ItineraryService::class)->rebuildFromExperiences($trip);

        return response()->json(["success" => true, "trip_id" => $trip->id, "message" => "Experience added to trip"]);
    }

    protected function removeExperienceFromTrip(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $gt['experience_ids'] = array_values(array_filter($gt['experience_ids'] ?? [], function ($id) use ($request) {
                return $id != $request->experience_id;
            }));
            // Clear itinerary since experiences changed
            $gt['ai_itinerary'] = null;
            $gt['ai_raw_response'] = null;
            // Reset group size if no experiences left
            if (empty($gt['experience_ids'])) {
                $gt['adults'] = 0;
                $gt['children'] = 0;
                $gt['infants'] = 0;
            }
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true, "trip_id" => "guest"]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        TripSelectedExperience::where("trip_id", $trip->id)
            ->where("experience_id", $request->experience_id)
            ->delete();

        // Reset group size if no experiences left
        if ($trip->selectedExperiences()->count() === 0) {
            $trip->update(['adults' => 0, 'children' => 0, 'infants' => 0]);
        }

        // Rebuild the timeline so day count tracks the remaining experiences.
        app(ItineraryService::class)->rebuildFromExperiences($trip);
        $this->syncTripRegions($trip);

        // The days changed, so the total did too. Without this the trip keeps
        // quoting the price of an itinerary it no longer has.
        app(CostCalculatorService::class)->calculate($trip->refresh());

        return response()->json(["success" => true, "trip_id" => $trip->id]);
    }

    /**
     * Keep trip_regions equal to the regions the trip's chosen experiences sit
     * in. Every writer of that table derives it from exactly that, so a removal
     * has to prune it too - an HRP is shown the trips touching their region, and
     * a row left behind hands them one that no longer goes anywhere near them.
     */
    protected function syncTripRegions(Trip $trip): void
    {
        $trip->syncRegions();
    }

    /**
     * HCT puts a region on a trip by hand, for a trip built from custom days
     * that has no experience to take one from.
     */
    protected function addTripRegion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'trip_id' => 'required|exists:trips,id',
            'region_id' => 'required|exists:regions,id',
        ]);

        // Already there because of an experience: HCT choosing it as well means
        // it should stay if that experience goes.
        TripRegion::updateOrCreate(
            ['trip_id' => $data['trip_id'], 'region_id' => $data['region_id']],
            ['added_by' => TripRegion::ADDED_BY_HCT],
        );

        return response()->json(['success' => true]);
    }

    /**
     * Takes off a region HCT chose. One an experience brought stays while the
     * experience does, so it is handed back to the sync rather than deleted.
     */
    protected function removeTripRegion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'trip_id' => 'required|exists:trips,id',
            'region_id' => 'required|exists:regions,id',
        ]);

        TripRegion::where('trip_id', $data['trip_id'])->where('region_id', $data['region_id'])
            ->update(['added_by' => TripRegion::ADDED_BY_SYSTEM]);
        $this->syncTripRegions(Trip::findOrFail($data['trip_id']));

        return response()->json(['success' => true]);
    }

    protected function preferExperience(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(["error" => "Login required"], 401);
        }

        // No trip_id is sent only from the wishlist page, where the heart button is
        // always a REMOVE on items the user has already hearted. If we find records,
        // unheart them; if we don't, treat it as a no-op rather than falling through
        // and silently attaching the experience to the user's first trip.
        if (!$request->filled('trip_id') || $request->trip_id === 'guest') {
            $userTripIds = Trip::where('user_id', Auth::id())->pluck('id');
            $records = TripSelectedExperience::whereIn('trip_id', $userTripIds)
                ->where('experience_id', $request->experience_id)
                ->where('is_preferred', true)
                ->get();

            if ($records->isNotEmpty()) {
                foreach ($records as $rec) {
                    $rec->update(['is_preferred' => false]);
                }
                return response()->json(["success" => true, "is_preferred" => false]);
            }
            return response()->json(["success" => true, "is_preferred" => false]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        $maxSort = TripSelectedExperience::where('trip_id', $trip->id)->max('sort_order') ?? 0;
        $sel = TripSelectedExperience::firstOrCreate([
            "trip_id" => $trip->id,
            "experience_id" => $request->experience_id,
        ], [
            "sort_order" => $maxSort + 1,
        ]);
        $sel->update(["is_preferred" => !$sel->is_preferred]);

        return response()->json(["success" => true, "is_preferred" => $sel->is_preferred]);
    }

    protected function getWishlist(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            return response()->json(["error" => "Login required"], 401);
        }

        $experienceIds = TripSelectedExperience::where('is_preferred', true)
            ->whereHas('trip', function ($q) {
                $q->where('user_id', Auth::id());
            })
            ->pluck('experience_id')
            ->unique()
            ->values();

        $experiences = Experience::whereIn('id', $experienceIds)
            ->with('region')
            ->withCount('reviews')
            ->withAvg('reviews', 'rating')
            ->get();

        return response()->json(["success" => true, "data" => $experiences]);
    }

    protected function reorderExperiences(Request $request): JsonResponse
    {
        $order = $request->order;
        if (!is_array($order) || empty($order)) {
            return response()->json(["error" => "No order provided"], 422);
        }

        $order = array_map('intval', $order);

        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $gt['experience_ids'] = $order;
            $gt['ai_itinerary'] = null;
            $gt['ai_raw_response'] = null;
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        foreach ($order as $index => $expId) {
            TripSelectedExperience::where('trip_id', $trip->id)
                ->where('experience_id', $expId)
                ->update(['sort_order' => $index]);
        }

        // Rebuild so the day order on the timeline matches the new experience order.
        app(ItineraryService::class)->rebuildFromExperiences($trip);

        return response()->json(["success" => true]);
    }

    protected function updateGroupDetails(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "adults" => "nullable|integer|min:1|max:50",
            "children" => "nullable|integer|min:0|max:50",
            "infants" => "nullable|integer|min:0|max:50",
            "traveller_origin" => "nullable|in:indian,foreigner",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $adults = max(1, (int) ($request->adults ?? 1));
        $children = max(0, (int) ($request->children ?? 0));
        $infants = max(0, (int) ($request->infants ?? 0));

        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $gt['adults'] = $adults;
            $gt['children'] = $children;
            $gt['infants'] = $infants;
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        if ($clash = $this->groupSizeClash($trip, $adults + $children + $infants)) {
            return response()->json(["error" => $clash], 422);
        }

        $data = ["adults" => $adults, "children" => $children, "infants" => $infants];
        if ($request->filled("traveller_origin")) {
            $data["traveller_origin"] = $request->traveller_origin;
        }
        $trip->update($data);
        return response()->json(["success" => true]);
    }

    /**
     * A host states the party size their experience can take. Nothing checked
     * it, so a trek written for 2–8 people could be booked for 30 and nobody
     * found out until the host was asked to run it.
     *
     * Returns the sentence to show, or null when the party fits everything on
     * the trip. Counts every head including infants - the limit is about how
     * many bodies a homestay or a vehicle holds, not about who pays.
     */
    protected function groupSizeClash(Trip $trip, int $party): ?string
    {
        $experiences = Experience::whereIn(
            'id',
            TripSelectedExperience::where('trip_id', $trip->id)->select('experience_id')
        )->get();

        foreach ($experiences as $exp) {
            if ($exp->group_size_min && $party < $exp->group_size_min) {
                return "{$exp->name} needs at least {$exp->group_size_min} travellers.";
            }
            if ($exp->group_size_max && $party > $exp->group_size_max) {
                return "{$exp->name} takes at most {$exp->group_size_max} travellers."
                    . " Remove it, or split the group across two trips.";
            }
        }

        return null;
    }

    protected function updateTripStartDate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "start_date" => "nullable|date|after_or_equal:today",
        ], [
            "start_date.date" => "Please pick a valid date.",
            "start_date.after_or_equal" => "Trip start date cannot be in the past.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $date = $request->start_date ?: null;

        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $gt['start_date'] = $date;
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true]);
        }

        $trip = $this->ensureAuthTrip($request);
        $couldNotHold = $this->moveTripToDate($trip, $date);
        $outOfSeason = $this->seasonClashesFor($trip);

        return response()->json(array_filter([
            "success" => true,
            // Said plainly rather than logged, because the traveller is billed
            // for these nights either way.
            "rooms_warning" => $couldNotHold
                ? 'Your dates moved, but ' . implode('; ', $couldNotHold)
                    . '. HECO will confirm those nights with the property.'
                : null,
            // Separate, because this is not about a room: it is about something
            // on the journey that does not run when the trip now travels.
            "season_warning" => $outOfSeason
                ? 'Your dates moved. ' . implode(' ', $outOfSeason)
                : null,
        ], fn ($v) => $v !== null));
    }

    /**
     * Put a trip on a new start date, and take its itinerary with it.
     *
     * A trip's date is not one field. Every day carries its own, the end date
     * is the start plus the itinerary's length, and the rooms are held against
     * particular nights. Writing only the trip's own start_date - which is all
     * the Trip Manager's date box used to do - left a trip that said November
     * while every one of its days still sat in July, and its rooms with them.
     *
     * Returns a sentence per night that could not be held on the new dates.
     */
    protected function moveTripToDate(Trip $trip, ?string $date): array
    {
        $trip->update(["start_date" => $date]);

        foreach ($trip->tripDays()->orderBy('day_number')->get() as $day) {
            $day->update([
                "date" => $date ? \Carbon\Carbon::parse($date)->addDays($day->day_number - 1) : null,
            ]);
        }

        // The end is the last day of the itinerary. With no days there is no
        // last day, so no end: a day-one end date read as a one-day trip that
        // nobody had planned (HECO, 2026-11-21).
        $maxDay = $trip->tripDays()->max('day_number');
        $trip->update(['end_date' => $date && $maxDay
            ? \Carbon\Carbon::parse($date)->addDays($maxDay - 1)
            : null]);

        // The days moved, so the rooms have to move with them. Nothing did this
        // before: a trip shifted from April to May still held its suite in
        // April - blocking the host on a night nobody was coming, and holding
        // nothing at all for the night they actually arrived.
        return $this->rebookRoomsForTrip($trip);
    }

    /**
     * What the experiences already on a trip say about the dates it now has.
     *
     * The months rule was asked on the way in - when an experience was added -
     * and never again. So a June trip carrying a listing that shuts for the
     * winter could be walked to December and say nothing. Nothing is refused
     * here: the dates are the traveller's to choose, and an itinerary is
     * rearranged afterwards. It is reported, which is what was missing.
     *
     * Returns one sentence per experience that does not run in the new window.
     */
    protected function seasonClashesFor(Trip $trip): array
    {
        $trip->refresh();
        $clashes = [];
        foreach (Experience::whereIn('id', $trip->experienceIds())->get() as $exp) {
            if ($clash = $exp->seasonClash($trip->start_date, $trip->end_date)) {
                $clashes[] = $clash;
            }
        }
        return $clashes;
    }

    /**
     * Move a trip's held rooms onto the days the itinerary now sits on.
     *
     * Returns a sentence per night that could not be held, so the caller can
     * say so instead of leaving it in a log nobody reads.
     */
    protected function rebookRoomsForTrip(Trip $trip): array
    {
        $svc = app(\App\Services\RoomAvailabilityService::class);
        $problems = [];

        $services = TripDayService::with('tripDay')
            ->whereIn('trip_day_id', $trip->tripDays()->select('id'))
            ->where('service_type', 'accommodation')
            ->whereNotNull('sp_pricing_id')
            ->get();

        foreach ($services as $service) {
            $svc->releaseForTripDayService($service->id);
        }

        foreach ($services as $service) {
            $date = $service->tripDay?->date;
            if (! $date) continue;

            $qty = (int) ($service->room_quantity ?: 1);
            $held = $svc->book(
                spPricingId: (int) $service->sp_pricing_id,
                tripId: $trip->id,
                tripDayServiceId: $service->id,
                date: $date,
                quantity: $qty,
                // A running trip is a confirmed one (HECO: "running should be understood as Confirmed").
                status: in_array($trip->status, ['confirmed', 'running'], true) ? 'confirmed' : 'held',
                source: 'trip_manager',
            );

            if (! $held) {
                $category = SpPricing::whereKey($service->sp_pricing_id)->value('room_category') ?: 'the room';
                $problems[] = "{$category} is no longer free on " . $date->format('j M Y');
            }
        }

        // The providers booked for a day follow it to its new date as well.
        return array_merge($problems, app(SpAvailabilityService::class)->moveForTrip($trip));
    }

    /**
     * Return the approved service providers that offer a given accommodation
     * category (comfort tier), each with their real sp_pricing rate. Powers the
     * traveller flow: pick a category → choose a provider → see its price.
     * One option per live pricing row (a provider may list several room types
     * within the same tier), keyed by the pricing row id.
     */
    protected function getCategoryProviders(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "service_type" => "required|string|in:accommodation,transport,guide,activity,other",
            "category"     => "required|string|max:100",
            "region_id"    => "nullable|integer",
            "trip_id"      => "nullable",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // Each service type categorises its pricing rows on a different column:
        // accommodation by comfort tier, transport by vehicle type, guide by category.
        $matchColumn = match ($request->service_type) {
            'accommodation' => 'comfort_tier',
            'transport'     => 'vehicle_type',
            default         => 'category', // guide / activity / other
        };

        // A trip is single-region, so only surface providers from the trip's
        // region. Without this, a Tirthan trip would also list Spiti/Ladakh
        // providers, which can never actually serve it.
        //
        // The region is resolved SERVER-SIDE from the trip's own experiences -
        // not the client-sent region_id - because the client value can go stale
        // (e.g. the traveller switches the trip to another region without the
        // provider cards reloading). The client region_id is only a fallback for
        // guest trips that have no DB row yet.
        //
        // Resolved once, and only when it is the caller's own. Somebody else's
        // trip id must not steer this list and must not be confirmed to exist
        // either: it falls through exactly as an id that does not exist would.
        $trip = null;
        if ($request->filled('trip_id') && $request->trip_id !== 'guest') {
            $trip = Trip::find($request->trip_id);
            if ($trip && ! $this->userOwnsTrip($trip)) {
                $trip = null;
            }
        }

        $regionId = $request->input('region_id');
        // Both doors, not just the traveller's. An itinerary HCT built in the
        // Trip Manager has its experiences on trip_day_experiences, so this read
        // nothing and fell back to whatever region the client sent.
        $expId = $trip?->experienceIds()->first();
        if ($expId) {
            $tripRegionId = Experience::whereKey($expId)->value('region_id');
            if ($tripRegionId) $regionId = $tripRegionId;
        }

        $rows = SpPricing::live()
            ->where('service_type', $request->service_type)
            ->where($matchColumn, $request->category)
            ->whereHas('serviceProvider', function ($q) use ($regionId) {
                $q->where('status', 'approved');
                if ($regionId) $q->where('region_id', $regionId);
            })
            ->with('serviceProvider:id,name,markup_percent')
            ->orderBy('price')
            ->get();

        // Never expose a provider's RAW price to the traveller (req 3.3): every price
        // shown is the admin-marked-up selling price. The markup is the platform's
        // hidden margin. For per-km transport the displayed figure is the marked-up
        // per-km rate; the actual line cost (distance × rate) is computed server-side.
        $providers = $rows->map(function ($r) {
            $pct = $r->serviceProvider ? $r->serviceProvider->effectiveMarkupPercent() : 0;
            return [
                'pricing_id'    => $r->id,
                'provider_id'   => $r->service_provider_id,
                'provider_name' => $r->serviceProvider?->name ?? 'Provider',
                'room_category' => $r->room_category,
                'price'         => round((float) $r->price * (1 + $pct / 100), 2),
                'unit'          => $r->unit ?: 'night',
            ];
        })->values();

        // Guide is exclusive - tell the UI to show a notice and hide the guide
        // provider list when the trip's experience already provides a guide.
        // Works for both a saved trip and a guest's session experiences.
        //
        // Asked of $trip, which is null unless it is the caller's own. This used
        // to look the id up again with no such check, so the answer changed
        // depending on what was on somebody else's journey - which told a
        // stranger both that it exists and one fact about it.
        $guideIncluded = false;
        if ($request->service_type === 'guide') {
            if ($request->filled('trip_id') && $request->trip_id !== 'guest') {
                $guideIncluded = $trip ? $this->tripHasIncludedGuide($trip) : false;
            } else {
                $gExpIds = $this->guestTrip()['experience_ids'] ?? [];
                $guideIncluded = !empty($gExpIds)
                    && Experience::whereIn('id', $gExpIds)->where('cost_guide', '>', 0)->exists();
            }
        }

        return response()->json([
            "success" => true,
            "providers" => $providers,
            "guide_included" => $guideIncluded,
        ]);
    }

    protected function updateTravelPreferences(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "accommodation_comfort"     => "nullable|string|max:100",
            "accommodation_provider_id" => "nullable|integer",
            "accommodation_pricing_id"  => "nullable|integer",
            "vehicle_comfort"           => "nullable|string|max:100",
            "vehicle_provider_id"       => "nullable|integer",
            "vehicle_pricing_id"        => "nullable|integer",
            "guide_preference"          => "nullable|string|max:100",
            "guide_provider_id"         => "nullable|integer",
            "guide_pricing_id"          => "nullable|integer",
            "travel_pace"               => "nullable|string|max:100",
            "budget_sensitivity"        => "nullable|string|max:100",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }
        if (!Auth::check()) {
            $gt = $this->guestTrip();
            // Guide is exclusive - block pinning a guide when the guest's experience
            // already provides one (the UI shows a notice; this is the safety net).
            if ($request->filled('guide_pricing_id')) {
                $gExpIds = $gt['experience_ids'] ?? [];
                if (!empty($gExpIds) && Experience::whereIn('id', $gExpIds)->where('cost_guide', '>', 0)->exists()) {
                    return response()->json([
                        "error" => "This experience already includes a guide, so an additional guide can't be added.",
                    ], 422);
                }
            }
            foreach (['accommodation_comfort', 'accommodation_provider_id', 'accommodation_pricing_id', 'vehicle_comfort', 'vehicle_provider_id', 'vehicle_pricing_id', 'guide_preference', 'guide_provider_id', 'guide_pricing_id', 'travel_pace', 'budget_sensitivity'] as $key) {
                if ($request->has($key)) $gt[$key] = $request->$key;
            }
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        $data = $request->only([
            "accommodation_comfort", "accommodation_provider_id", "accommodation_pricing_id",
            "vehicle_comfort", "vehicle_provider_id", "vehicle_pricing_id",
            "guide_preference", "guide_provider_id", "guide_pricing_id",
            "travel_pace", "budget_sensitivity",
        ]);

        // Changing a category invalidates any previously chosen provider (providers
        // differ per category), unless this same request also supplies a fresh pick.
        if ($request->has('accommodation_comfort') && !$request->has('accommodation_pricing_id')
            && $request->accommodation_comfort !== $trip->accommodation_comfort) {
            $data['accommodation_provider_id'] = null;
            $data['accommodation_pricing_id'] = null;
        }
        if ($request->has('vehicle_comfort') && !$request->has('vehicle_pricing_id')
            && $request->vehicle_comfort !== $trip->vehicle_comfort) {
            $data['vehicle_provider_id'] = null;
            $data['vehicle_pricing_id'] = null;
        }
        if ($request->has('guide_preference') && !$request->has('guide_pricing_id')
            && $request->guide_preference !== $trip->guide_preference) {
            $data['guide_provider_id'] = null;
            $data['guide_pricing_id'] = null;
        }

        // Validate every pinned rate belongs to its named provider and is an
        // approved, active row of the right service type - otherwise a traveller
        // could pin an arbitrary/unapproved pricing id to any provider (#18).
        $valid = $this->pinnedRatesValid([
            [$data['accommodation_provider_id'] ?? null, $data['accommodation_pricing_id'] ?? null, 'accommodation'],
            [$data['vehicle_provider_id'] ?? null,       $data['vehicle_pricing_id'] ?? null,       'transport'],
            [$data['guide_provider_id'] ?? null,         $data['guide_pricing_id'] ?? null,         'guide'],
        ]);
        if (!$valid) {
            return response()->json(["error" => "Selected provider rate is invalid or unavailable."], 422);
        }

        // Guide is EXCLUSIVE: if the trip's experience already provides a guide, an
        // additional guide provider can't be pinned on top (unlike accommodation /
        // transport, which are distinct segments and stack).
        if (!empty($data['guide_pricing_id']) && $this->tripHasIncludedGuide($trip)) {
            return response()->json([
                "error" => "This experience already includes a guide, so an additional guide can't be added.",
            ], 422);
        }

        $trip->update($data);

        return response()->json(array_filter([
            "success" => true,
            "stacking_warning" => $request->filled('accommodation_pricing_id')
                ? $this->accommodationAlreadyIncluded($trip)
                : null,
        ], fn ($v) => $v !== null));
    }

    /**
     * What is already housing people, so a hotel pinned on top can say so.
     *
     * A guide is exclusive and simply refused, because an experience that
     * provides one cannot want another. Accommodation is not like that: a
     * fourteen-day trek sleeps in tents in the middle and wants a hotel at each
     * end, and those are different nights. Refusing the pin would block a real
     * need; saying nothing charged the same bed twice - ₹67,600 of it on one
     * Everest trip - with nothing on screen to notice.
     *
     * So it warns. Returns the sentence to show, or null when nothing on the
     * trip houses anybody. Pass a day to ask about that night alone.
     */
    protected function accommodationAlreadyIncluded(Trip $trip, ?int $dayId = null): ?string
    {
        $query = Experience::where('includes_accommodation', true);

        if ($dayId) {
            $query->whereIn('id', TripDayExperience::where('trip_day_id', $dayId)->select('experience_id'));
        } else {
            $query->whereIn('id', TripSelectedExperience::where('trip_id', $trip->id)->select('experience_id'));
        }

        $housed = $query->get(['name', 'cost_accommodation']);
        if ($housed->isEmpty()) {
            return null;
        }

        $names = $housed->pluck('name')->implode(' and ');
        $perHead = (float) $housed->sum('cost_accommodation');

        $where = $dayId ? 'This day is part of' : 'This trip includes';
        $cost = $perHead > 0
            ? ' - ₹' . number_format($perHead) . ' a head of it is already in the price'
            : '';

        return "{$where} {$names}, which already houses your travellers{$cost}. "
             . "Anything booked here is charged on top of that.";
    }

    /**
     * True when any experience selected on the trip already bundles a guide
     * (cost_guide > 0) - used to block adding a duplicate guide provider.
     */
    private function tripHasIncludedGuide(Trip $trip): bool
    {
        $ids = $trip->selectedExperiences()->pluck('experience_id');
        if ($ids->isEmpty()) {
            return false;
        }
        return Experience::whereIn('id', $ids)->where('cost_guide', '>', 0)->exists();
    }

    protected function saveTripName(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "trip_name" => "required|string|min:2|max:120",
        ], [
            "trip_name.required" => "Please enter a trip name.",
            "trip_name.min"      => "The trip name must be at least 2 characters.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $gt['trip_name'] = $request->trip_name;
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        $trip->update(["trip_name" => $request->trip_name]);
        return response()->json(["success" => true]);
    }

    protected function addDayToTrip(Request $request): JsonResponse
    {
        $afterDayNumber = $request->input('after_day_number');
        $dayNote = $request->input('day_note');
        $dayType = $request->input('day_type', 'rest');
        $validDayTypes = ['arrival', 'activity', 'rest', 'travel', 'departure', 'free'];
        if (!in_array($dayType, $validDayTypes)) $dayType = 'rest';

        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $itinerary = $gt['ai_itinerary'] ?? ['days' => []];
            $dayCount = count($itinerary['days']);

            if ($afterDayNumber !== null && $afterDayNumber !== '') {
                // Insert after the specified day and renumber
                $insertAt = (int) $afterDayNumber; // 0-indexed insert position
                array_splice($itinerary['days'], $insertAt, 0, [[
                    'title' => 'Day ' . ($insertAt + 1),
                    'description' => $dayNote,
                    'experiences' => [],
                ]]);
                // Renumber all days
                foreach ($itinerary['days'] as $i => &$d) {
                    $d['title'] = 'Day ' . ($i + 1);
                }
                unset($d);
            } else {
                $itinerary['days'][] = [
                    'title' => 'Day ' . ($dayCount + 1),
                    'description' => $dayNote,
                    'experiences' => [],
                ];
            }

            $gt['ai_itinerary'] = $itinerary;
            $this->saveGuestTrip($gt);
            $newDayNum = ($afterDayNumber !== null && $afterDayNumber !== '') ? (int) $afterDayNumber + 1 : $dayCount + 1;
            return response()->json(["success" => true, "day" => ['id' => $newDayNum, 'day_number' => $newDayNum]]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        if ($afterDayNumber !== null && $afterDayNumber !== '') {
            $afterDayNumber = (int) $afterDayNumber;
            // Shift all days after the insertion point up by 1
            $trip->tripDays()
                ->where('day_number', '>', $afterDayNumber)
                ->orderByDesc('day_number')
                ->each(function ($d) {
                    $d->update(['day_number' => $d->day_number + 1, 'sort_order' => $d->day_number]);
                });

            $dayTypeLabels = ['rest' => 'Rest & Relax', 'travel' => 'Travel Day', 'free' => 'Explore Nearby', 'activity' => 'Activity Day', 'arrival' => 'Arrival Day', 'departure' => 'Departure Day'];
            $day = TripDay::create([
                "trip_id" => $trip->id,
                "day_number" => $afterDayNumber + 1,
                "sort_order" => $afterDayNumber,
                "title" => $dayTypeLabels[$dayType] ?? null,
                "description" => $dayNote,
                "day_type" => $dayType,
                "added_by" => "traveller",
            ]);
        } else {
            $maxDay = $trip->tripDays()->max("day_number") ?? 0;
            $dayTypeLabels = ['rest' => 'Rest & Relax', 'travel' => 'Travel Day', 'free' => 'Explore Nearby', 'activity' => 'Activity Day', 'arrival' => 'Arrival Day', 'departure' => 'Departure Day'];
            $day = TripDay::create([
                "trip_id" => $trip->id,
                "day_number" => $maxDay + 1,
                "sort_order" => $maxDay,
                "title" => $dayTypeLabels[$dayType] ?? null,
                "description" => $dayNote,
                "day_type" => $dayType,
                "added_by" => "traveller",
            ]);
        }

        // Recalculate dates for ALL days and update trip end_date
        if ($trip->start_date) {
            $trip->tripDays()->orderBy('day_number')->each(function ($d) use ($trip) {
                $d->update(['date' => $trip->start_date->copy()->addDays($d->day_number - 1)]);
            });
            $maxDay = $trip->tripDays()->max('day_number');
            $trip->update(['end_date' => $trip->start_date->copy()->addDays($maxDay - 1)]);
        }

        return response()->json(["success" => true, "day" => $day->fresh()]);
    }

    protected function removeDayFromTrip(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $itinerary = $gt['ai_itinerary'] ?? ['days' => []];
            $dayId = (int) $request->day_id;
            if (isset($itinerary['days'][$dayId - 1])) {
                array_splice($itinerary['days'], $dayId - 1, 1);
            }
            $gt['ai_itinerary'] = $itinerary;
            $this->saveGuestTrip($gt);
            return response()->json(["success" => true]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["error" => "Trip not found"], 404);

        $day = TripDay::where("id", $request->day_id)->where("trip_id", $trip->id)->first();
        if (!$day) return response()->json(["error" => "Day not found"], 404);

        // A day carrying an experience is not the traveller's to delete here.
        //
        // The price is worked out from the DAYS; the journey list beside it is
        // read from the SELECTED experiences. Deleting a day that held one
        // parted the two: the panel went on listing "Barley, Butter Tea and a
        // Spiti Kitchen - ₹1,500 per person" while the total fell to zero, and
        // the trip could then be confirmed owing nothing at all.
        //
        // Removing the experience from the journey is the way to drop its days,
        // and that path rebuilds the timeline afterwards. This button is for
        // the empty days somebody added.
        if ($day->experiences()->exists()) {
            $name = $day->experiences()->with('experience')->first()?->experience?->name;

            return response()->json([
                "error" => $name
                    ? "This day is part of \"{$name}\". Remove that experience from your journey to drop its days."
                    : "This day belongs to an experience. Remove the experience from your journey to drop its days.",
            ], 422);
        }

        $day->delete();

        $days = $trip->tripDays()->orderBy("sort_order")->get();
        foreach ($days as $i => $day) {
            $newDate = $trip->start_date ? $trip->start_date->copy()->addDays($i) : null;
            $day->update(["day_number" => $i + 1, "sort_order" => $i, "date" => $newDate]);
        }
        app(SpAvailabilityService::class)->moveForTrip($trip);

        // Update trip end_date
        if ($trip->start_date) {
            $maxDay = $trip->tripDays()->max('day_number') ?: 0;
            // No days left, no last day: the end goes, as moveTripToDate() does.
            $trip->update(['end_date' => $maxDay > 0 ? $trip->start_date->copy()->addDays($maxDay - 1) : null]);
        }

        return response()->json(["success" => true]);
    }

    protected function getTripPricing(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            $gt = $this->guestTrip();
            $pricing = $this->computeGuestPricing($gt);
            $pricing['experiences'] = $this->pricingExperienceLines(
                $gt['experience_ids'] ?? [],
                (int) ($gt['adults'] ?? 1) + (int) ($gt['children'] ?? 0) + (int) ($gt['infants'] ?? 0)
            );
            return response()->json(["success" => true, "pricing" => $this->hideInternalMargins($pricing)]);
        }

        $trip = $this->resolveTrip($request);
        if (!$trip) return response()->json(["success" => true, "pricing" => []]);
        if ($trip->hiddenFrom(Auth::user())) {
            return response()->json(["success" => true, "pricing" => [], "hidden" => true]);
        }

        $calculator = app(CostCalculatorService::class);
        $pricing = $calculator->calculate($trip);

        // Include payment balance for portal
        $totalPaid = $trip->travellerPayments()
            ->where('payment_status', 'paid')
            ->sum('amount');
        $pricing['total_paid'] = $totalPaid;
        $pricing['balance_due'] = max(0, ($pricing['final_price'] ?? 0) - $totalPaid);

        // Per-experience base price (per person) for the pricing summary. Display
        // only - NOT summed into the total, since CostCalculatorService already
        // distributes each experience's cost across the component lines.
        $pricing['experiences'] = $this->pricingExperienceLines(
            $trip->selectedExperiences()->orderBy('sort_order')->pluck('experience_id')->all(),
            (int) $trip->adults + (int) $trip->children + (int) $trip->infants
        );

        return response()->json(["success" => true, "pricing" => $this->hideInternalMargins($pricing)]);
    }

    /**
     * The part of a pricing payload a traveller may see. Margins, commissions
     * and the cost of each line stay on the server for payouts and reporting.
     */
    private function hideInternalMargins(array $pricing): array
    {
        // What the traveller is shown is Trip Cost, GST and Final Price, and
        // what they have paid (HECO's feedback, 2026-10-28). Only those leave
        // the server: every margin, the cost of each line and the subtotal
        // used to travel in this answer and were merely not drawn.
        return array_intersect_key($pricing, array_flip([
            'final_price', 'gst_amount', 'gst_percent', 'total_paid', 'balance_due', 'currency',
            // Their own credit, taken off the Final Price (answers, 2026-11-12, Q4).
            'credit_used',
        ]));
    }

    /**
     * Itemised experience lines (name + per-person base price) for the pricing
     * summary, in the trip's experience order. Skips experiences with no price.
     */
    protected function pricingExperienceLines(array $expIds, int $groupSize = 1): array
    {
        if (empty($expIds)) return [];
        $exps = Experience::whereIn('id', $expIds)->with('priceSlabs')->get()->keyBy('id');
        $lines = [];
        foreach ($expIds as $id) {
            $e = $exps->get($id);
            if (!$e) continue;
            // Per-person price for THIS group size (req 3.2), matching the calculator.
            $perPerson = $e->travellerPricePerPerson(max($groupSize, 1));
            if ($perPerson <= 0) continue;
            $lines[] = [
                'name'             => $e->name,
                'price_per_person' => $perPerson,
                'currency'         => $e->price_currency ?: 'INR',
            ];
        }
        return $lines;
    }

    protected function getTripImpact(Request $request): JsonResponse
    {
        if (!Auth::check() || $request->trip_id === 'guest' || !$request->filled('trip_id')) {
            return response()->json(["success" => true, "impacts" => [], "total_contribution" => 0]);
        }
        $trip = Trip::where("id", $request->trip_id)
            ->where("user_id", Auth::id())
            ->first();
        if (!$trip) {
            return response()->json(["success" => true, "impacts" => [], "total_contribution" => 0]);
        }

        $impact = app(ImpactCalculatorService::class)->calculateForTrip($trip);

        // Normalise the service's per-project rows into the flat shape the
        // homepage Impact tab expects (audit H1: key was `impact` not `impacts`,
        // and the field names didn't match).
        $impacts = [];
        foreach (($impact['projects'] ?? []) as $p) {
            $impacts[] = [
                'region_name'       => $p['region'] ?? '',
                'project_name'      => $p['project_name'] ?? 'Regenerative Project',
                'action_type'       => $p['action_type'] ?? null,
                'contribution'      => $p['contribution'] ?? 0,
                'impact_value'      => $p['impact_units'] ?? null,
                'impact_unit_label' => $p['impact_unit_label'] ?? null,
            ];
        }

        return response()->json([
            "success"            => true,
            "impacts"            => $impacts,
            "total_contribution" => $impact['total_contribution'] ?? 0,
        ]);
    }

    protected function requestSupport(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(["error" => "Please log in to request support."], 401);
        }

        $validator = Validator::make($request->all(), [
            "message" => "required|string",
            "trip_id" => "nullable|integer",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // Only attach the trip (and read its payment status) when it belongs to
        // the caller - otherwise a user could reference someone else's trip and
        // learn whether it has a payment. HCT staff may reference any trip.
        $tripId = null;
        $hasPayment = false;
        if ($request->filled("trip_id") && $request->trip_id !== 'guest') {
            $trip = Trip::find($request->trip_id);
            if ($trip && ((int) $trip->user_id === (int) $user->id || $user->isHct())) {
                $tripId = $trip->id;
                $hasPayment = $trip->travellerPayments()->exists();
            }
        }

        $support = SupportRequest::create([
            "user_id" => $user->id,
            "trip_id" => $tripId,
            "message" => $request->message,
            "traveller_status" => $hasPayment ? "client" : "lead",
        ]);

        // Notify the team so support requests aren't silently stranded in the DB (#27).
        $support->setRelation('user', $user);
        $adminEmail = Setting::getValue('site_email') ?: 'info@heco.eco';
        $this->sendMail($adminEmail, new SupportRequestEmail($support), 'support_request:' . $support->id);

        return response()->json(["success" => true, "message" => "Support request submitted"]);
    }

    /**
     * Somebody wrote in from the Contact page.
     *
     * The page has always posted `contact_form`, and nothing here has ever
     * known that key: every message got "Unknown action" and the visitor got
     * "Failed to send message. Please try again." - however many times they
     * tried. A public site with a contact form that cannot be contacted
     * through.
     *
     * It sends the message on and keeps no row of its own. Only one of the
     * seven topics is about a trip; turning "Media & Press" into a Trip and a
     * Lead to have somewhere to put it would fill HCT's pipeline with things
     * nobody is selling to. A reply-to on the mail is what makes this useful:
     * HCT presses Reply and it reaches the person who wrote.
     */
    protected function contactForm(Request $request): JsonResponse
    {
        // A public endpoint that sends mail is a way to fill somebody's inbox,
        // so it is held to a handful an hour from one address.
        //
        // Only a message that actually goes counts against that. Charging the
        // allowance on the way in spends it on mistyped addresses, and five
        // typos would have shut somebody out for an hour without a single
        // message reaching us. The counter is raised further down, once there
        // is something to send.
        $key = 'contact-form:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'error' => 'You have sent us a few messages already. Please give us a little time to reply to those first.',
            ], 429);
        }

        $topics = [
            'booking' => 'Booking Inquiry',
            'experience' => 'Experience Information',
            'partnership' => 'Partnership Opportunity',
            'support' => 'Customer Support',
            'feedback' => 'Feedback & Suggestions',
            'media' => 'Media & Press',
            'other' => 'Other',
        ];

        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'email' => 'required|email|max:150',
            'phone' => 'nullable|string|max:30',
            'subject' => 'required|in:' . implode(',', array_keys($topics)),
            'message' => 'required|string|max:5000',
        ], [
            'first_name.required' => 'Please tell us your name.',
            'email.required' => 'Please leave an email address so we can reply.',
            'email.email' => 'That email address does not look right.',
            'subject.required' => 'Please choose what this is about.',
            'subject.in' => 'Please choose what this is about.',
            'message.required' => 'Please write your message.',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        RateLimiter::hit($key, 3600);

        $name = trim($request->input('first_name') . ' ' . (string) $request->input('last_name'));
        $to = Setting::getValue('site_email') ?: config('mail.admin_address');

        // Written down before it is sent. `sendMail` defers the SMTP round trip
        // to after the response, so a mail server that is down fails where
        // nobody is looking - and this is the only copy of what they said.
        Log::info('Contact form message', [
            'name' => $name,
            'email' => $request->input('email'),
            'phone' => $request->input('phone'),
            'topic' => $topics[$request->input('subject')],
            'message' => $request->input('message'),
            'ip' => $request->ip(),
        ]);

        $this->sendMail($to, new ContactMessageEmail(
            $name,
            (string) $request->input('email'),
            $request->input('phone'),
            $topics[$request->input('subject')],
            (string) $request->input('message'),
            $request->headers->get('referer'),
        ), 'contact_form');

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'contact_form',
            'details' => $topics[$request->input('subject')] . ' - ' . $request->input('email'),
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Thank you - we have your message and will come back to you.",
        ]);
    }

    protected function subscribeNewsletter(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "email" => "required|email|max:255",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $email = strtolower(trim($request->email));

        // Whoever this address already belongs to, if anybody. Read before the
        // rows below need it: `$user` was used three times here and never
        // defined, so every signup - from the landing page footer, logged in or
        // not - died on "Undefined variable $user" and nothing was ever stored.
        //
        // One address can hold a traveller account and a provider account, so
        // this takes the traveller's if there is one and otherwise the first;
        // it is only used to mark the subscriber as a known customer.
        $user = User::where("email", $email)->orderByRaw("user_role = 'traveller' DESC")->first();

        // If this email belongs to registered users, flip their opt-in. Every
        // account on the address, not the first one found - the subscription
        // belongs to the inbox, not to one of its roles.
        User::where("email", $email)->update(["newsletter_optin" => true]);

        // Upsert into the canonical subscribers table. If the email was
        // previously unsubscribed, re-subscribe them.
        $subscriber = NewsletterSubscriber::firstOrNew(["email" => $email]);
        $isNew = !$subscriber->exists;
        $subscriber->fill([
            "user_id"         => $user?->id,
            "is_customer"     => (bool) $user,
            "source"          => $subscriber->source ?: ($request->input("source") ?: "landing"),
            "ip_address"      => $request->ip(),
            "unsubscribed_at" => null,
        ]);
        if ($isNew) {
            $subscriber->subscribed_at = now();
        }
        $subscriber->save();

        ActivityLog::create([
            "user_id" => $user?->id,
            "action" => "newsletter_subscribe",
            "details" => $email,
            "ip_address" => $request->ip(),
        ]);

        // Only fire welcome + admin notification on the first real subscribe.
        // Re-subscribes (after unsubscribe) and dedupe submits stay quiet.
        if ($isNew) {
            try {
                \Illuminate\Support\Facades\Mail::to($email)
                    ->send(new NewsletterWelcomeEmail($email, \App\Support\SiteUrl::portal('/home')));
            } catch (\Throwable $e) {
                \Log::warning("Newsletter welcome mail failed for {$email}: " . $e->getMessage());
            }

            $adminAddress = config('mail.admin_address');
            if ($adminAddress) {
                try {
                    \Illuminate\Support\Facades\Mail::to($adminAddress)
                        ->send(new AdminNewSubscriberEmail($subscriber));
                } catch (\Throwable $e) {
                    \Log::warning("Admin new-subscriber mail failed: " . $e->getMessage());
                }
            }
        }

        return response()->json(["success" => true, "message" => "Thanks for subscribing!"]);
    }

    protected function getUserTrips(Request $request): JsonResponse
    {
        $user = Auth::user();
        // Only what the itineraries cards draw. The whole row went out before,
        // carrying the HRP and HCT shares, HCT's own notes and the AI's raw reply.
        //
        // Every trip of theirs as a card, grouped Upcoming and Past, each with
        // what is still to pay on it (answers, 2026-11-12, Q7). A trip the team
        // is still building out of sight is not shown at all.
        $today = now()->startOfDay();
        $trips = Trip::where("user_id", $user->id)
            ->where("status", "!=", "cancelled")
            ->with("regions")
            ->withSum(['travellerPayments as paid' => fn ($q) => $q->where('payment_status', 'paid')], 'amount')
            ->orderBy("updated_at", "desc")
            ->get()
            ->reject(fn (Trip $trip) => $trip->hiddenFrom($user))
            ->map(function (Trip $trip) use ($today) {
                $lastDay = ($trip->end_date ?? $trip->start_date)?->copy()->startOfDay();
                $past = $trip->status === 'completed' || ($lastDay && $lastDay->lt($today));
                $price = (float) $trip->final_price;
                return $trip->only(["id", "trip_id", "trip_name", "status", "start_date", "end_date", "final_price"]) + [
                    "regions" => $trip->regions->map->only(["id", "name"])->values(),
                    "hct_built" => $trip->isHctBuilt(),
                    "paid" => (float) $trip->paid,
                    "balance_due" => $price > 0 ? max(0, round($price - (float) $trip->paid, 2)) : null,
                    "when" => $past ? 'past' : 'upcoming',
                ];
            })
            ->values();
        return response()->json(["trips" => $trips]);
    }

    protected function reopenTrip(Request $request): JsonResponse
    {
        $user = Auth::user();
        $trip = Trip::where("id", $request->trip_id)->where("user_id", $user->id)->first();
        if (!$trip) {
            return response()->json(["error" => "Trip not found"], 404);
        }
        // Mirrors eraseTrip: once a trip is confirmed/running/completed it's a real
        // booking. Reopening (status→not_confirmed) would break payment reconciliation
        // and SP coordination, so route the user through HCT instead.
        if ($trip->status !== 'not_confirmed') {
            return response()->json([
                "error" => "This trip can no longer be reopened. Confirmed trips must be modified by our team - please use Request Support.",
            ], 422);
        }
        $trip->update(["stage" => "open"]);
        return response()->json(["success" => true]);
    }

    protected function eraseTrip(Request $request): JsonResponse
    {
        $user = Auth::user();
        $trip = Trip::where("id", $request->trip_id)->where("user_id", $user->id)->first();
        if (!$trip) {
            return response()->json(["error" => "Trip not found"], 404);
        }
        // Only draft (unpaid) trips can be erased by the traveller. Once a payment
        // has been received the trip is a real booking - cancellation must go
        // through HCT (refund, SP coordination, etc.) per MVP rules.
        if ($trip->status !== 'not_confirmed') {
            return response()->json([
                "error" => "This trip can no longer be erased. Confirmed trips must be cancelled by our team - please use Request Support.",
            ], 422);
        }
        $trip->update(["status" => "cancelled", "stage" => "closed"]);
        // Free up any held room bookings.
        app(\App\Services\RoomAvailabilityService::class)->releaseForTrip($trip->id);
        app(SpAvailabilityService::class)->releaseForTrip($trip->id);
        return response()->json(["success" => true]);
    }

    protected function syncGuestJourney(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(["error" => "Login required"], 401);
        }

        $gt = session('guest_trip');
        if (!$gt || empty($gt['experience_ids'] ?? [])) {
            session()->forget('guest_trip');
            return response()->json(["success" => true]);
        }

        [$tripId, $notes] = app(GuestJourneyService::class)->mergeInto($user, $gt, session('guest_chat', []));

        session()->forget(['guest_trip', 'guest_chat']);

        // Said, not swallowed. Something the guest chose may not have come
        // across, and they are about to look at the trip and wonder why. The
        // page reloads straight after this call, so it is flashed as well as
        // returned - a toast raised here would go with the old page.
        if ($notes) {
            session()->flash('error', implode(' ', $notes));
        }

        return response()->json(array_filter([
            "success" => true,
            "trip_id" => $tripId,
            "notice"  => $notes ? implode(' ', $notes) : null,
        ], fn ($v) => $v !== null));
    }


    /**
     * Sync guest trip data directly into DB for a user (called from login/signup).
     * Returns the trip ID or null.
     */
    protected function syncGuestTripToDb($user, array $gt, array $chatHistory = []): ?int
    {
        [$tripId] = app(GuestJourneyService::class)->mergeInto($user, $gt, $chatHistory);
        return $tripId;
    }


    protected function generateItinerary(Request $request): JsonResponse
    {
        set_time_limit(120);

        $isGuest = !Auth::check();

        // Build experience list from session or DB
        if ($isGuest) {
            $gt = $this->guestTrip();
            // Sync group size from request if provided
            if ($request->filled('adults')) {
                $gt['adults'] = (int) $request->adults;
                $gt['children'] = (int) ($request->children ?? $gt['children'] ?? 0);
                $gt['infants'] = (int) ($request->infants ?? $gt['infants'] ?? 0);
                $this->saveGuestTrip($gt);
            }
            // Start date and group size are required
            if (empty($gt['start_date'])) {
                return response()->json(["error" => "Please set a start date for your trip before generating the itinerary."], 422);
            }
            if (empty($gt['adults']) || $gt['adults'] < 1) {
                return response()->json(["error" => "Please set the group size (adults) before generating the itinerary."], 422);
            }
            $expIds = $gt['experience_ids'] ?? [];
            if (empty($expIds)) {
                return response()->json(["error" => "Add experiences to your trip first"], 422);
            }
            $expModels = Experience::whereIn('id', $expIds)->with(['region', 'days'])->get()
                ->sortBy(function ($exp) use ($expIds) {
                    return array_search($exp->id, $expIds);
                })->values();
            $adults = $gt['adults'] ?: 1;
            $preferences = ($gt['accommodation_comfort'] ?: 'standard') . " comfort, " . ($gt['travel_pace'] ?: 'moderate') . " pace";
        } else {
            $trip = $this->resolveTrip($request);
            if (!$trip) {
                return response()->json(["error" => "No trip found. Add experiences first."], 422);
            }
            // Start date and group size are required
            if (!$trip->start_date) {
                return response()->json(["error" => "Please set a start date for your trip before generating the itinerary."], 422);
            }
            if (!$trip->adults || $trip->adults < 1) {
                return response()->json(["error" => "Please set the group size (adults) before generating the itinerary."], 422);
            }
            // Sync group size from request if provided
            if ($request->filled('adults')) {
                $trip->update([
                    'adults' => (int) $request->adults,
                    'children' => (int) ($request->children ?? $trip->children),
                    'infants' => (int) ($request->infants ?? $trip->infants),
                ]);
            }
            $trip->load(["selectedExperiences" => function ($q) { $q->orderBy('sort_order'); }, "selectedExperiences.experience.region", "selectedExperiences.experience.days"]);
            $expModels = $trip->selectedExperiences->pluck('experience')->filter();
            $adults = $trip->adults ?: 1;
            $preferences = ($trip->accommodation_comfort ?? "standard") . " comfort, " . ($trip->travel_pace ?? "moderate") . " pace";
        }

        $experiences = $expModels->map(function ($exp) {
            if (!$exp) return null;
            return [
                "experience_id" => $exp->id,
                "name" => $exp->name,
                "slug" => $exp->slug,
                "type" => $exp->type,
                "region" => $exp->region->name ?? "Unknown",
                "duration_type" => $exp->duration_type,
                "duration_days" => $exp->duration_days,
                "duration_hours" => $exp->duration_hours,
                "difficulty_level" => $exp->difficulty_level,
                "base_cost_per_person" => $exp->base_cost_per_person,
                "includes_accommodation" => $exp->includes_accommodation,
                "includes_guide" => $exp->includes_guide,
                "includes_transport" => $exp->includes_transport,
            ];
        })->filter()->values()->toArray();

        if (empty($experiences)) {
            return response()->json(["error" => "Add experiences to your trip first"], 422);
        }

        // Gather trip details (start/end location, dates, anchor point)
        if ($isGuest) {
            $startLocation = $gt['start_location'] ?? '';
            $endLocation = $gt['end_location'] ?? '';
            $startDate = $gt['start_date'] ?? '';
            $endDate = $gt['end_date'] ?? '';
            $anchorPoint = $gt['anchor_point'] ?? '';
            $pickupPref = $gt['pickup_preference'] ?? '';
        } else {
            $startLocation = $trip->start_location ?? '';
            $endLocation = $trip->end_location ?? '';
            $startDate = $trip->start_date ?? '';
            $endDate = $trip->end_date ?? '';
            $anchorPoint = $trip->anchor_point ?? '';
            $pickupPref = $trip->pickup_preference ?? '';
        }

        // Calculate duration and build day-to-experience mapping
        $dayMapping = [];
        $dayNum = 1;

        // Experience days only (no separate arrival/departure days)
        foreach ($experiences as $exp) {
            $expDays = ($exp["duration_type"] === "multi_day") ? ($exp["duration_days"] ?? 1) : 1;
            for ($d = 1; $d <= $expDays; $d++) {
                $dayMapping[] = [
                    "day" => $dayNum,
                    "day_type" => "activity",
                    "experience_id" => $exp["experience_id"],
                    "experience_name" => $exp["name"],
                    "day_of_experience" => $d,
                    "total_experience_days" => $expDays,
                ];
                $dayNum++;
            }
        }

        $totalDays = $dayNum - 1;
        $duration = max($totalDays, $request->get("duration", $totalDays));

        // Build regions list from experiences
        $regions = collect($experiences)->pluck("region")->unique()->implode(", ");
        $children = $isGuest ? ($gt['children'] ?? 0) : ($trip->children ?? 0);

        // Build prompt
        $promptBuilder = app(PromptBuilderService::class);
        $promptData = $promptBuilder->build("itinerary_generation", [
            "selected_experiences" => json_encode($experiences),
            "duration" => $duration,
            "group_size" => $adults,
            "children" => $children,
            "preferences" => $preferences,
            "regions" => $regions,
            "start_location" => $startLocation ?: 'Not specified',
            "end_location" => $endLocation ?: ($startLocation ?: 'Not specified'),
            "start_date" => $startDate ?: 'Not specified',
            "end_date" => $endDate ?: 'Not specified',
            "anchor_point" => $anchorPoint ?: 'Not specified',
            "pickup_preference" => $pickupPref ?: 'Not specified',
        ]);

        $dayMappingInstruction = "\n\nDAY-TO-EXPERIENCE MAPPING (follow this EXACTLY - do NOT add, remove, or reorder days):\n" . json_encode($dayMapping) . "\n\nYou MUST create exactly " . $totalDays . " days. Rules:\n- Activity days: MUST include the experience_id from the mapping. For multi-day experiences, write unique title/notes per day.\n- Include 'day_type' field in each day's JSON output (activity).";

        $messages = [];
        if ($promptData) {
            $messages[] = ["role" => "system", "content" => $promptData["system_prompt"] . $dayMappingInstruction];
            $messages[] = ["role" => "user", "content" => $promptData["user_prompt"]];
        } else {
            $fallbackContext = "Create a " . $duration . "-day itinerary for " . $adults . " adults using: " . json_encode($experiences);
            if ($startLocation) $fallbackContext .= "\nStarting from: " . $startLocation;
            if ($startDate) $fallbackContext .= "\nDates: " . $startDate . " to " . ($endDate ?: 'flexible');
            $messages[] = ["role" => "system", "content" => "You are an itinerary planner. Output JSON only: {\"days\": [{\"title\": \"...\", \"experiences\": [{\"experience_id\": N, \"name\": \"...\", \"start_time\": \"09:00\", \"end_time\": \"17:00\", \"notes\": \"...\"}], \"notes\": \"...\"}]}" . $dayMappingInstruction];
            $messages[] = ["role" => "user", "content" => $fallbackContext];
        }

        $aiResponse = $this->callAi($messages, [
            "temperature" => $promptData["temperature"] ?? 0.5,
            "max_tokens" => $promptData["max_tokens"] ?? 2048,
            "format" => "json",
            "gemini_model" => "gemini-2.5-flash-lite",
            "fast_timeout" => 30,
            // The longest answer this system asks for: a fortnight of days,
            // each with its timings, transport, meals and costs. It used to be
            // about 7,250 tokens and 67 seconds, which is past the 60 nginx
            // allows a request; the prompt was shortened at v3 and it is now
            // about 5,000 and 32. The ceiling that lets it finish lives on the
            // prompt row, where the rest of its settings are.
            "timeout" => 55,
        ]);

        // Try to get AI titles/notes, but don't fail if AI is unavailable
        $aiDays = [];
        $responseText = '';
        if ($aiResponse && !empty($aiResponse["content"])) {
            $responseText = $aiResponse["content"];
            $jsonStr = $responseText;
            if (preg_match('/```(?:json)?\s*([\s\S]*?)```/', $responseText, $m)) {
                $jsonStr = trim($m[1]);
            }
            $aiParsed = json_decode($jsonStr, true);
            if (!$aiParsed) {
                $aiParsed = json_decode($this->repairTruncatedJson($jsonStr), true);
            }
            if ($aiParsed && isset($aiParsed["days"])) {
                $aiParsed = $this->normalizeItinerary($aiParsed);
                $aiDays = $aiParsed["days"];
            }
        }

        // Index experiences by ID for fast lookup while filling day details.
        $expById = $expModels->keyBy('id');

        // Trip-level service preferences seed the per-day services.
        if ($isGuest) {
            $accomComfort = $gt['accommodation_comfort'] ?? null;
            $vehicleComfort = $gt['vehicle_comfort'] ?? null;
            $guidePref = $gt['guide_preference'] ?? null;
        } else {
            $accomComfort = $trip->accommodation_comfort;
            $vehicleComfort = $trip->vehicle_comfort;
            $guidePref = $trip->guide_preference;
        }

        // Maps inclusion labels (from the Experience editor) to TripDayService rows.
        $inclusionToService = [
            'breakfast'      => ['type' => 'meal',          'desc' => 'Breakfast'],
            'lunch'          => ['type' => 'meal',          'desc' => 'Lunch'],
            'dinner'         => ['type' => 'meal',          'desc' => 'Dinner'],
            'snacks'         => ['type' => 'meal',          'desc' => 'Snacks'],
            'accommodation'  => ['type' => 'accommodation', 'desc' => 'Accommodation'],
            'guide'          => ['type' => 'guide',         'desc' => 'Guide'],
            'transport'      => ['type' => 'transport',     'desc' => 'Transport'],
        ];

        // Build deterministic itinerary from day mapping. Each day pulls its
        // title/description/inclusions from the matching ExperienceDay row
        // (filled in the Experience editor), falling back to phase-aware
        // defaults if no per-day data exists. AI is purely additive.
        $parsed = ["days" => []];
        foreach ($dayMapping as $idx => $dm) {
            $aiDay = $aiDays[$idx] ?? [];
            $expId = $dm["experience_id"];
            $exp = $expById->get($expId);
            $expName = $dm["experience_name"];
            $dayOfExp = $dm["day_of_experience"] ?? 1;
            $totalExpDays = $dm["total_experience_days"] ?? 1;
            $regionName = $exp?->region?->name;

            // Pull the matching ExperienceDay (Day N of the experience).
            $expDay = $exp?->days?->firstWhere('day_number', $dayOfExp);

            // Title - prefer the editor's day title, then generic.
            $genericTitle = $totalExpDays > 1
                ? $expName . " - Day " . $dayOfExp . " of " . $totalExpDays
                : $expName;
            $editorTitle = $expDay?->title ? ($expName . ' - ' . $expDay->title) : null;

            // Description - prefer the editor's per-day short description,
            // then phase phrasing built from experience.short_description.
            if ($totalExpDays > 1) {
                if ($dayOfExp === 1) {
                    $phase = "Begin your " . $expName . " journey";
                } elseif ($dayOfExp === $totalExpDays) {
                    $phase = "Conclude your " . $expName . " journey";
                } else {
                    $phase = "Continue your " . $expName . " journey";
                }
            } else {
                $phase = "Spend the day exploring " . $expName;
            }
            $genericDescription = $regionName ? ($phase . " in " . $regionName . ".") : ($phase . ".");
            if ($exp?->short_description) {
                $genericDescription .= " " . $exp->short_description;
            }
            $editorDescription = $expDay?->short_description ?: null;

            // Times - the host's win. The AI's, then 09:00-17:00, only fill in
            // for a listing that gives none.
            [$startTime, $endTime] = $exp?->timesForDay($expDay) ?? [null, null];
            if (! $startTime) {
                $startTime = $aiDay["experiences"][0]["start_time"] ?? "09:00";
                $endTime   = $aiDay["experiences"][0]["end_time"]   ?? "17:00";
            }

            // Services - first from the day's inclusions list (these are
            // bundled into the experience price → cost 0, is_included true).
            $services = [];
            $coveredTypes = [];
            $inclusions = is_array($expDay?->inclusions) ? $expDay->inclusions : [];
            foreach ($inclusions as $inc) {
                $key = strtolower(trim((string) $inc));
                if (!isset($inclusionToService[$key])) continue;
                $map = $inclusionToService[$key];
                $services[] = [
                    "service_type" => $map['type'],
                    "description"  => $map['desc'],
                    "is_included"  => true,
                    "cost"         => 0,
                ];
                $coveredTypes[$map['type']] = true;
            }

            // Trip-preference services fill any gaps the inclusions don't cover
            // and that the experience itself doesn't bundle.
            if ($accomComfort && empty($coveredTypes['accommodation']) && empty($exp?->includes_accommodation)) {
                $services[] = [
                    "service_type" => "accommodation",
                    "description"  => $accomComfort . ($regionName ? " accommodation in " . $regionName : " accommodation"),
                    "is_included"  => true,
                    "cost"         => 0,
                ];
            }
            if ($vehicleComfort && $vehicleComfort !== 'Local Transport' && empty($coveredTypes['transport']) && empty($exp?->includes_transport)) {
                $services[] = [
                    "service_type" => "transport",
                    "description"  => $vehicleComfort,
                    "is_included"  => true,
                    "cost"         => 0,
                ];
            }
            if ($guidePref && $guidePref !== 'No Guide' && empty($coveredTypes['guide']) && empty($exp?->includes_guide)) {
                $services[] = [
                    "service_type" => "guide",
                    "description"  => $guidePref . " guide for " . $expName,
                    "is_included"  => true,
                    "cost"         => 0,
                ];
            }
            // AI-suggested services last (additive only).
            if (!empty($aiDay["services"]) && is_array($aiDay["services"])) {
                foreach ($aiDay["services"] as $aiSvc) {
                    $services[] = $aiSvc;
                }
            }

            $parsed["days"][] = [
                "title"       => $aiDay["title"] ?? $editorTitle ?? $genericTitle,
                "description" => $aiDay["description"] ?? $aiDay["notes"] ?? $editorDescription ?? $genericDescription,
                "notes"       => $aiDay["notes"] ?? null,
                "day_type"    => "activity",
                "experiences" => [[
                    "experience_id" => $expId,
                    "name"          => $expName,
                    "start_time"    => $startTime,
                    "end_time"      => $endTime,
                    "notes"         => $aiDay["experiences"][0]["notes"]      ?? null,
                ]],
                "services" => $services,
            ];
        }

        if ($isGuest) {
            // Re-read session to get latest experience_ids (may have changed during AI processing)
            $gt = $this->guestTrip();
            $currentExpIds = $gt['experience_ids'] ?? [];

            // Filter AI itinerary to only include experiences still in the trip
            if (!empty($currentExpIds) && isset($parsed['days'])) {
                foreach ($parsed['days'] as &$day) {
                    $day['experiences'] = array_values(array_filter($day['experiences'] ?? [], function ($exp) use ($currentExpIds) {
                        return in_array($exp['experience_id'] ?? null, $currentExpIds);
                    }));
                }
                unset($day);
                // Remove activity days with no experiences left (keep arrival/departure/rest/travel/free days)
                $parsed['days'] = array_values(array_filter($parsed['days'], function ($day) {
                    $dayType = $day['day_type'] ?? 'activity';
                    return !empty($day['experiences']) || in_array($dayType, ['arrival', 'departure', 'rest', 'travel', 'free']);
                }));
            }

            $gt['ai_itinerary'] = $parsed;
            $gt['ai_raw_response'] = $responseText;
            $this->saveGuestTrip($gt);

            $days = $this->buildGuestTimeline($gt);
            $pricing = $this->computeGuestPricing($gt);

            return response()->json([
                "success" => true,
                "days" => $days,
                "pricing" => $pricing,
                "trip_id" => "guest",
                "message" => "Itinerary generated successfully!",
            ]);
        }

        // Persist to DB for logged-in users
        $trip->update(["ai_raw_response" => $responseText]);

        $itineraryService = app(ItineraryService::class);
        // Fan the AI's day suggestions over a deterministic per-experience plan so
        // EVERY selected experience always gets its days. The raw AI response can
        // omit an experience, which previously dropped it from the timeline (e.g.
        // two experiences added but only one shown). rebuildFromExperiences merges
        // the AI titles/descriptions/services on top of the guaranteed structure.
        $result = $itineraryService->rebuildFromExperiences($trip, $parsed['days'] ?? []);

        if (!$result) {
            return response()->json([
                "success" => false,
                "error" => "Failed to save itinerary. Please try again.",
            ], 422);
        }

        $costCalculator = app(CostCalculatorService::class);
        $pricing = $costCalculator->calculate($trip);

        $days = $trip->tripDays()->with(["experiences.experience.days", "services"])->get();

        return response()->json([
            "success" => true,
            "days" => $days,
            "pricing" => $pricing,
            "trip_id" => $trip->id,
            "message" => "Itinerary generated successfully!",
        ]);
    }

    // ===========================
    // HCT DASHBOARD
    // ===========================

    protected function getDashboardStats(Request $request): JsonResponse
    {
        $stats = [
            "total_leads" => Lead::where("stage", "follow_up")->count(),
            "active_trips" => Trip::whereIn("status", ["confirmed", "running"])->count(),
            "pending_applications" => ServiceProvider::where("status", "pending")->count(),
            "unresolved_support" => SupportRequest::where("is_resolved", false)->count(),
            "total_travelers" => User::where("user_role", "traveller")->count(),
            "total_providers" => ServiceProvider::where("status", "approved")->count(),
            "upcoming_trips" => Trip::where("status", "confirmed")
                ->where("start_date", ">=", now())
                ->where("start_date", "<=", now()->addDays(30))
                ->count(),
            "revenue_this_month" => TravellerPayment::whereMonth("payment_date", now()->month)
                ->whereYear("payment_date", now()->year)
                ->sum("amount"),
        ];
        return response()->json(["stats" => $stats]);
    }

    protected function createHctUser(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "full_name" => "required|string|max:255",
            // Unique among staff logins only - the same person may already be
            // a traveller or a provider on this address.
            "email" => ["required", "email", User::uniqueEmailRule(User::HCT_ROLES)],
            "password" => "required|min:8",
            "user_role" => "required|in:administrator,collaborator",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $user = User::create([
            "full_name" => $request->full_name,
            "email" => $request->email,
            "password" => $request->password,
            "user_role" => $request->user_role,
            "auth_type" => "email",
        ]);

        $this->logActivity('hct_user_created', 'User', $user->id, ['role' => $user->user_role, 'email' => $user->email]);
        return response()->json(["success" => true, "user" => $user]);
    }

    protected function updateHctUser(Request $request): JsonResponse
    {
        $user = User::findOrFail($request->user_id);

        // Validated rather than handed straight to update(): a clashing email
        // used to surface as a raw integrity-constraint 500 instead of saying
        // which field was wrong. Uniqueness is scoped to the role the row will
        // hold, and ignores this row so a no-op save doesn't collide with
        // itself.
        $targetRole = $request->input("user_role", $user->user_role);
        $validator = Validator::make($request->all(), [
            "full_name" => "sometimes|required|string|max:255",
            "email" => ["sometimes", "required", "email", User::uniqueEmailRule([$targetRole], $user->id)],
            "user_role" => "sometimes|required|in:administrator,collaborator",
            // nullable, because the form posts the password box on every save
            // and leaving it empty means "keep the current one" - without this
            // an ordinary name or email change fails the length rule on a blank
            // field. The save below only writes it when it is filled.
            "password" => "sometimes|nullable|min:8",
        ], [
            "email.unique" => "Another {$targetRole} account already uses this email.",
            "password.min" => "Password must be at least 8 characters.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $data = $request->only(["full_name", "email", "user_role", "mobile", "photo"]);
        if ($request->filled("password")) {
            $data["password"] = $request->password;
        }
        $user->update($data);
        $this->logActivity('hct_user_updated', 'User', $user->id, [
            'fields' => array_keys($data),
            'password_reset' => $request->filled('password'),
        ]);
        return response()->json(["success" => true]);
    }

    protected function deactivateHctUser(Request $request): JsonResponse
    {
        $user = User::findOrFail($request->user_id);
        $newStatus = $user->status === "active" ? "inactive" : "active";
        $user->update(["status" => $newStatus]);
        $this->logActivity('hct_user_status_changed', 'User', $user->id, ['status' => $newStatus]);
        return response()->json(["success" => true, "status" => $newStatus]);
    }

    protected function getSystemLists(Request $request): JsonResponse
    {
        $type = $request->get("list_type", "service_type");
        $items = SystemList::where("list_type", $type)->orderBy("sort_order")->get();
        return response()->json(["items" => $items]);
    }

    protected function saveSystemListItem(Request $request): JsonResponse
    {
        // There was no validate() here at all, so an empty name reached the
        // column as null and came back to the person as a 500 error page
        // instead of a sentence telling them which box to fill.
        $request->validate([
            'id' => 'nullable|exists:system_lists,id',
            'list_type' => 'required_without:id|nullable|string|max:60',
            'name' => 'required|string|max:150',
            'sort_order' => 'nullable|integer|min:0|max:9999',
            'description' => 'nullable|string|max:1000',
            // A signup category names the service type it stands for, and that
            // name is matched exactly against services_offered, so it must be
            // one of the service types as they are spelled. Rule::in, not
            // exists: MySQL compares without case and would let 'transport' in.
            'maps_to' => ['nullable', 'string', Rule::in(SystemList::ofType('service_type')->pluck('name')->all())],
        ], [
            'name.required' => 'Give the item a name.',
            'list_type.required_without' => 'Say which list this belongs to.',
            'maps_to.exists' => 'Pick one of the service types.',
        ]);

        $data = $request->only(["list_type", "name", "sort_order", "description", "maps_to"]);
        $data["maps_to"] = $request->input("maps_to") ?: null;
        if ($request->has("is_active")) {
            $data["is_active"] = $request->boolean("is_active");
        }
        if ($request->filled("id")) {
            $item = SystemList::findOrFail($request->id);
            $item->update($data);
        } else {
            $item = SystemList::create($data);
        }
        // Partners who already ticked this category take up the service it now
        // stands for; ServiceProvider's saving hook does the adding.
        if ($item->list_type === 'service_category' && $item->maps_to) {
            ServiceProvider::whereJsonContains('service_categories', $item->name)->get()->each->save();
        }
        return response()->json(["success" => true, "item" => $item]);
    }

    protected function deactivateSystemListItem(Request $request): JsonResponse
    {
        $item = SystemList::findOrFail($request->id);
        $item->update(["is_active" => !$item->is_active]);
        return response()->json(["success" => true, "is_active" => $item->is_active]);
    }

    protected function deleteSystemListItem(Request $request): JsonResponse
    {
        $ids = $request->input("ids");
        if (is_array($ids) && count($ids)) {
            SystemList::whereIn("id", $ids)->delete();
        } elseif ($request->filled("id")) {
            SystemList::where("id", $request->id)->delete();
        } else {
            return response()->json(["error" => "Nothing to delete"], 422);
        }
        return response()->json(["success" => true]);
    }

    protected function resetHctUserPassword(Request $request): JsonResponse
    {
        $user = User::whereIn("user_role", ["administrator", "collaborator"])->findOrFail($request->user_id);
        $user->update(["password" => Str::random(40)]);

        try {
            $token = Password::createToken($user);
            // The role rides along: the reset page is shared with the portal,
            // and this address may also carry a traveller account.
            $resetUrl = route("password.reset", [
                "token" => $token,
                "email" => $user->email,
                "role" => $user->user_role,
            ]);
            $this->sendMail($user->email, new PasswordResetEmail($user->full_name ?: $user->email, $resetUrl), "hct_pw_reset:" . $user->id);
        } catch (\Throwable $e) {
            Log::error("HCT password reset email failed [" . $user->id . "]: " . $e->getMessage());
        }

        $this->logActivity('hct_user_password_reset', 'User', $user->id);
        return response()->json(["success" => true]);
    }

    protected function getAiPrompts(Request $request): JsonResponse
    {
        // Each row names its own model, and for most of them that is the whole
        // story. The four provider_voice_* rows are the exception: when the
        // voice assistant is pointed at OpenAI, VoiceAssistantService takes the
        // model from config and the stored name is not read at all. The column
        // then showed a model that was not running, which sent somebody to edit
        // it - reasonably - and that edit would have broken the Groq path the
        // day anyone switched back.
        //
        // So the list carries both: what is actually being used, and what is
        // stored underneath it. The stored value is still what the edit form
        // opens and saves.
        $voiceOnOpenAi = strtolower(trim((string) \App\Models\Setting::getValue(
            'voice_provider',
            config('voice.provider', 'groq'),
        ))) === 'openai';

        // The portal's own rows have the same trouble for a different reason:
        // callAi picks the provider, and the `model` column is not read at all.
        // Every one of them says "mistral", from the days this ran on Ollama,
        // while the answers came from Groq and now from OpenAI. Somebody
        // reading the panel would have had no way of knowing.
        $portalKeys = ['traveller_chat', 'hct_chat', 'itinerary_generation', 'itinerary_optimization'];
        $portalModel = app(OpenAiService::class)->isAvailable()
            ? (string) config('openai.model')
            : (string) config('groq.model');

        $prompts = AiPrompt::orderBy("key")->get()->map(function ($p) use ($voiceOnOpenAi, $portalKeys, $portalModel) {
            $row = $p->toArray();

            if (in_array($p->key, $portalKeys, true)) {
                $row["effective_model"] = $portalModel;
            } else {
                $row["effective_model"] = $voiceOnOpenAi && str_starts_with((string) $p->key, 'provider_voice_')
                    ? (string) config('openai.model')
                    : (string) $p->model;
            }

            return $row;
        });

        return response()->json(["prompts" => $prompts]);
    }

    protected function saveAiPrompt(Request $request): JsonResponse
    {
        $data = $request->only([
            "name", "key", "system_prompt", "user_prompt_template",
            "model", "temperature", "max_tokens", "response_format", "notes",
        ]);
        if ($request->has("is_active")) {
            $data["is_active"] = $request->boolean("is_active");
        }

        if ($request->filled("id")) {
            $prompt = AiPrompt::findOrFail($request->id);
            $prompt->update($data);
        } else {
            $validator = Validator::make($data, [
                "name"                  => "required|string|max:255",
                "key"                   => "required|string|max:100|unique:ai_prompts,key",
                "system_prompt"         => "required|string",
                "user_prompt_template"  => "required|string",
            ]);
            if ($validator->fails()) {
                return response()->json(["error" => $validator->errors()->first()], 422);
            }
            $prompt = AiPrompt::create($data);
        }
        $this->logActivity('ai_prompt_saved', 'AiPrompt', $prompt->id, ['key' => $prompt->key]);
        return response()->json(["success" => true, "prompt" => $prompt]);
    }

    protected function deleteAiPrompt(Request $request): JsonResponse
    {
        $ids = $request->input("ids");
        if (is_array($ids) && count($ids)) {
            AiPrompt::whereIn("id", $ids)->delete();
        } elseif ($request->filled("id")) {
            AiPrompt::where("id", $request->id)->delete();
        } else {
            return response()->json(["error" => "Nothing to delete"], 422);
        }
        $this->logActivity('ai_prompt_deleted', 'AiPrompt', null, ['ids' => $ids ?: [$request->id]]);
        return response()->json(["success" => true]);
    }

    protected function getActivityLogs(Request $request): JsonResponse
    {
        $logs = ActivityLog::with("user")->orderByDesc("created_at")->paginate(config('pagination.admin_per_page', 20));

        // `details` is cast to array; surface a plain-text fallback for rows that
        // were written as a non-JSON string so the viewer always has something.
        $logs->getCollection()->transform(function ($log) {
            $raw = $log->getRawOriginal("details");
            $log->setAttribute("details_text", is_string($raw) ? $raw : null);
            return $log;
        });

        return response()->json($logs);
    }

    /**
     * Build the same query the admin newsletter view uses, applying segment +
     * customer + search filters. Always scoped to active subscribers when
     * targeting sends (unsubscribed rows are excluded).
     */
    protected function buildNewsletterQuery(Request $request, bool $activeOnly = false)
    {
        $segment  = $request->input('segment', 'subscribed');
        $customer = $request->input('customer', 'any');
        $search   = trim((string) $request->input('search', ''));

        $query = NewsletterSubscriber::query();

        if ($activeOnly) {
            $query->whereNull('unsubscribed_at');
        } else {
            if ($segment === 'subscribed')   $query->whereNull('unsubscribed_at');
            if ($segment === 'unsubscribed') $query->whereNotNull('unsubscribed_at');
        }

        if ($customer === 'yes') $query->where('is_customer', true);
        if ($customer === 'no')  $query->where('is_customer', false);

        if ($search !== '') {
            $query->where('email', 'like', "%{$search}%");
        }

        return $query;
    }

    protected function getNewsletterSendCount(Request $request): JsonResponse
    {
        $count = $this->buildNewsletterQuery($request, activeOnly: true)->count();
        return response()->json(['count' => $count]);
    }

    protected function sendNewsletterCampaign(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'subject' => 'required|string|max:180',
            'body'    => 'required|string|max:200000',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $subject = trim($request->input('subject'));
        $body    = $request->input('body'); // raw HTML, rendered via {!! !!} in the template

        $subscribers = $this->buildNewsletterQuery($request, activeOnly: true)->get();
        if ($subscribers->isEmpty()) {
            return response()->json(['error' => 'No active subscribers match this filter.'], 422);
        }

        $sent = 0;
        $failed = 0;
        $now = now();

        foreach ($subscribers as $sub) {
            try {
                \Illuminate\Support\Facades\Mail::to($sub->email)
                    ->send(new NewsletterCampaignEmail($subject, $body, $sub->email));
                $sub->last_emailed_at = $now;
                $sub->save();
                $sent++;
            } catch (\Throwable $e) {
                $failed++;
                \Log::warning("Newsletter campaign send failed for {$sub->email}: " . $e->getMessage());
            }
        }

        ActivityLog::create([
            'user_id'    => Auth::id(),
            'action'     => 'newsletter_campaign_sent',
            'details'    => json_encode([
                'subject' => $subject,
                'sent'    => $sent,
                'failed'  => $failed,
                'filter'  => [
                    'segment'  => $request->input('segment'),
                    'customer' => $request->input('customer'),
                    'search'   => $request->input('search'),
                ],
            ]),
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'sent'    => $sent,
            'failed'  => $failed,
        ]);
    }

    protected function setSubscriberStatus(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id'           => 'required|integer|exists:newsletter_subscribers,id',
            'unsubscribed' => 'required|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $sub = NewsletterSubscriber::findOrFail($request->id);
        if ($request->boolean('unsubscribed')) {
            $sub->unsubscribed_at = now();
        } else {
            $sub->unsubscribed_at = null;
            if (!$sub->subscribed_at) $sub->subscribed_at = now();
        }
        $sub->save();

        return response()->json(['success' => true]);
    }

    /**
     * Enforce ownership: HCT can read any provider; an approved SP can only
     * read its own. Returns the provider_id to use or a 403 JsonResponse.
     */
    protected function resolveSpPricingProviderId(Request $request): int|JsonResponse
    {
        $user = Auth::user();
        $requested = (int) $request->input('provider_id');

        if ($user && $user->isHct()) {
            return $requested ?: 0;
        }
        if ($user && $user->isServiceProvider()) {
            $sp = ServiceProvider::where('user_id', $user->id)->first();
            if (!$sp) {
                return response()->json(['error' => 'No provider found'], 404);
            }

            // Same rule as everywhere else - a hidden member still keeps their
            // rate card. And a reason, not a bare "Unauthorized": a pending
            // applicant tapping Rates was told nothing, while every other tab
            // explained itself.
            if (!$sp->canSignIn()) {
                return response()->json(['error' => $this->spStatusMessage($sp)], 403);
            }

            // A rate card is a supplier's. SpController already turns a host or
            // a regional partner away from the page, but the app talks to this
            // endpoint directly - so a regional partner, who sells nothing at
            // all, could still keep one.
            if (!$sp->suppliesServices()) {
                return response()->json([
                    'error' => 'Rates and services are managed by providers offering services.',
                ], 403);
            }

            // SP can only act on its own pricing; ignore any provider_id they send.
            return $sp->id;
        }
        return response()->json(['error' => 'Unauthorized'], 403);
    }

    protected function getSpPricing(Request $request): JsonResponse
    {
        $providerId = $this->resolveSpPricingProviderId($request);
        if ($providerId instanceof JsonResponse) return $providerId;

        // Add-ons come along: they are the rate's own extras, and without them
        // the app could show a rate but never re-edit what hung off it - the
        // editor reopened with an empty extras section and the next save wiped
        // them. The pending copy below is drawn from this same collection, so
        // it arrives loaded too.
        $rows = SpPricing::where("service_provider_id", $providerId)
            ->with("addons")
            ->orderBy("service_type")
            ->get();

        // One row per rate. A change awaiting review is a state of the rate it
        // would replace, not a second rate - returned flat, a provider who had
        // edited one price saw it listed three times, at three prices, with no
        // way to tell which one travellers were being sold.
        // Only a change still under review is one. A rejected staged row was
        // being attached here too, so the app told the provider their change
        // was "with HECO for review" when HCT had already refused it - and the
        // reason, which lives on the staged row, was nowhere they could read.
        $revisions = $rows
            ->filter(fn ($row) => $row->pending_for_id !== null && $row->approval_status === 'pending')
            ->keyBy('pending_for_id');
        $refusals = $rows
            ->filter(fn ($row) => $row->pending_for_id !== null && $row->approval_status === 'rejected')
            ->sortByDesc('id')
            ->keyBy('pending_for_id');

        $rows = $rows
            ->reject(fn ($row) => $row->pending_for_id !== null && $rows->contains('id', $row->pending_for_id))
            ->map(function ($row) use ($revisions, $refusals) {
                // Attached, not merged: the rate still reads as what is being
                // sold today, and the app can say a change is with HECO.
                $row->setAttribute('pending_change', $revisions->get($row->id));
                // And when it was refused, the provider is told so, with why.
                $refused = $refusals->get($row->id);
                $row->setAttribute('rejected_change', $refused);
                $row->setAttribute('rejected_change_reason', $refused?->rejection_reason);

                return $row;
            })
            ->values();

        return response()->json(["rows" => $rows]);
    }

    /** Rates waiting to be announced until the rows saved with them are all in. */
    private ?array $heldAnnouncements = null;

    /**
     * Several rates saved as one: a stay's tiers, each its own row.
     *
     * A homestay with a Cat A double, a Cat B triple and a dormitory bed is
     * three rates. Filled one at a time, the member typed the property's name,
     * place and photos three times; the portal's bulk rows saved each on its
     * own, so a fault in the third left the first two filed and the member
     * guessing which. Here every row goes through saveSpPricing() exactly as a
     * single rate does, inside one transaction: all of them are saved or none
     * are, and the answer names the row that stopped it.
     *
     * What is sent beside `rows` is shared by every row (the property's name,
     * place, notes, add-ons). Photos are uploaded once and every row keeps the
     * same paths.
     */
    protected function saveSpPricingRows(Request $request): JsonResponse
    {
        // The photos are checked here, before any is written to disk. Each row
        // is validated by saveSpPricing, but the files are stored once up
        // front and the rows only carry their paths, so the image and size
        // rules there never saw a file on this path. Same rules as a single
        // stay's.
        $validator = Validator::make($request->all(), [
            'rows'          => 'required|array|min:1|max:30',
            'rows.*'        => 'array',
            'photos'        => 'nullable|array|max:8',
            'photos.*'      => 'image|max:10240',
            'photos_keep'   => 'nullable|array|max:8',
            'photos_keep.*' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $kept =array_values(array_filter((array) $request->input('photos_keep', []), 'is_string'));
        $photos = $this->storeServicePhotos($request);
        $uploaded = $photos === null ? [] : array_values(array_diff($photos, $kept));

        $shared = $request->except(['rows', 'save_sp_pricing_rows', 'photos', 'photos_keep']);
        if ($photos !== null) {
            $shared['photos_keep'] = $photos;
        }

        $this->heldAnnouncements = [];
        $saved = [];
        DB::beginTransaction();
        try {
            foreach (array_values((array) $request->input('rows')) as $i => $row) {
                $sub = Request::create('/ajax', 'POST', array_merge($shared, (array) $row, ['save_sp_pricing' => 1]));
                $sub->setUserResolver(fn () => Auth::user());
                $answer = $this->saveSpPricing($sub);

                if ($answer->getStatusCode() >= 400) {
                    DB::rollBack();
                    foreach ($uploaded as $path) {
                        \App\Services\ImageUploadService::deleteLocal($path);
                    }
                    $this->heldAnnouncements = null;

                    return response()->json([
                        'error' => 'Row ' . ($i + 1) . ': ' . ($answer->getData(true)['error'] ?? 'could not be saved') . ' Nothing was saved.',
                        'row' => $i + 1,
                    ], $answer->getStatusCode());
                }

                $saved[] = $answer->getData(true);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            foreach ($uploaded as $path) {
                \App\Services\ImageUploadService::deleteLocal($path);
            }
            $this->heldAnnouncements = null;
            throw $e;
        }

        $held = $this->heldAnnouncements;
        $this->heldAnnouncements = null;
        foreach ($held as $row) {
            $this->announcePricing($row);
        }

        return response()->json([
            'success' => true,
            'rows'    => array_column($saved, 'row'),
            'pending' => in_array(true, array_column($saved, 'pending'), true),
            'draft'   => in_array(true, array_column($saved, 'draft'), true),
            'missing' => array_values(array_unique(array_merge([], ...array_column($saved, 'missing')))),
        ]);
    }

    protected function saveSpPricing(Request $request): JsonResponse
    {
        // Resolve and enforce ownership. SP can only save against own id.
        $providerId = $this->resolveSpPricingProviderId($request);
        if ($providerId instanceof JsonResponse) return $providerId;
        $request->merge(['provider_id' => $providerId]);

        // If editing an existing row, ensure it belongs to this provider.
        if ($request->filled('id')) {
            $existing = SpPricing::find($request->id);
            if (!$existing || (int) $existing->service_provider_id !== $providerId) {
                return response()->json(['error' => 'Not your pricing row.'], 403);
            }
        }

        // Rates are deliberately NOT capped. The ten-listing limit belongs to
        // experiences alone: a host offering more than ten experiences is a
        // catalogue HCT wants to look at, whereas a supplier legitimately
        // carries a long rate card - a taxi operator with several vehicles and
        // both plains and hill rates passes ten without doing anything unusual.

        // Per-service-type validation. The dynamic modal in the UI only shows
        // the relevant fields for each service_type, but server-side we still
        // enforce the right combination.
        $serviceType = $request->input('service_type');
        // Bounded to what the columns actually hold. Without these a long
        // description or an enormous price reached the driver, and the provider
        // was shown the failing INSERT instead of being told the field is too
        // long. `category` and `description` are written for every service
        // type, so they belong here rather than in one type's list.
        $baseRules = [
            "provider_id"  => "required|exists:service_providers,id",
            "service_type" => "required|in:accommodation,transport,guide,activity,meal,rental,other",
            // decimal(10,2) - eight digits before the point.
            "price"        => "required|numeric|min:0|max:99999999.99",
            "category"     => "nullable|string|max:100",
            "description"  => "nullable|string|max:255",
            "notes"        => "nullable|string|max:5000",
            // These are written for every service type, whatever the form
            // showed, so a bound declared only under `transport` was no bound
            // at all - the same field on a guide row went straight to the
            // driver. A type that cares states its own stricter rule below and
            // that one wins; this is only the floor.
            "unit"              => "nullable|string|max:50",
            "room_category"     => "nullable|string|max:255",
            "comfort_tier"      => "nullable|string|max:80",
            "default_occupancy" => "nullable|string|max:50",
            "meal_plan"         => "nullable|string|max:100",
            "vehicle_type"      => "nullable|string|max:100",
            "specialties"       => "nullable|string|max:2000",
            "total_rooms"       => "nullable|integer|min:1|max:500",
            "vehicle_capacity"  => "nullable|integer|min:1|max:80",
            "driver_allowance"  => "nullable|numeric|min:0|max:99999999.99",
            "distance_km"       => "nullable|numeric|min:0|max:999999.99",
            "min_group"         => "nullable|integer|min:1|max:2000",
            // A range nobody can book. There was no cross-field rule, so a
            // minimum of 50 with a maximum of 5 went live.
            "max_group"         => "nullable|integer|min:1|max:2000|gte:min_group",
            // Optional extras hung off the rate - same shape as an
            // experience's add-ons (see saveExperience). Stated here rather
            // than under one service type because applyRateAddons runs for
            // every type. `addons.*` is declared so a list of bare strings is
            // refused outright: without it, anything that is not an array was
            // skipped one entry at a time, and a caller who sent the wrong
            // shape had their extras quietly deleted and was told it worked.
            "addons"               => "nullable|array|max:20",
            "addons.*"             => "array",
            "addons.*.name"        => "nullable|string|max:150",
            "addons.*.description" => "nullable|string|max:1000",
            "addons.*.price"       => "nullable|numeric|min:0|max:99999999.99",
            "addons.*.price_unit"  => "nullable|string|max:50",
            "addons.*.is_active"   => "nullable|boolean",
        ];

        $rulesByType = [
            'accommodation' => [
                // Each row represents a (comfort_tier × room_category) pair so
                // hotels can have different inventory + price for Cat A Single
                // vs Cat A Double, Cat B Single vs Cat C Single, etc. Both
                // fields required; the UI shows tier first but stores both.
                "comfort_tier"      => "required|string|max:80",
                "room_category"     => "required|string|max:100",
                "total_rooms"       => "required|integer|min:1|max:500",
                "default_occupancy" => "nullable|string|max:50",
                "meal_plan"         => "nullable|string|max:100",
                "unit"              => "nullable|string|max:50",
                // A hotel is a place before it is a rate: where it stands, how
                // many it sleeps, and when it is open.
                "latitude"          => "nullable|numeric|between:-90,90",
                "longitude"         => "nullable|numeric|between:-180,180",
                "guest_capacity"    => "nullable|integer|min:1|max:2000",
                "seasonality_notes" => "nullable|string|max:1000",
                "photos"            => "nullable|array|max:8",
                "photos.*"          => "image|max:10240",
                "photos_keep"       => "nullable|array|max:8",
                // A blank entry is passed over by storeServicePhotos, never
                // stored, so it is not worth refusing the save for.
                "photos_keep.*"     => "nullable|string|max:255",
            ],
            'transport' => [
                // A per-km taxi states the plains rate instead of a flat price,
                // and that rate becomes the row's price below - so the trip
                // cost calculation keeps working off a single field.
                // Every one of these is a decimal(10,2). Stating a type without
                // a ceiling was no bound at all: a figure too big for the
                // column went to the driver and came back as a 500, so the
                // member saw a crash instead of being told the number is out
                // of range. A per-type list replaces the floor set in
                // $baseRules outright, so each rule here has to carry its own.
                "price"             => "required_without:price_per_km_plains|nullable|numeric|min:0|max:99999999.99",
                // A taxi priced per kilometre needs no unit picker - the rate
                // itself says what the unit is.
                "unit"              => "required_without:price_per_km_plains|nullable|string|max:50",
                "vehicle_type"      => "required|string|max:100",
                "ac_available"      => "nullable|boolean",
                "vehicle_count"     => "nullable|integer|min:1|max:500",
                "price_per_km_plains" => "nullable|numeric|min:0|max:99999999.99",
                "price_per_km_hills"  => "nullable|numeric|min:0|max:99999999.99",
                "ac_extra_cost"       => "nullable|numeric|min:0|max:99999999.99",
                "vehicle_capacity"  => "nullable|integer|min:1|max:80",
                "driver_allowance"  => "nullable|numeric|min:0|max:99999999.99",
                // Route distance (km) for per-km pricing (req 3.1): cost = price × distance.
                "distance_km"       => "nullable|numeric|min:0|max:100000",
                // Which vehicle this rate is for, and what it covers.
                "vehicle_make_model"      => "nullable|string|max:120",
                "vehicle_registration_no" => "nullable|string|max:40",
                "vehicle_year"            => "nullable|integer|min:1950|max:" . (date('Y') + 1),
                // New uploads arrive as files; paths the caller wants to keep
                // come back separately so the two never share a key.
                "vehicle_photos"          => "nullable|array|max:8",
                "vehicle_photos.*"        => "image|max:10240",
                "vehicle_photos_keep"     => "nullable|array|max:8",
                "vehicle_photos_keep.*"   => "string|max:255",
            ],
            'guide' => [
                "specialties"       => "nullable|string|max:500",
                "unit"              => "required|string|max:50",
                // `price` is the one-day wage. A multi-day booking where the
                // guide stays the night is a rate of its own, not a multiple.
                "speaks_english"    => "nullable|boolean",
                "languages"         => "nullable|array|max:20",
                "languages.*"       => "string|max:60",
                "wage_multi_day"    => "nullable|numeric|min:0",
                "is_certified"      => "nullable|boolean",
                "has_first_aid"     => "nullable|boolean",
            ],
            'rental' => [
                // `price` is the daily charge; the deposit is held, not earned.
                "rental_item"       => "required|string|max:150",
                "security_deposit"  => "nullable|numeric|min:0",
                "unit"              => "nullable|string|max:50",
            ],
            'activity' => [
                "category"          => "nullable|string|max:100",
                "min_group"         => "nullable|integer|min:1|max:500",
                "max_group"         => "nullable|integer|min:1|max:500|gte:min_group",
                "unit"              => "required|string|max:50",
            ],
            'meal' => [
                // e.g. Breakfast / Lunch / Dinner, priced per person or per meal.
                "category"          => "nullable|string|max:100",
                "meal_plan"         => "nullable|string|max:100",
                "unit"              => "required|string|max:50",
            ],
            'other' => [
                "unit"              => "required|string|max:50",
            ],
        ];

        $rules = array_merge($baseRules, $rulesByType[$serviceType] ?? []);

        // A draft is judged by shape, not by completeness.
        //
        // Every bound stays - a price that is not a number, or a description
        // too long for its column, is wrong whether it is finished or not -
        // and only the demand that a box be filled at all is lifted. Two are
        // not lifted: whose rate this is, and which kind of service, because
        // the second decides what the rest of the boxes even are.
        //
        // Derived from the rules themselves rather than listed again here. A
        // second list would be a second thing to keep in step, and this is
        // exactly where the two would drift.
        if ($request->boolean('as_draft') && ! (Auth::user()?->isHct())) {
            // Three columns cannot be empty whatever the rules say: whose rate
            // it is, what kind of service, and the price. The first two a
            // draft must have anyway - they are what it is. The price it may
            // genuinely not know yet, so an unpriced draft is written as zero
            // and reported as missing by whatARateStillNeeds(), which counts
            // zero as not filled.
            //
            // Zero rather than a nullable column: a draft is invisible to
            // every query that could quote it - HCT's queue names `pending`, a
            // trip and a traveller name `approved` - so the figure is never
            // read by anything, whereas a nullable price would put a null in
            // front of every piece of arithmetic in the pricing engine.
            if (! $request->filled('price')) {
                $request->merge(['price' => 0]);
            }

            foreach ($rules as $field => $rule) {
                if (in_array($field, ['provider_id', 'service_type'], true)) {
                    continue;
                }

                $kept = array_values(array_filter(
                    explode('|', (string) $rule),
                    fn ($one) => ! str_starts_with($one, 'required'),
                ));

                if (! in_array('nullable', $kept, true)) {
                    array_unshift($kept, 'nullable');
                }

                $rules[$field] = implode('|', $kept);
            }
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // Only what the save actually carries.
        //
        // These were written unconditionally while the per-type fields below go
        // through has() - one save, two contracts, and the older half lost data.
        // A form that shows a subset of the fields (the portal's bulk tier
        // editor does exactly that) blanked the description, the notes, the
        // vehicle's make and year; approving the edit then wrote those blanks
        // onto the live rate for good.
        $data = [
            "service_provider_id" => $request->provider_id,
            "service_type"        => $serviceType,
            "price"               => $request->price,
        ];

        $text = function (string $key) use ($request, &$data) {
            if ($request->has($key)) {
                $data[$key] = $request->input($key) ?: null;
            }
        };
        $whole = function (string $key) use ($request, &$data) {
            if ($request->has($key)) {
                $data[$key] = $request->filled($key) ? (int) $request->input($key) : null;
            }
        };
        $decimal = function (string $key) use ($request, &$data) {
            if ($request->has($key)) {
                $data[$key] = $request->filled($key) ? (float) $request->input($key) : null;
            }
        };

        foreach (['category', 'description', 'unit', 'meal_plan', 'vehicle_type', 'notes',
                  'room_category', 'comfort_tier', 'default_occupancy', 'specialties'] as $key) {
            $text($key);
        }
        foreach (['total_rooms', 'vehicle_capacity', 'min_group', 'max_group'] as $key) {
            $whole($key);
        }
        foreach (['driver_allowance', 'distance_km'] as $key) {
            $decimal($key);
        }
        if ($request->has("is_active")) {
            $data["is_active"] = $request->boolean("is_active");
        }

        // Only the fields the chosen service actually asks for are written, so
        // a taxi row never carries a stray deposit and a guide row never a
        // per-kilometre rate.
        $this->applyServiceTypeFields($request, $serviceType, $data);

        if ($serviceType === 'transport') {
            // The vehicle's make, registration and year by the same has() rule
            // as everything above. HCT's rate form never shows them, so
            // writing them unconditionally blanked all three on every admin
            // edit of a taxi.
            $text('vehicle_make_model');
            $text('vehicle_registration_no');
            $whole('vehicle_year');
            // Only overwrite a stated answer - a form that omits the toggles
            // (e.g. the bulk rows) must not silently clear what was set before.
            foreach (['driver_included', 'fuel_tolls_extra'] as $flag) {
                if ($request->has($flag)) {
                    $data[$flag] = $request->boolean($flag);
                }
            }
            $photos = $this->storeVehiclePhotos($request);
            if ($photos !== null) {
                $data["vehicle_photos"] = $photos;
            }
        }

        if ($clash = $this->duplicateRate($request, $providerId, $data)) {
            return $clash;
        }

        // Approval workflow:
        //   - HCT admins save directly approved (no self-review needed).
        //   - SPs submit pending: NEW rows are created as pending+inactive;
        //     EDITS create a SEPARATE pending row pointing at the live one,
        //     leaving the live row untouched until admin approves.
        $user = Auth::user();
        $isAdmin = $user && $user->isHct();

        // A rate the member has not finished.
        //
        // An experience has had Save draft from the start; a rate had nothing,
        // so a supplier who knows the vehicle but not the price yet, or who is
        // halfway through when somebody calls, loses the lot. A draft keeps
        // what there is. It is not sent to HCT, it cannot be quoted on a trip,
        // and the boxes it is missing are asked for when it is submitted.
        //
        // Not offered to HCT's own people: an admin's row is live the moment
        // it is written, and a half-written live rate is the thing drafts
        // exist to prevent.
        $asDraft = $request->boolean('as_draft') && ! $isAdmin;


        if ($request->filled("id")) {
            $existing = SpPricing::findOrFail($request->id);
            // The property this room belonged to before the save, by the name
            // its rooms share: a rename has to find the rooms by the old one.
            $propertyName = $existing->category;

            // A rate that is already live is not drafted. An edit to it goes
            // to review as it always did: taking a published rate back into a
            // half-finished state would quietly withdraw it from every trip
            // being priced.
            if ($existing->approval_status === 'approved') {
                $asDraft = false;
            }

            if ($isAdmin || $existing->approval_status !== 'approved') {
                // Only a LIVE rate needs protecting from an edit. A row that is
                // still pending, or was rejected, is edited where it stands -
                // forking it made a second queue entry for one rate at two
                // prices, and left the original stranded. A rejected row goes
                // back into the queue, which is what fixing a rejection means.
                $row = $existing;
                $row->update($isAdmin ? $data : array_merge($data, [
                    'is_active'       => false,
                    // Their Active switch waits beside the row until approval
                    // applies it; a save that never showed it keeps the last.
                    'requested_active' => $data['is_active'] ?? $existing->requested_active,
                    'approval_status' => $asDraft ? 'draft' : 'pending',
                    // A draft has not been submitted, so it carries no date
                    // for it. Submitting the same row later fills this in.
                    'submitted_at'    => $asDraft ? null : now(),
                    'submitted_by'    => $user->id,
                    'rejection_reason' => null,
                ]));
            } else {
                // Replacing the staged edit is one act: the old one only goes
                // when the new one is safely written. Deleted first and created
                // second, a save that then failed left the provider with
                // neither - their staged change gone and a bare 500 to show
                // for it.
                $row = DB::transaction(function () use ($request, $existing, $data, $user) {
                    // Drop any prior pending edit for this row so the SP doesn't
                    // stack multiple pending changes on the same live row.
                    SpPricing::where('pending_for_id', $existing->id)
                        ->where('approval_status', 'pending')
                        ->delete();
                    // The pending row replaces the live one wholesale once
                    // approved, so it starts as a copy of it. Without this, any
                    // field the submitting form did not show - the hill rate, the
                    // vehicle photos - would be silently dropped on approval.
                    $row = SpPricing::create(array_merge(
                        $this->copyableAttributes($existing),
                        $data,
                        [
                            'is_active'        => false,
                            // Switching a live rate off is part of the edit, so
                            // it lands on approval with the rest of it.
                            'requested_active' => $data['is_active'] ?? $existing->is_active,
                            'approval_status'  => 'pending',
                            'pending_for_id'   => $existing->id,
                            'submitted_at'     => now(),
                            'submitted_by'     => $user->id,
                        ],
                    ));
                    // The pending row is a whole copy of the live one, extras
                    // included - otherwise approving an edit that never mentioned
                    // add-ons would wipe them off the live rate.
                    if (! $request->has('addons')) {
                        $this->replaceRateAddons($row, $existing);
                    }

                    return $row;
                });
            }
        } else {
            if ($isAdmin) {
                $row = SpPricing::create($data);
            } else {
                $row = SpPricing::create(array_merge($data, [
                    'is_active'        => false,
                    'requested_active' => $data['is_active'] ?? true,
                    'approval_status'  => $asDraft ? 'draft' : 'pending',
                    'submitted_at'     => $asDraft ? null : now(),
                    'submitted_by'     => $user->id,
                ]));
            }
        }
        $this->applyRateAddons($request, $row);

        if (isset($propertyName) && $row->service_type === 'accommodation') {
            $this->shareProperty($request, $row, $existing, $propertyName, $isAdmin, $user);

            // A stay's name went live above; if that was the whole edit, there
            // is nothing left for anyone to review.
            $live = $row->pending_for_id ? SpPricing::find($row->pending_for_id) : null;
            if ($live && $this->sameOffer($row, $live)) {
                $row->addons()->delete();
                $row->delete();
                $row = $live->fresh();
            }
        }

        // An admin's own row is live the moment it is written, so there is
        // nothing to tell anyone. A member's is not: it waits on a review, and
        // a rate that is not approved is a service that cannot be quoted.
        if ($row->approval_status === 'pending') {
            $this->announcePricing($row);
        }

        return response()->json([
            "success" => true,
            "row" => $row->load('addons'),
            "pending" => $row->approval_status === 'pending',
            // So the screen can say which of the two just happened, and what
            // is still missing before this one can be sent.
            "draft" => $row->approval_status === 'draft',
            "missing" => $row->approval_status === 'draft'
                ? $this->whatARateStillNeeds($row)
                : [],
        ]);
    }

    /**
     * Carry a stay's property details from the room just saved to the other
     * rooms of the same property.
     *
     * A hotel or homestay is one place with several rooms, and each room is
     * its own rate holding a copy of the property's name, place, season,
     * photos and extras. Edited one room at a time, the copies drifted apart:
     * a new photo on the Double never reached the Triple. Only what the save
     * actually sent is carried, and each sibling takes it the way any edit
     * would: an admin's lands at once, a member's lands in place on a room
     * not yet live and goes to review for a live one.
     */
    protected function shareProperty(Request $request, SpPricing $row, SpPricing $existing, string $propertyName, bool $isAdmin, $user): void
    {
        $changes = $row->only(array_values(array_filter(
            ['latitude', 'longitude', 'seasonality_notes'],
            fn ($field) => $request->has($field),
        )));
        if ($request->has('photos_keep') || $request->hasFile('photos')) {
            $changes['photos'] = $row->photos;
        }
        $addons = $request->has('addons');
        $rename = $request->has('category') && $row->category !== $propertyName ? $row->category : null;
        if (! $changes && ! $addons && $rename === null) {
            return;
        }

        // The property's name is the member's to change without review, so it
        // lands on every room at once, the live ones included. The room just
        // saved is one of them: its edit may still be waiting, its name is not.
        if ($rename !== null && $row->pending_for_id) {
            SpPricing::find($row->pending_for_id)?->update(['category' => $rename]);
        }

        // The room's own family (its live row and its staged edit) is the one
        // just saved, never a sibling of itself.
        $own = array_filter([$row->id, $row->pending_for_id, $existing->id]);
        $families = SpPricing::where('service_provider_id', $row->service_provider_id)
            ->where('service_type', 'accommodation')
            ->whereNotIn('id', $own)
            ->where(fn ($q) => $q->whereNull('pending_for_id')->orWhereNotIn('pending_for_id', $own))
            ->get()
            ->groupBy(fn ($r) => $r->pending_for_id ?: $r->id)
            ->filter(fn ($rooms) => $rooms->contains('category', $propertyName));

        foreach ($families as $rooms) {
            if ($rename !== null) {
                foreach ($rooms as $room) {
                    $room->update(['category' => $rename]);
                }
            }
            if (! $changes && ! $addons) {
                continue;
            }

            $staged = $rooms->first(fn ($r) => $r->approval_status !== 'approved');

            if ($isAdmin || $staged) {
                foreach ($isAdmin ? $rooms : [$staged] as $room) {
                    $room->update($changes);
                    if ($addons) {
                        $this->replaceRateAddons($room, $row);
                    }
                }
                continue;
            }

            // A live room changes through review, like any edit to it. Not
            // while the room saved is only a draft: nothing has been sent yet,
            // and sending it carries the details here again.
            if ($row->approval_status === 'draft') {
                continue;
            }
            $live = $rooms->first();
            $copy = SpPricing::create(array_merge($this->copyableAttributes($live), $changes, [
                'is_active'        => false,
                'requested_active' => $live->is_active,
                'approval_status'  => 'pending',
                'pending_for_id'   => $live->id,
                'submitted_at'     => now(),
                'submitted_by'     => $user->id,
            ]));
            $this->replaceRateAddons($copy, $addons ? $row : $live);
            // The forms send every box on every save, so a save that changed
            // only the name would otherwise queue a review of nothing.
            if ($this->sameOffer($copy, $live)) {
                $copy->addons()->delete();
                $copy->delete();
                continue;
            }
            $this->announcePricing($copy);
        }
    }

    /**
     * Whether a staged edit would change nothing on the live rate it is for:
     * the same offer column for column, the same extras and the same switch.
     */
    protected function sameOffer(SpPricing $edit, SpPricing $live): bool
    {
        $edit->refresh();
        $live->refresh();
        $extras = fn (SpPricing $r) => $r->addons()->orderBy('sort_order')->get()
            ->map(fn ($a) => [$a->name, $a->description, $a->price === null ? null : (float) $a->price, $a->price_unit, (bool) $a->is_active])
            ->all();

        return $this->copyableAttributes($edit) == $this->copyableAttributes($live)
            && $extras($edit) === $extras($live)
            && (bool) ($edit->requested_active ?? $live->is_active) === (bool) $live->is_active;
    }

    /**
     * The boxes a draft rate must have before it can be sent for review.
     *
     * Named the way the form names them, because that is where the member
     * will go to fill them in. Read off the same rules the save enforces, so
     * the list cannot claim something the server does not ask for, or miss
     * something it does.
     *
     * @return array<int, string>
     */
    private function whatARateStillNeeds(SpPricing $row): array
    {
        $labels = [
            'price' => 'Rate', 'unit' => 'Unit', 'vehicle_type' => 'Vehicle type',
            'comfort_tier' => 'Comfort tier', 'room_category' => 'Room category',
            'total_rooms' => 'Total rooms', 'rental_item' => 'Item on rent',
            'category' => 'Name', 'guide_type' => 'Guide type',
        ];

        $needed = match ($row->service_type) {
            'accommodation' => ['comfort_tier', 'room_category', 'total_rooms', 'price'],
            'transport' => ['vehicle_type', 'price', 'unit'],
            'rental' => ['rental_item', 'price', 'unit'],
            'guide', 'activity', 'other' => ['price', 'unit'],
            default => ['price'],
        };

        $missing = [];
        foreach ($needed as $field) {
            $value = $row->{$field} ?? null;

            // A price is cast to decimal, so an unfilled one comes back as
            // "0.00" and not as 0: comparing to the integer missed it, and a
            // draft with no price at all said its price was fine.
            $empty = $value === null || $value === ''
                || (is_numeric($value) && (float) $value === 0.0);

            if ($empty) {
                $missing[] = $labels[$field] ?? $field;
            }
        }

        return $missing;
    }

    /** Tell HCT a rate is waiting on them. */
    private function announcePricing(SpPricing $row): void
    {
        // Several rows saved as one are announced once they are all in.
        if ($this->heldAnnouncements !== null) {
            $this->heldAnnouncements[] = $row;
            return;
        }

        $provider = ServiceProvider::find($row->service_provider_id);
        if (! $provider) {
            return;
        }

        // The same label the approval mail uses, so a rate is called one thing
        // on the way in and on the way out.
        $itemLabel = $row->description
            ?: ($row->category ?: ucfirst(str_replace('_', ' ', (string) $row->service_type)));

        $this->sendMail(
            Setting::getValue('site_email') ?: 'info@heco.eco',
            new AdminNewPricingEmail(
                $row,
                $provider->contact_person ?: ($provider->name ?: 'Partner'),
                $itemLabel,
            ),
            'admin_new_pricing:' . $row->id,
        );
    }

    /**
     * The extras that sit alongside a rate, replaced only when the caller
     * sends them.
     *
     * Same rule as an experience's add-ons: a form that never showed the
     * section leaves what is stored alone rather than blanking it.
     */
    /**
     * Refuse a rate the provider already has, and say which one.
     *
     * Nothing stopped the same offer being filed twice, and a rate card is read
     * as an inventory: two identical rows mean HCT approves the same thing
     * twice and the trip manager is offered one room as though it were two.
     *
     * What counts as "the same" is per service type. A hotel may have any
     * number of accommodation rows - that is the point of the grid - as long as
     * each is a different tier / room / occupancy / board. Two taxis are two
     * taxis when their registrations differ.
     */
    protected function duplicateRate(Request $request, int $providerId, array $data): ?JsonResponse
    {
        $identity = match ($data['service_type'] ?? null) {
            // The property (`category`) is part of what a room is: a partner
            // with two homestays offers a Cat B double in each, and was told
            // the second was a repeat of the first.
            'accommodation' => ['category', 'comfort_tier', 'room_category', 'default_occupancy', 'meal_plan'],
            'transport' => filled($data['vehicle_registration_no'] ?? null)
                ? ['vehicle_registration_no']
                : ['vehicle_type', 'category'],
            'rental' => ['rental_item'],
            default => ['category', 'unit'],
        };

        // Nothing to compare on - a row with no identifying values yet cannot
        // be called a repeat of anything.
        if (! array_filter(array_map(fn ($f) => $data[$f] ?? null, $identity), 'filled')) {
            return null;
        }

        $query = SpPricing::where('service_provider_id', $providerId)
            ->where('service_type', $data['service_type'])
            // A rejected row is not on offer, so it cannot be duplicated.
            ->where('approval_status', '!=', 'rejected');

        foreach ($identity as $field) {
            $value = $data[$field] ?? null;
            $value === null ? $query->whereNull($field) : $query->where($field, $value);
        }

        // Editing a rate is not duplicating it. Nor is the pending copy this
        // save is about to replace, nor - when the row being saved is itself a
        // staged edit - the live rate it stands for. A provider fixing a
        // rejected edit was being told to go and edit the very thing they had
        // open.
        if ($request->filled('id')) {
            $saving = SpPricing::find($request->id);
            $exclude = array_filter([(int) $request->id, $saving?->pending_for_id]);

            $query->whereNotIn('id', $exclude)
                ->where(fn ($q) => $q->whereNull('pending_for_id')
                    ->orWhereNotIn('pending_for_id', $exclude));
        }

        $clash = $query->first();
        if (! $clash) {
            return null;
        }

        $described = collect($identity)
            ->map(fn ($f) => $data[$f] ?? null)
            ->filter()
            ->implode(' · ');

        // "this <type> rate" rather than "a <type> rate": the type is the raw
        // enum, and half of them would take "an".
        return response()->json([
            'error' => "You already have this {$data['service_type']} rate"
                . ($described ? " - {$described}" : '')
                . '. Edit that one instead of adding it again.',
        ], 422);
    }

    protected function applyRateAddons(Request $request, SpPricing $row): void
    {
        if (! $request->has('addons')) {
            return;
        }

        $row->addons()->delete();
        $seen = [];
        foreach ((array) $request->input('addons', []) as $idx => $addon) {
            // A blank entry is how a form spells an empty list.
            if (! is_array($addon)) {
                continue;
            }
            $name = trim((string) ($addon['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            // One name, one extra. Two "Extra bed" rows are indistinguishable to
            // anyone reading them, and the approval screen matches an edit's
            // add-ons against the live ones BY NAME - so a repeat made the
            // added/changed/removed marks meaningless. The first wins, as a
            // repeated price slab already does.
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $row->addons()->create([
                'name' => $name,
                'description' => $addon['description'] ?? null,
                'price' => ($addon['price'] ?? '') === '' ? null : $addon['price'],
                'price_unit' => $addon['price_unit'] ?? null,
                'is_active' => filter_var($addon['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'sort_order' => $idx,
            ]);
        }
    }

    /**
     * Make one rate's add-ons read exactly like another's.
     *
     * The extras are child rows, so neither `update()` nor copyableAttributes
     * can carry them - they have to be re-created on the far side.
     */
    protected function replaceRateAddons(SpPricing $target, SpPricing $source): void
    {
        $target->addons()->delete();
        foreach ($source->addons()->get() as $addon) {
            $target->addons()->create(
                $addon->only(['name', 'description', 'price', 'price_unit', 'is_active', 'sort_order'])
            );
        }
    }

    /**
     * What carries over from a live rate row to the pending edit of it.
     *
     * Identity, timestamps and the approval trail belong to the row that holds
     * them and must not be copied; everything else is the offer itself.
     */
    protected function copyableAttributes(SpPricing $row): array
    {
        return collect($row->getAttributes())
            ->except([
                'id', 'created_at', 'updated_at',
                'approval_status', 'pending_for_id',
                'submitted_at', 'submitted_by',
                'approved_at', 'approved_by', 'rejection_reason',
                // Whether a rate is switched on is decided where it lands:
                // approvePricing applies the member's requested_active.
                'is_active', 'requested_active',
            ])
            // getAttributes() hands back what is stored, so a JSON column
            // arrives as its encoded text - and writing that text back through
            // a column the model casts to `array` encoded it a second time.
            // The photos, the vehicle photos and a guide's languages came out
            // of an approval as a string containing a quoted list, so the app
            // and the admin queue had nothing to iterate over.
            ->map(fn ($value, $key) => $row->hasCast($key, ['array', 'json', 'collection', 'object'])
                ? $row->getAttribute($key)
                : $value)
            ->all();
    }

    /**
     * The per-service fields from the client's data-collection document.
     *
     * A field is written only when the request mentions it, so a form that
     * never showed a section - the bulk-add rows, or the app's shorter
     * editor - leaves what was already stored alone instead of blanking it.
     */
    protected function applyServiceTypeFields(Request $request, string $serviceType, array &$data): void
    {
        $numeric = function (string $key) use ($request, &$data) {
            if ($request->has($key)) {
                $data[$key] = $request->filled($key) ? (float) $request->input($key) : null;
            }
        };
        $integer = function (string $key) use ($request, &$data) {
            if ($request->has($key)) {
                $data[$key] = $request->filled($key) ? (int) $request->input($key) : null;
            }
        };
        $flag = function (string $key) use ($request, &$data) {
            if ($request->has($key)) {
                $data[$key] = $request->boolean($key);
            }
        };
        $text = function (string $key) use ($request, &$data) {
            if ($request->has($key)) {
                $data[$key] = $request->input($key) ?: null;
            }
        };

        switch ($serviceType) {
            case 'transport':
                $flag('ac_available');
                $integer('vehicle_count');
                $numeric('price_per_km_plains');
                $numeric('price_per_km_hills');
                $numeric('ac_extra_cost');

                // The trip cost calculation reads one price and one unit, so a
                // taxi quoted per kilometre answers with its plains rate. The
                // hill rate stays alongside for a route that needs it.
                if (!$request->filled('price') && $request->filled('price_per_km_plains')) {
                    $data['price'] = (float) $request->input('price_per_km_plains');
                    $data['unit'] = $data['unit'] ?: 'per km';
                }
                break;

            case 'guide':
                $flag('speaks_english');
                $numeric('wage_multi_day');
                $flag('is_certified');
                $flag('has_first_aid');
                if ($request->has('languages')) {
                    $languages = array_values(array_filter(
                        array_map('trim', (array) $request->input('languages', [])),
                        fn ($l) => $l !== ''
                    ));
                    $data['languages'] = $languages ?: null;
                }
                break;

            case 'rental':
                $text('rental_item');
                $numeric('security_deposit');
                break;

            case 'accommodation':
                $numeric('latitude');
                $numeric('longitude');
                $integer('guest_capacity');
                $text('seasonality_notes');
                $photos = $this->storeServicePhotos($request);
                if ($photos !== null) {
                    $data['photos'] = $photos;
                }
                break;
        }
    }

    /**
     * Photos for a transport rate: the paths the caller kept, plus anything
     * newly uploaded. Returns null when the request said nothing about photos
     * at all, so the stored column is left alone rather than blanked.
     */
    protected function storeVehiclePhotos(Request $request): ?array
    {
        $keep = $request->input('vehicle_photos_keep');
        $files = array_filter((array) $request->file('vehicle_photos', []));

        if ($keep === null && !$files) {
            return null;
        }

        $paths = array_values(array_filter((array) $keep, 'is_string'));
        foreach ($files as $file) {
            $stored = \App\Services\ImageUploadService::storeUploadedImage($file, 'vehicles', 1200);
            if ($stored) {
                $paths[] = $stored;
            }
        }

        return $paths;
    }

    /**
     * The same contract as storeVehiclePhotos, for the property photos a
     * standard accommodation carries. Null means "the request said nothing",
     * which is different from "the provider removed them all".
     */
    protected function storeServicePhotos(Request $request): ?array
    {
        $files = array_filter((array) $request->file('photos', []));

        // Present is what counts, not filled. A form that removed every photo
        // sends the key blank, since a post cannot carry an empty list; read
        // as "said nothing", the last photo could never be taken off.
        if (! $request->has('photos_keep') && ! $files) {
            return null;
        }

        // A blank marker is not a path, and must never be stored as one.
        $paths = array_values(array_filter(
            (array) $request->input('photos_keep'),
            fn ($path) => is_string($path) && $path !== '',
        ));
        foreach ($files as $file) {
            $stored = \App\Services\ImageUploadService::storeUploadedImage($file, 'services', 1200);
            if ($stored) {
                $paths[] = $stored;
            }
        }

        return $paths;
    }

    /**
     * HCT admin: list every pending pricing row across all providers, with
     * the live row it would replace (for edits) so the admin sees the diff.
     */
    protected function getPendingPricing(Request $request): JsonResponse
    {
        if (!Auth::user() || !Auth::user()->isHct()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        // Both sides carry their extras: the queue shows an add-on that was
        // added, changed or dropped, and it can only do that if it holds the
        // submitted list and the live one it would replace.
        $rows = SpPricing::pending()
            ->with(['serviceProvider:id,name,provider_types', 'pendingFor', 'pendingFor.addons', 'addons', 'submitter:id,full_name,email'])
            ->orderBy('submitted_at', 'desc')
            ->paginate(config('pagination.admin_per_page', 20));
        return response()->json([
            'rows' => $rows->items(),
            'pagination' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
                'per_page' => $rows->perPage(),
            ],
        ]);
    }

    /**
     * HCT admin: approve a pending pricing row.
     *   - NEW row (pending_for_id null): flip status → approved + activate.
     *   - EDIT row: squash submitted fields into the live row, then delete
     *     the pending row. The live row's id (and any sp_room_bookings
     *     pointing at it) stays intact.
     */
    protected function approvePricing(Request $request): JsonResponse
    {
        if (!Auth::user() || !Auth::user()->isHct()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $pending = SpPricing::with(['serviceProvider.user', 'submitter'])->pending()->findOrFail($request->id);

        if ($pending->pending_for_id) {
            $target = SpPricing::find($pending->pending_for_id);
            $oldPrice = $target?->price;
            if ($target) {
                // The whole offer, not a list of eighteen columns.
                //
                // The pending row is already a complete copy of the live one
                // with the member's changes on top (see copyableAttributes in
                // saveSpPricing), so everything on it is meant to land. Naming
                // the columns by hand dropped twenty-four of them - the per-km
                // rates, the vehicle, the languages, the deposit, the photos -
                // and then deleted the pending row, so a rate the provider had
                // been told was approved silently kept its old numbers with no
                // copy of what they actually submitted.
                $target->update($this->copyableAttributes($pending) + [
                    // The Active switch as the member left it on the edit.
                    // Never copied, a live rate could not be switched off.
                    'is_active'   => $pending->requested_active ?? $target->is_active,
                    'approved_at' => now(),
                    'approved_by' => Auth::id(),
                ]);
                // The extras land too. They are child rows, so the column copy
                // above cannot carry them - approving an edit left the live
                // rate holding its old add-ons and then deleted the submitted
                // ones along with the pending row, which is the same silent
                // loss the column list used to cause. The pending row always
                // holds the complete intended list (saveSpPricing copies the
                // live extras onto it when the form never mentioned them), so
                // replacing wholesale is what "approve this" means.
                $this->replaceRateAddons($target, $pending);
            }
            // Notify the provider their price change is approved (old → new).
            $this->notifyPricingApproved($pending, $oldPrice);
            $pending->delete();
            return response()->json(['success' => true, 'mode' => 'edit_merged', 'row_id' => $target?->id]);
        }

        // New row → activate in place.
        $pending->update([
            'approval_status' => 'approved',
            // On only if the member asked for it on. Approval used to switch
            // every new rate on, whatever their Active switch said.
            'is_active'       => $pending->requested_active ?? true,
            'requested_active' => null,
            'approved_at'     => now(),
            'approved_by'     => Auth::id(),
        ]);
        $this->notifyPricingApproved($pending, null);
        return response()->json(['success' => true, 'mode' => 'created', 'row_id' => $pending->id]);
    }

    /**
     * Email the service provider that their pricing change is approved and live.
     * Fails silently (logged) so approval never breaks on a mail hiccup.
     */
    protected function notifyPricingApproved(SpPricing $pending, $oldPrice = null): void
    {
        $provider = $pending->serviceProvider;
        if (!$provider) {
            return;
        }
        $to = $provider->email ?: (optional($provider->user)->email ?: optional($pending->submitter)->email);
        if (!$to) {
            return;
        }

        $name = $provider->contact_person ?: ($provider->name ?: 'Partner');
        $itemLabel = $pending->description
            ?: ($pending->category ?: ucfirst(str_replace('_', ' ', (string) $pending->service_type)));
        // Only show "old → new" when the price actually changed (true price edits).
        $oldFmt = ($oldPrice !== null && (float) $oldPrice !== (float) $pending->price)
            ? number_format((float) $oldPrice, 2)
            : null;

        $this->sendMail(
            $to,
            new PricingApprovedEmail(
                $name,
                $itemLabel,
                number_format((float) $pending->price, 2),
                $pending->unit ?: null,
                $oldFmt
            ),
            'pricing_approved:' . $pending->id
        );
    }

    /**
     * HCT admin: reject a pending pricing row with a reason.
     *
     * Only the pending row is touched. The live rate it was staged against -
     * its columns and its add-ons alike - is left exactly as travellers are
     * being sold it, which is the whole point of staging the edit separately.
     */
    protected function rejectPricing(Request $request): JsonResponse
    {
        if (!Auth::user() || !Auth::user()->isHct()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $request->validate(['id' => 'required|integer', 'reason' => 'nullable|string|max:500']);
        $pending = SpPricing::pending()->findOrFail($request->id);
        $pending->update([
            'approval_status'   => 'rejected',
            'is_active'         => false,
            'approved_at'       => now(),
            'approved_by'       => Auth::id(),
            'rejection_reason'  => $request->input('reason'),
        ]);
        return response()->json(['success' => true]);
    }

    protected function deleteSpPricing(Request $request): JsonResponse
    {
        // Resolve owning provider; SPs can only delete their own rows.
        $providerId = $this->resolveSpPricingProviderId($request);
        if ($providerId instanceof JsonResponse) return $providerId;

        $ids = $request->input("ids");
        if (is_array($ids) && count($ids)) {
            $ids = array_values($ids);
        } elseif ($request->filled("id")) {
            $ids = [$request->id];
        } else {
            return response()->json(["error" => "Nothing to delete"], 422);
        }

        // Say what actually happened. The scope kept another provider's rows
        // safe, but nothing checked whether anything was hit, so deleting a
        // stranger's rate - or an id that never existed - answered "success"
        // and the app struck the row off its list for a delete that did not
        // occur. Saving against a row you do not own already answers 403.
        $rows = SpPricing::whereIn("id", $ids)
            ->where("service_provider_id", $providerId)
            ->get();

        if ($rows->isEmpty()) {
            return response()->json([
                'error' => count($ids) === 1
                    ? 'That rate is not on your rate card.'
                    : 'None of those rates are on your rate card.',
            ], 404);
        }

        // A staged edit of a rate goes with it. nullOnDelete would otherwise
        // leave it behind as a parentless row the provider cannot see but
        // which still blocks re-creating the rate.
        DB::transaction(function () use ($rows) {
            $ids = $rows->pluck('id');
            SpPricing::whereIn('pending_for_id', $ids)->delete();
            SpPricing::whereIn('id', $ids)->delete();
        });
        // A query delete passes no model events, so the provider's offerings,
        // read off the rate card, are brought up to date here.
        ServiceProvider::find($providerId)?->syncOfferings();

        return response()->json(["success" => true, "deleted" => $rows->count()]);
    }

    protected function getSupportRequests(Request $request): JsonResponse
    {
        $query = SupportRequest::with(["user", "trip"]);
        if ($request->boolean("unresolved_only", true)) {
            $query->where("is_resolved", false);
        }
        $requests = $query->orderBy("created_at", "desc")->paginate(20);
        return response()->json($requests);
    }

    protected function resolveSupportRequest(Request $request): JsonResponse
    {
        $sr = SupportRequest::findOrFail($request->id);
        $sr->update(["is_resolved" => true, "resolved_by" => Auth::id()]);
        return response()->json(["success" => true]);
    }

    protected function chatWithAiHct(Request $request): JsonResponse
    {
        set_time_limit(120);

        $user = Auth::user();
        $trip = Trip::findOrFail($request->trip_id);

        AiConversation::create([
            "trip_id" => $trip->id,
            "user_id" => $user->id,
            "role" => "user",
            "content" => $request->message,
            "context_type" => "hct_chat",
        ]);

        $history = AiConversation::where("trip_id", $trip->id)
            ->where("context_type", "hct_chat")
            ->orderByDesc("created_at")
            ->limit(20)
            ->get()
            ->reverse()
            ->values()
            ->map(fn($m) => ["role" => $m->role, "content" => $m->content])
            ->toArray();

        // Slim trip summary - avoid $trip->toJson() with deep relations (was ~20k chars per call).
        $trip->load([
            'selectedExperiences:id,trip_id,experience_id,sort_order',
            'selectedExperiences.experience:id,name,type,region_id,duration_type,duration_days,difficulty_level,base_cost_per_person',
            'selectedExperiences.experience.region:id,name',
            'tripRegions.region:id,name',
            'user:id,full_name,email',
        ]);

        $tripSummary = [
            'trip_id' => $trip->trip_id,
            'status' => $trip->status,
            'stage' => $trip->stage,
            'adults' => $trip->adults,
            'children' => $trip->children,
            'infants' => $trip->infants,
            'start_date' => optional($trip->start_date)->toDateString(),
            'end_date' => optional($trip->end_date)->toDateString(),
            'start_location' => $trip->start_location,
            'end_location' => $trip->end_location,
            'anchor_point' => $trip->anchor_point,
            'pickup_preference' => $trip->pickup_preference,
            'accommodation_comfort' => $trip->accommodation_comfort,
            'vehicle_comfort' => $trip->vehicle_comfort,
            'guide_preference' => $trip->guide_preference,
            'total_days' => $trip->tripDays()->count(),
            'traveller' => [
                'name' => $trip->user->full_name ?? null,
                'email' => $trip->user->email ?? null,
            ],
            'regions' => $trip->tripRegions->pluck('region.name')->filter()->values(),
            'selected_experiences' => $trip->selectedExperiences->map(fn($se) => [
                'id' => $se->experience->id ?? null,
                'name' => $se->experience->name ?? null,
                'type' => $se->experience->type ?? null,
                'region' => $se->experience->region->name ?? null,
                'duration' => ($se->experience->duration_type ?? '') === 'multi_day'
                    ? ($se->experience->duration_days ?? 1) . 'd'
                    : '1d',
                'difficulty' => $se->experience->difficulty_level ?? null,
                'base_cost' => $se->experience->base_cost_per_person ?? null,
            ])->values(),
        ];

        $promptBuilder = app(PromptBuilderService::class);
        $promptData = $promptBuilder->build("hct_chat", [
            "trip_json" => json_encode($tripSummary),
        ]);

        $messages = [];

        if ($promptData) {
            $messages[] = ["role" => "system", "content" => $promptData["system_prompt"]];
        } else {
            $messages[] = ["role" => "system", "content" => "You are an AI assistant for the HCT (HECO Core Team) operations team. Help with trip planning, itinerary optimization, and operational decisions. Provide structured suggestions in JSON when asked about itinerary modifications."];
        }
        $messages = array_merge($messages, $history);

        $aiResponse = $this->callAi($messages, [
            "temperature" => $promptData["temperature"] ?? 0.7,
            "max_tokens" => $promptData["max_tokens"] ?? 1500,
        ]);
        $responseText = $aiResponse["content"] ?? "AI is currently unavailable. Please try again.";

        AiConversation::create([
            "trip_id" => $trip->id,
            "user_id" => $user->id,
            "role" => "assistant",
            "content" => $responseText,
            "context_type" => "hct_chat",
        ]);

        return response()->json(["success" => true, "response" => $responseText]);
    }

    /**
     * What travellers still owe, for the Dashboard (HECO's feedback, 2026-10-28).
     *
     * A trip with a price and nothing paid yet is waiting for its first
     * payment. Once part is paid it leaves the list, and comes back a set
     * number of days before the trip starts (the setting
     * payment_reminder_days_before_trip), so the balance is chased at the
     * right time. Paid in full, it is gone. A trip still being built out of
     * the traveller's sight, cancelled or closed is no one's to chase, and
     * neither is one that never got its first payment and whose dates passed.
     */
    protected function getPendingPayments(Request $request): JsonResponse
    {
        $days = max(0, (int) Setting::getValue('payment_reminder_days_before_trip', 10));
        $today = now()->startOfDay();

        // Completed too: a trip that has run with its balance unpaid is the
        // one most in need of chasing, and it cannot close until it is paid.
        $trips = Trip::with('user')
            ->whereIn('status', ['not_confirmed', 'confirmed', 'running', 'completed'])
            ->where('stage', 'open')
            ->where('itinerary_hidden', false)
            ->where('final_price', '>', 0)
            ->withSum(['travellerPayments as paid' => fn ($q) => $q->where('payment_status', 'paid')], 'amount')
            ->get();

        $items = [];
        foreach ($trips as $trip) {
            $paid = (float) $trip->paid;
            $balance = round((float) $trip->final_price - $paid, 2);
            if ($balance <= 0.5) {
                continue;
            }
            $start = $trip->start_date?->copy()->startOfDay();

            if ($paid <= 0 && $trip->status === 'not_confirmed') {
                // Never taken up: once its dates have passed it is a lapsed
                // quote, not money owed.
                if ($start && $start->lt($today)) {
                    continue;
                }
                $why = 'Waiting for the first payment';
            } else {
                // Part paid: back on the list from N days before the start. With
                // no start date there is no "before", so it stays on the list.
                if ($start && $start->copy()->subDays($days)->gt($today)) {
                    continue;
                }
                $left = $start ? (int) $today->diffInDays($start, false) : null;
                $why = $left === null ? 'Balance due' : ($trip->status === 'completed' ? 'Balance due; the trip has ended' : null);
                $why = $why ?? ($left > 0 ? "Balance due; the trip starts in {$left} day" . ($left === 1 ? '' : 's')
                    : ($left === 0 ? 'Balance due; the trip starts today' : 'Balance due; the trip is under way'));
            }

            $items[] = [
                'id' => $trip->id,
                'trip_id' => $trip->trip_id,
                'trip_name' => $trip->trip_name,
                'traveller' => $trip->user?->full_name ?: $trip->user?->email,
                'start_date' => $trip->start_date?->toDateString(),
                'status' => $trip->status,
                'final_price' => (float) $trip->final_price,
                'paid' => $paid,
                'balance' => $balance,
                'why' => $why,
            ];
        }
        usort($items, fn ($a, $b) => strcmp($a['start_date'] ?? '9999', $b['start_date'] ?? '9999'));

        // The other way: what HECO still owes its providers, as its own list
        // (answers, 2026-11-12, Q3), every open bill linked to its trip. A bill
        // on a cancelled trip stays, marked, as it does on the Payments page:
        // what is left on it is a cancellation charge somebody has to settle.
        $toPay = SpPayment::with(['trip:id,trip_id,trip_name,start_date,status', 'serviceProvider:id,name'])
            ->where('balance', '>', 0.5)
            ->whereHas('trip')
            ->get()
            ->map(fn (SpPayment $bill) => [
                'id' => $bill->id,
                'trip_row_id' => $bill->trip->id,
                'trip_id' => $bill->trip->trip_id,
                'provider' => $bill->serviceProvider?->name ?: '-',
                'service_type' => $bill->service_type,
                'start_date' => $bill->trip->start_date?->toDateString(),
                'trip_cancelled' => $bill->trip->status === 'cancelled',
                'amount_due' => (float) $bill->amount_due,
                'paid' => (float) $bill->amount_paid,
                'balance' => (float) $bill->balance,
            ])
            ->sortBy(fn ($b) => $b['start_date'] ?? '9999')
            ->values();

        // And what providers owe HECO back: paid more than a cancellation left
        // them charging (HECO, 2026-11-14). Gone once recorded as returned.
        $toReceive = SpPayment::with(['trip:id,trip_id,trip_name,start_date,status', 'serviceProvider:id,name'])
            ->whereRaw('amount_paid - amount_due > 0.5')
            ->whereHas('trip')
            ->get()
            ->map(fn (SpPayment $bill) => [
                'id' => $bill->id,
                'trip_row_id' => $bill->trip->id,
                'trip_id' => $bill->trip->trip_id,
                'provider' => $bill->serviceProvider?->name ?: '-',
                'service_type' => $bill->service_type,
                'trip_cancelled' => $bill->trip->status === 'cancelled',
                'charge' => (float) $bill->amount_due,
                'paid' => (float) $bill->amount_paid,
                'owes_back' => $bill->owesBack(),
            ])
            ->values();

        return response()->json(['items' => $items, 'days_before' => $days, 'to_pay' => $toPay, 'to_receive' => $toReceive]);
    }

    protected function getLeadReminders(Request $request): JsonResponse
    {
        $reminders = app(LeadService::class)->getReminders();
        return response()->json(["reminders" => $reminders]);
    }

    protected function getLeads(Request $request): JsonResponse
    {
        $query = Lead::with(["user", "trip", "assignedHct"]);

        if ($request->filled("stage")) {
            $query->where("stage", $request->stage);
        }
        if ($request->filled("search")) {
            $search = $request->search;
            $query->whereHas("user", fn($q) => $q->where("full_name", "like", "%{$search}%")->orWhere("email", "like", "%{$search}%"));
        }

        $leads = $query->orderBy("enquiry_date", "desc")->paginate(20);
        return response()->json($leads);
    }

    /** What deleting this lead would take with it, for the box that asks. */
    protected function getLeadDeletePreview(Request $request): JsonResponse
    {
        return response()->json(app(LeadService::class)->deletionOf(Lead::findOrFail($request->lead_id)));
    }

    /**
     * Delete a lead with its trips and their payments (HECO's feedback,
     * 2026-12-24). The page sends back the key of what it showed; if a trip or
     * a payment has come or gone since, nothing is deleted.
     */
    protected function deleteLead(Request $request): JsonResponse
    {
        // Asked here as well: this cannot be undone.
        if (! Auth::user()?->isHctAdmin()) {
            return response()->json(['error' => 'Only an administrator can delete a lead.'], 403);
        }
        $lead = Lead::findOrFail($request->lead_id);
        $gone = app(LeadService::class)->deleteWithTrips($lead, (string) $request->key);
        if (! $gone) {
            return response()->json(['error' => 'Something changed on this lead since you opened it. Please check and delete again.'], 409);
        }
        $this->logActivity('lead_deleted', 'Lead', $lead->id, \Illuminate\Support\Arr::except($gone, ['key']));

        return response()->json(['success' => true]);
    }

    protected function updateLead(Request $request): JsonResponse
    {
        $lead = Lead::findOrFail($request->lead_id);
        $data = $request->only(["stage", "assigned_hct_id", "interaction_mode", "reminder_delay_days", "notes"]);

        // Won is the traveller's payment arriving (LeadService::winLeadsFor),
        // never somebody's say-so: HECO asked that no lead show as won before
        // any money has. The two a person may set are follow-up and lost.
        if ($request->filled('stage')) {
            $stage = strtolower(trim((string) $request->stage));
            if ($stage === 'won') {
                return response()->json(["error" => "A lead is won when the traveller's payment is recorded on its trip."], 422);
            }
            if (! in_array($stage, ['follow_up', 'lost'], true)) {
                return response()->json(["error" => "That is not a stage a lead can be put in."], 422);
            }
            if ($stage === 'follow_up' && $lead->stage !== 'follow_up' && $lead->email
                && Lead::whereRaw('LOWER(email) = ?', [strtolower($lead->email)])
                    ->where('stage', 'follow_up')->whereKeyNot($lead->id)->exists()) {
                return response()->json(["error" => "Another open lead already has this email. Follow up on that one."], 422);
            }
            $data['stage'] = $stage;
            $request->merge(['stage' => $stage]);
        } else {
            unset($data['stage']);
        }

        // The enquiry's own details, sent from Lead Details. Once filed they
        // could not be corrected at all: a mistyped email stayed mistyped, and
        // it is the one thing the lead is later won by.
        if ($request->has('full_name')) {
            $details = $request->validate([
                'full_name' => 'required|string|max:150',
                'email' => 'required|email|max:150',
                'mobile' => 'nullable|string|max:30',
                'region_id' => 'nullable|exists:regions,id',
                'adults' => 'nullable|integer|min:1|max:60',
                'children' => 'nullable|integer|min:0|max:60',
                'start_date' => 'nullable|date',
                'end_date' => 'nullable|date|after_or_equal:start_date',
            ], [
                'full_name.required' => 'Give the enquiry a name.',
                'email.required' => 'Give an email. It is what the enquiry is later matched to a traveller by.',
                'end_date.after_or_equal' => 'The trip cannot end before it starts.',
            ]);
            $details['email'] = strtolower(trim($details['email']));

            if ($details['email'] !== strtolower((string) $lead->email)) {
                // A trip already stands on the old address: its traveller's
                // account is that email, and the lead is won when that account
                // pays. Changing it here alone would cut the two apart.
                if ($lead->trip_id) {
                    return response()->json(['error' => "This lead already has a trip, so its email is the traveller's. Change it on the Travelers page."], 422);
                }
                // Two open enquiries for one address are one person waiting
                // for a call twice.
                if (Lead::where('email', $details['email'])->where('stage', 'follow_up')->whereKeyNot($lead->id)->exists()) {
                    return response()->json(['error' => 'Another open lead already has this email.'], 422);
                }
                // The account the lead points at follows the address.
                $details['user_id'] = User::where('email', $details['email'])->where('user_role', 'traveller')->value('id');
            }

            $data += $details;
        }

        // Empty assigned_hct_id from the "Unassigned" option means clear it.
        if (array_key_exists("assigned_hct_id", $data) && ($data["assigned_hct_id"] === "" || $data["assigned_hct_id"] === null)) {
            $data["assigned_hct_id"] = null;
        }

        if (isset($data["interaction_mode"]) && $data["interaction_mode"] !== "") {
            $data["last_interaction_date"] = now();
        } else {
            unset($data["interaction_mode"]);
        }

        $lead->update($data);

        if ($request->stage === "lost") {
            app(LeadService::class)->markLost($lead);
        }

        $this->logActivity('lead_updated', 'Lead', $lead->id, [
            'fields' => array_keys($data), 'stage' => $request->stage,
        ]);
        return response()->json(["success" => true]);
    }

    /**
     * File an enquiry.
     *
     * A lead is remembered data and nothing more: somebody asked about a trip,
     * and somebody at HECO has to ring them back. It opens no account and no
     * trip. Filing one used to open both, which put a journey on the books for
     * a conversation that might come to nothing, and gave HCT a trip to manage
     * before the traveller had agreed to anything.
     *
     * The trip arrives later and by the traveller's own hand: they sign up with
     * the email on the lead, build a journey, and pay for it. The lead is won at
     * that payment, matched by email - see LeadService::winLeadsFor().
     */
    protected function createLead(Request $request): JsonResponse
    {
        $data = $request->validate([
            'full_name' => 'required|string|max:150',
            'email' => 'required|email|max:150',
            'mobile' => 'nullable|string|max:30',
            'region_id' => 'nullable|exists:regions,id',
            'adults' => 'nullable|integer|min:1|max:60',
            'children' => 'nullable|integer|min:0|max:60',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'assigned_hct_id' => 'nullable|exists:users,id',
            'interaction_mode' => 'nullable|in:call,whatsapp,email',
            'enquiry_date' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
        ], [
            'full_name.required' => 'Give the enquiry a name.',
            'email.required' => 'Give an email. It is what the enquiry is later matched to a traveller by.',
        ]);

        $email = strtolower(trim($data['email']));

        // The same person asking twice is one person still waiting for a call,
        // not two. An enquiry already open for this address is updated rather
        // than duplicated; one already won or lost is left alone as a record,
        // and a fresh lead is filed beside it.
        $lead = Lead::where('email', $email)->where('stage', 'follow_up')->first();

        $fields = [
            'full_name' => $data['full_name'],
            'email' => $email,
            'mobile' => $data['mobile'] ?? null,
            'region_id' => $data['region_id'] ?? null,
            'adults' => $data['adults'] ?? null,
            'children' => $data['children'] ?? null,
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            'assigned_hct_id' => $data['assigned_hct_id'] ?? null,
            'interaction_mode' => $data['interaction_mode'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];

        if ($lead) {
            // Do not blank what is already held with boxes left empty this time.
            $lead->update(array_filter($fields, fn ($v) => $v !== null && $v !== ''));
        } else {
            $lead = Lead::create($fields + [
                'stage' => 'follow_up',
                // The enquiry reached HECO before it reached the system, so the
                // date it came in is worth asking for rather than assuming.
                'enquiry_date' => $data['enquiry_date'] ?? now(),
            ]);
        }

        // Only a conversation dates itself. Filing the enquiry is not one.
        if (! empty($data['interaction_mode'])) {
            $lead->update(['last_interaction_date' => now()]);
        }

        // If this person already has a traveller account, say so on the lead so
        // HCT can see the enquiry has somewhere to land. It is not required:
        // the match is by email and works whether the account exists yet or not.
        $existing = User::where('email', $email)->where('user_role', 'traveller')->first();
        if ($existing && ! $lead->user_id) {
            $lead->update(['user_id' => $existing->id]);
        }

        $this->logActivity('lead_created', 'Lead', $lead->id, [
            'email' => $email,
            'by_hand' => true,
        ]);

        return response()->json([
            'success' => true,
            'lead_id' => $lead->id,
            'traveller' => $lead->full_name,
            'has_account' => (bool) $lead->user_id,
        ]);
    }

    /**
     * Start a trip from the admin side.
     *
     * Filing a lead does not open a trip: a lead is an enquiry, and a trip is a
     * journey somebody has agreed to plan. This is the one place on this side
     * where a journey begins, and it opens an empty one - no days, no
     * experiences, no region - because a trip takes all three from what is put
     * on it in the Trip Manager.
     *
     * The traveller is picked from those on file wherever possible. Opening a
     * second account for somebody who already has one would split their trips
     * across two people who cannot see each other.
     */
    protected function createTripForTraveller(Request $request): JsonResponse
    {
        $data = $request->validate([
            'traveller_id' => 'nullable|exists:users,id',
            'full_name' => 'required_without:traveller_id|nullable|string|max:150',
            'email' => 'required_without:traveller_id|nullable|email|max:150',
            'adults' => 'nullable|integer|min:1|max:60',
            'children' => 'nullable|integer|min:0|max:60',
            'start_date' => 'nullable|date',
            'region_id' => 'nullable|exists:regions,id',
            // Started from Lead Details: the trip answers that enquiry and no
            // other, whatever else is on file for the address.
            'lead_id' => 'nullable|exists:leads,id',
            // A second journey for the same traveller, asked for in so many
            // words: HECO plans more than one trip for one person (feedback,
            // 2026-10-28). Without it a lead that has a trip refuses another,
            // which is what keeps a double click from making two.
            'another' => 'nullable|boolean',
        ], [
            'full_name.required_without' => 'Give a name, or pick somebody already on file.',
            'email.required_without' => 'Give an email, or pick somebody already on file.',
        ]);

        if (! empty($data['lead_id']) && empty($data['another'])
            && Lead::whereKey($data['lead_id'])->whereNotNull('trip_id')->exists()) {
            return response()->json(['error' => 'This lead already has a trip.'], 422);
        }

        return DB::transaction(function () use ($data) {
            $traveller = ! empty($data['traveller_id'])
                ? User::where('id', $data['traveller_id'])->where('user_role', 'traveller')->first()
                : null;
            // A lead already tied to a traveller starts every further trip on
            // that same person. Read by email, a lead whose traveller had
            // changed their address on the Travelers page opened a second
            // account and moved the lead onto it.
            if (! $traveller && ! empty($data['lead_id'])) {
                $leadUserId = Lead::whereKey($data['lead_id'])->value('user_id');
                $traveller = $leadUserId
                    ? User::where('id', $leadUserId)->where('user_role', 'traveller')->first()
                    : null;
            }

            if (! $traveller && ! empty($data['email'])) {
                $email = strtolower(trim($data['email']));
                $traveller = User::where('email', $email)->where('user_role', 'traveller')->first();

                if (! $traveller) {
                    $traveller = User::create([
                        'full_name' => $data['full_name'] ?? null,
                        'email' => $email,
                        // They did not choose this and are never told it.
                        // Signing in is done through the emailed reset code,
                        // like any traveller who has forgotten theirs.
                        'password' => Str::random(32),
                        'auth_type' => 'email',
                        'user_role' => 'traveller',
                    ]);
                }
            }

            if (! $traveller) {
                return response()->json(['error' => 'Pick a traveller, or give a name and email.'], 422);
            }

            $trip = Trip::create([
                'trip_id' => Trip::generateTripId(),
                'user_id' => $traveller->id,
                'trip_name' => $traveller->full_name . "'s trip",
                'status' => 'not_confirmed',
                'stage' => 'open',
                // Built by HECO, so kept from the traveller until the team
                // shows it: "build and revise an itinerary privately".
                'itinerary_hidden' => true,
                'adults' => $data['adults'] ?? 2,
                'children' => $data['children'] ?? 0,
                'start_date' => $data['start_date'] ?? null,
            ]);

            // If this person has an enquiry still waiting for a call, the trip
            // is the answer to it. Tie the two together so the leads page stops
            // showing a loose note with no journey against it. The enquiry is
            // not won here: it is won when they pay.
            $lead = ! empty($data['lead_id'])
                ? Lead::find($data['lead_id'])
                : Lead::where('stage', 'follow_up')
                    ->whereNull('trip_id')
                    ->whereRaw('LOWER(email) = ?', [strtolower($traveller->email)])
                    ->first();
            // The lead stays with its first trip; a further one is the same
            // person's and is found through them. Any payment on any of them
            // wins the enquiry, matched by email.
            if ($lead) {
                $lead->update(['trip_id' => $lead->trip_id ?: $trip->id, 'user_id' => $traveller->id]);
            }

            // The trip opens with no experience to take a region from, so it
            // takes the one HCT picked, or else the one the enquiry named.
            $regionId = ($data['region_id'] ?? null) ?: $lead?->region_id;
            if ($regionId) {
                TripRegion::create([
                    'trip_id' => $trip->id,
                    'region_id' => $regionId,
                    'added_by' => TripRegion::ADDED_BY_HCT,
                ]);
            }

            $this->logActivity('trip_created', 'Trip', $trip->id, [
                'traveller' => $traveller->email,
                'from_lead' => $lead?->id,
                'by_hand' => true,
            ]);

            return response()->json([
                'success' => true,
                'trip_row_id' => $trip->id,
                'trip_id' => $trip->trip_id,
                'linked_lead' => $lead?->id,
            ]);
        });
    }

    protected function getLeadHistory(Request $request): JsonResponse
    {
        $lead = Lead::with(["user", "trip.travellerPayments", "assignedHct"])->findOrFail($request->lead_id);
        $conversations = AiConversation::where("trip_id", $lead->trip_id)->orderBy("created_at")->get();
        return response()->json([
            "lead" => $lead,
            "conversations" => $conversations,
            // Ready to put in the form. The name is read the way the list
            // reads it (an older lead keeps it on the account), and the trip
            // dates as plain days: serialised, a date-only column arrives as
            // a UTC midnight stamp.
            "shown" => [
                "name" => $lead->travellerName(),
                "email" => $lead->travellerEmail(),
                // Every journey this person has, not only the lead's first: a
                // traveller can have several.
                "trips" => $lead->user_id
                    ? Trip::where('user_id', $lead->user_id)->orderBy('id')->get(['id', 'trip_id', 'trip_name', 'status'])->toArray()
                    : [],
                "start_date" => $lead->start_date?->format('Y-m-d'),
                "end_date" => $lead->end_date?->format('Y-m-d'),
            ],
        ]);
    }

    protected function getUpcomingTrips(Request $request): JsonResponse
    {
        $query = Trip::with(["user", "regions"]);

        // Status filter - blank / "all" means no filter.
        $status = $request->get("status", "");
        if (!empty($status) && $status !== "all") {
            $allowed = ['not_confirmed', 'confirmed', 'running', 'completed', 'cancelled'];
            if (in_array($status, $allowed, true)) {
                $query->where("status", $status);
            }
        }
        if ($request->filled("date_from")) {
            $query->whereDate("start_date", ">=", $request->date_from);
        }
        if ($request->filled("date_to")) {
            $query->whereDate("start_date", "<=", $request->date_to);
        }
        // Dashboard widget passes within_days to scope to the next N days.
        // Live work only there: a closed trip (run and settled, or called
        // off) does not come back on it.
        if ($request->filled("within_days")) {
            $days = (int) $request->within_days;
            $query->where("stage", "!=", "closed")
                  ->whereNotNull("start_date")
                  ->whereDate("start_date", ">=", now()->toDateString())
                  ->whereDate("start_date", "<=", now()->addDays($days)->toDateString());
        }
        if ($request->filled("limit")) {
            $trips = $query->orderByRaw("start_date IS NULL, start_date ASC")->limit((int) $request->limit)->get();
            return response()->json([
                "trips" => $trips,
                "data" => $trips,
            ]);
        }

        // NULL start_date trips last; otherwise chronological.
        $trips = $query->orderByRaw("start_date IS NULL, start_date ASC")->paginate(20);
        return response()->json($trips);
    }

    protected function getTripsByDateRange(Request $request): JsonResponse
    {
        $trips = Trip::whereBetween("start_date", [$request->start_date, $request->end_date])
            ->with(["user", "tripRegions.region"])
            ->orderBy("start_date")
            ->get();
        return response()->json(["trips" => $trips]);
    }

    /**
     * Move a trip to a status, and do everything that status means.
     *
     * Confirming is not a word written onto a row: it reserves the rooms, bills
     * the partners and closes the lead. There are three doors to it - the
     * traveller's own Confirm, the Trips page dropdown, and the Status field in
     * the Trip Manager - and each one used to do a different amount of the job.
     * The Trip Manager's did the least: it wrote "confirmed" and nothing else,
     * so a trip could be confirmed with no room held anywhere, no partner owed
     * anything on paper, and its lead still sitting in follow-up.
     *
     * @return array{0: ?string, 1: array<int,string>} an error to show, and the
     *         nights that could not be reserved
     */
    private function applyTripStatus(Trip $trip, string $newStatus): array
    {
        $allowed = ['not_confirmed', 'confirmed', 'running', 'completed', 'cancelled'];
        if (!in_array($newStatus, $allowed, true)) {
            return ["Invalid trip status.", []];
        }

        // Guard: don't allow downgrading a trip that has already progressed
        // (confirmed / running / completed) back to 'not_confirmed' - that would
        // re-open a locked trip and orphan any payments against it. Cancelling a
        // progressed trip is still allowed.
        // 'cancelled' belongs here too. Without it a paid trip could be walked
        // back to not_confirmed through cancelled, which is exactly what the
        // guard below exists to prevent: it re-opened a locked trip and left
        // its traveller payments hanging against it.
        $progressed = ['confirmed', 'running', 'completed', 'cancelled'];
        if ($newStatus === 'not_confirmed' && in_array($trip->status, $progressed, true)) {
            return [
                "Can't move a '{$trip->status}' trip back to 'not confirmed'. Cancel it instead if it shouldn't proceed.",
                [],
            ];
        }

        // A trip that carries a journey cannot be confirmed for nothing.
        //
        // The price is worked out from the DAYS; the journey list beside it is
        // read from the SELECTED experiences. Part a trip's days from its
        // experiences - delete the last day in the Trip Manager, say - and the
        // panel goes on offering "Everest Base Camp Trek at Rs 75,000 per
        // person" while the total falls to zero. Confirming then billed the
        // traveller nothing, invoiced every partner nothing, and the trip could
        // not be paid for afterwards because there was nothing left owing.
        //
        // Said rather than silently repriced: whoever is confirming can see the
        // journey on the screen, and only they know whether the days or the
        // journey is the mistake.
        if ($newStatus === 'confirmed') {
            $carriesAJourney = $trip->experienceIds()->isNotEmpty();
            if ($carriesAJourney && (float) $trip->final_price <= 0) {
                return [
                    'This trip lists experiences but prices at nothing, so confirming it '
                    . 'would bill nobody. Rebuild its days, or use Ask AI to Recalculate, '
                    . 'and confirm it once it carries a price.',
                    [],
                ];
            }
        }

        $trip->update(["status" => $newStatus]);
        if (in_array($newStatus, ["completed", "cancelled"], true)) {
            $trip->update(["stage" => "closed"]);
        }

        // Keep the linked lead in sync when an admin confirms via /trips dropdown,
        // mirroring what LeadService::checkPaymentAndTransition does for paid trips
        // and what the leads-page "Mark Won" button does.
        if ($newStatus === 'confirmed' && $trip->lead && $trip->lead->stage === 'follow_up') {
            app(\App\Services\LeadService::class)->markWon($trip->lead);
        }

        // SP room bookings lifecycle:
        // - confirmed → flip held bookings to confirmed (rooms reserved hard)
        // - cancelled → release all active bookings (rooms freed)
        $room = app(\App\Services\RoomAvailabilityService::class);
        $unheld = [];
        if ($newStatus === 'confirmed') {
            $room->confirmForTrip($trip->id);
            // The same two things the traveller's own Confirm has always done.
            // HCT confirming from the Trips page did neither, so a trip could be
            // confirmed with no rooms reserved at the property and no invoice
            // raised against any of its providers.
            $unheld = array_merge(
                $this->bookTripLevelAccommodation($trip),
                $this->bookStayRooms($trip),
            );
            $this->createProviderInvoices($trip);
        } elseif ($newStatus === 'cancelled') {
            $room->releaseForTrip($trip->id);
            app(SpAvailabilityService::class)->releaseForTrip($trip->id);

            // A cancelled trip is nobody's to ring about, and HECO agreed that
            // cancelling marks the lead Lost (answers, 2026-11-12, Q4), a won
            // one included.
            if ($trip->lead && $trip->lead->stage !== 'lost') {
                app(\App\Services\LeadService::class)->markLost($trip->lead);
            }
        }

        return [null, $unheld];
    }

    /**
     * What a payment does to the trip it was made against.
     *
     * A payment confirms a trip, and confirming a trip is not the word: it
     * makes the rooms firm at the property, invoices every partner at their own
     * price, and closes the enquiry. That work lives in applyTripStatus(), so a
     * payment goes through it rather than setting the word by itself.
     *
     * It used to set the word by itself, in LeadService, which was survivable
     * while HCT pressing Confirmed was the usual route. It stopped being
     * survivable when a payment became the usual route: a paid trip left every
     * host uninvoiced and its rooms merely held, which is to say still sellable
     * to somebody else.
     *
     * @return array the nights that could not be reserved, if any
     */
    private function applyPaymentToTrip(Trip $trip): array
    {
        $leads = app(LeadService::class);
        $unheld = [];

        if ($leads->paymentShouldConfirm($trip)) {
            [$error, $unheld] = $this->applyTripStatus($trip, 'confirmed');
            // A refusal here is not a reason to lose the payment: the money
            // arrived and is recorded. Say what happened and carry on.
            if ($error) {
                $unheld = array_merge($unheld, [$error]);
            }
            $trip->refresh();
        }

        // The stage lock and the lead, whether or not this payment confirmed
        // anything: a second instalment confirms nothing and still closes the
        // trip when it completes the price.
        $leads->checkPaymentAndTransition($trip);

        return $unheld;
    }

    protected function getCalendarTrips(Request $request): JsonResponse
    {
        $month = (int) $request->get("month", now()->month);
        $year = (int) $request->get("year", now()->year);

        $monthStart = \Carbon\Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $monthEnd = \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        // Include any trip whose date range overlaps the displayed month, in any non-cancelled-only status.
        // A closed trip has run and is settled: the calendar shows live work
        // only (HECO's feedback, 2026-10-28).
        $trips = Trip::whereIn("status", ["not_confirmed", "confirmed", "running", "completed", "cancelled"])
            ->where("stage", "!=", "closed")
            ->whereNotNull("start_date")
            ->whereNotNull("end_date")
            ->whereDate("start_date", "<=", $monthEnd)
            ->whereDate("end_date", ">=", $monthStart)
            ->with(["user", "tripRegions.region"])
            ->get();

        return response()->json(["trips" => $trips]);
    }

    protected function getSpPayments(Request $request): JsonResponse
    {
        $query = SpPayment::with(["trip", "serviceProvider", "entries"]);
        if ($request->filled("trip_id")) {
            $query->where("trip_id", $request->trip_id);
        }
        if ($request->filled("trip_search")) {
            $search = $request->trip_search;
            $query->whereHas("trip", function ($q) use ($search) {
                $q->where("trip_id", "like", "%{$search}%")
                  ->orWhere("trip_name", "like", "%{$search}%");
            });
        }
        // A bill against a cancelled trip reads exactly like a bill against one
        // that is running: same partner, same figure, same Add Payment button.
        // Nothing on this screen said otherwise, so the only thing standing
        // between HECO and paying for a trip that will not happen was somebody
        // remembering. Whether a trip is cancelled is asked of the trip rather
        // than stored on the bill, because the trip is the only thing that
        // knows it.
        $cancelled = (clone $query)->whereHas('trip', fn ($q) => $q->where('status', 'cancelled'));
        $cancelledTotals = [
            'count' => (clone $cancelled)->count(),
            'balance' => (float) (clone $cancelled)->sum('balance'),
        ];
        if ($request->boolean('cancelled_only')) {
            $query = $cancelled;
        }

        $payments = $query->orderBy("created_at", "desc")->paginate(config('pagination.admin_per_page', 20));
        // Expose the HECO-T-… code as a separate field; leave the numeric trip_id FK intact.
        $payments->getCollection()->transform(function ($p) {
            $p->trip_code = $p->trip?->trip_id;
            $p->trip_cancelled = $p->trip?->status === 'cancelled';
            // Paid over the bill: the provider owes this back (HECO, 2026-11-14).
            $p->owes_back = $p->owesBack();
            return $p;
        });

        return response()->json($payments->toArray() + ['cancelled_totals' => $cancelledTotals]);
    }

    /**
     * Create a payable record (SpPayment) for a service provider against a trip.
     * This is the data source the SP-side "Payment Summary", the admin "/providers/{id}"
     * payment history and the admin "/payments" SP tab all read from. Payment entries
     * (actual disbursements) are then added against this record via addSpPaymentEntry().
     */
    protected function createSpPayment(Request $request): JsonResponse
    {
        if (!Auth::user()?->isHct()) {
            return response()->json(["error" => "Unauthorized"], 403);
        }

        $validator = Validator::make($request->all(), [
            "trip_id" => "required|exists:trips,id",
            "service_provider_id" => "required|exists:service_providers,id",
            "service_type" => "required|string|max:50",
            "amount_due" => "nullable|numeric|min:0",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // An explicit amount always wins (HCT may enter a negotiated/discounted or
        // ad-hoc figure). Only when no amount is supplied do we auto-compute the
        // payable (rate × qty) for a provider that is pinned on the trip for this
        // service type, so the invoice isn't left at ₹0 or a hand-typed guess (#11).
        $trip = Trip::find($request->trip_id);
        if ($request->filled('amount_due')) {
            $amountDue = (float) $request->amount_due;
        } else {
            $amountDue = 0.0;
            $pricingId = match ($request->service_type) {
                'accommodation' => $trip?->accommodation_pricing_id,
                'transport'     => $trip?->vehicle_pricing_id,
                'guide'         => $trip?->guide_pricing_id,
                default         => null,
            };
            if ($trip && $pricingId && ($pricing = SpPricing::find($pricingId))
                && (int) $pricing->service_provider_id === (int) $request->service_provider_id) {
                $amountDue = app(CostCalculatorService::class)->providerPayable($pricing, $trip, $request->service_type);
            }

            // A partner is just as often pinned on a single DAY - one night in
            // Kaza, one transfer - and those never reached the trip-level
            // columns above, so the invoice was raised at zero for a room the
            // traveller had already been charged for.
            //
            // The sum of the day costs, and nothing else: cost is the figure HCT
            // typed for that day's service, already covering however many rooms
            // it is for, and it is exactly what the calculator bills the
            // traveller. room_quantity is inventory - how many rooms to hold at
            // the property - and multiplying by it invoiced a partner twice for
            // a two-room night.
            if ($amountDue <= 0 && $trip) {
                $peopleFactor = $this->peopleFactorFor($trip);
                $amountDue = (float) TripDayService::whereIn('trip_day_id', $trip->tripDays()->select('id'))
                    ->where('service_provider_id', $request->service_provider_id)
                    ->where('service_type', $request->service_type)
                    ->get()
                    ->sum(fn ($s) => $s->actualGroupCost($peopleFactor));
            }
        }

        // One payable per provider per service type per trip.
        //
        // Confirming a trip already raises these automatically, and the three
        // automatic paths all check before writing. This one did not, so HCT
        // typing an amount for a provider who was already invoiced added a
        // SECOND payable beside the first: the payments page listed both, and
        // nothing stopped either being paid.
        //
        // HCT has no other way to correct an amount - there is no edit key for
        // a payable - so a repeat is taken as the correction it almost always
        // is, and the existing payable is re-stated rather than duplicated.
        $existing = SpPayment::where("trip_id", $request->trip_id)
            ->where("service_provider_id", $request->service_provider_id)
            ->where("service_type", $request->service_type)
            ->first();

        if ($existing) {
            $paid = (float) $existing->amount_paid;
            if ($amountDue < $paid) {
                return response()->json([
                    "error" => "This provider has already been paid Rs "
                        . number_format($paid, 2) . " for " . $request->service_type
                        . " on this trip, so what they are owed cannot be set below that.",
                ], 422);
            }

            $existing->update([
                "amount_due" => $amountDue,
                "balance" => $amountDue - $paid,
                "notes" => $request->notes ?: $existing->notes,
            ]);

            return response()->json([
                "success" => true,
                "id" => $existing->id,
                "amount_due" => $amountDue,
                "message" => "This provider was already invoiced for "
                    . $request->service_type . " on this trip, so that payable was"
                    . " updated to Rs " . number_format($amountDue, 2) . ".",
            ]);
        }

        $spPayment = SpPayment::create([
            "trip_id" => $request->trip_id,
            "service_provider_id" => $request->service_provider_id,
            "service_type" => $request->service_type,
            "amount_due" => $amountDue,
            "amount_paid" => 0,
            "balance" => $amountDue,
            "notes" => $request->notes,
        ]);

        return response()->json(["success" => true, "id" => $spPayment->id, "amount_due" => $amountDue]);
    }

    protected function addSpPaymentEntry(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "sp_payment_id" => "required|exists:sp_payments,id",
            "amount" => "required|numeric|min:0.01",
            "payment_date" => "required|date",
            "mode" => "required|string",
            "direction" => "nullable|in:paid,returned",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $spPayment = SpPayment::findOrFail($request->sp_payment_id);
        $direction = $request->input('direction') ?: SpPaymentEntry::PAID;

        // Money the provider gave back (HECO, 2026-11-14: providers do return
        // some, by their cancellation policy). Never more than they owe back.
        if ($direction === SpPaymentEntry::RETURNED) {
            $owesBack = $spPayment->owesBack();
            if ($owesBack <= 0) {
                return response()->json(['error' => 'This provider does not owe anything back on this bill.'], 422);
            }
            if ((float) $request->amount - $owesBack > 0.01) {
                return response()->json(['error' => 'They owe back only Rs ' . number_format($owesBack, 2) . ' on this one.'], 422);
            }
        }

        // Nothing stopped a partner being paid more than they were owed. A
        // payable settled in full took another instalment happily and the
        // balance went below nothing - and because nextPayout() sums balances
        // across a partner's trips, a negative one quietly cancelled out what
        // another trip genuinely owed them. A double-clicked Pay button did it
        // on its own.
        $alreadyPaid = $spPayment->netPaid();
        $due = (float) $spPayment->amount_due;
        $left = round($due - $alreadyPaid, 2);

        // Only when the payable carries a figure. An invoice still standing at
        // nothing has nothing to overpay against, and that happens honestly: HCT
        // raises one for a partner who is not pinned on the trip, so there is
        // nothing to compute from, and then enters what was actually agreed.
        // Guarding it regardless locked HCT out of recording a real payment.
        if ($direction === SpPaymentEntry::PAID && $due > 0) {
            if ($left <= 0) {
                return response()->json([
                    'error' => 'This one is settled in full. There is nothing left to pay on it.',
                ], 422);
            }
            if ((float) $request->amount - $left > 0.01) {
                return response()->json([
                    'error' => 'Only Rs ' . number_format($left, 2) . ' is left to pay on this one.',
                ], 422);
            }
        }

        SpPaymentEntry::create([
            "sp_payment_id" => $spPayment->id,
            "amount" => $request->amount,
            "direction" => $direction,
            "payment_date" => $request->payment_date,
            "mode" => $request->mode,
            "notes" => $request->notes,
            "recorded_by" => Auth::id(),
        ]);

        $this->restateSpPayable($spPayment);

        return response()->json(["success" => true]);
    }

    /**
     * Add up what a partner has actually been paid, and what is left.
     *
     * One place, because two handlers were doing the same arithmetic and
     * neither put a floor under the balance.
     */
    private function restateSpPayable(SpPayment $spPayment): void
    {
        // Paid less what the provider gave back.
        $totalPaid = $spPayment->netPaid();
        $spPayment->update([
            'amount_paid' => $totalPaid,
            'balance' => max(0, round((float) $spPayment->amount_due - $totalPaid, 2)),
        ]);
        // The last provider paid on a trip that has run settles it.
        if ($spPayment->trip) {
            app(\App\Services\TripStatusClock::class)->closeIfSettled($spPayment->trip);
        }
    }

    protected function editSpPaymentEntry(Request $request): JsonResponse
    {
        // There was no validation here at all. A minus amount was accepted, so
        // one instalment could be edited to less than nothing and a partner
        // shown as owed more than the payable was ever worth; and a word where
        // a figure belongs answered with a 500 rather than a sentence.
        $data = $request->validate([
            'entry_id' => 'required|exists:sp_payment_entries,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'nullable|date',
            'mode' => 'nullable|string|max:60',
            'notes' => 'nullable|string|max:1000',
        ], [
            'amount.min' => 'A payment has to be more than nothing.',
            'amount.numeric' => 'Put a figure in the amount.',
        ]);

        $entry = SpPaymentEntry::findOrFail($data['entry_id']);
        $spPayment = $entry->spPayment;

        // What the others come to, so this one can be checked against what is
        // left without counting itself twice.
        $others = $spPayment->netPaid($entry->id);
        $due = (float) $spPayment->amount_due;
        $amount = (float) $data['amount'];
        if ($entry->direction === SpPaymentEntry::RETURNED) {
            // A return can be no more than was paid over the bill.
            $room = round($others - $due, 2);
            if ($amount - $room > 0.01) {
                return response()->json([
                    'error' => 'That is more than they owe back. At most Rs '
                        . number_format(max(0, $room), 2) . ' can be returned on this one.',
                ], 422);
            }
        } else {
            $room = round($due - $others, 2);
            // Only when the payable carries a figure. One standing at nothing has
            // nothing to be measured against, the same as when an entry is added.
            // Nor when it is not raised: a bill cut by a cancellation charge
            // is already paid over, and fixing the date of a payment on it
            // must still be possible.
            if ($due > 0 && $amount - $room > 0.01 && $amount > (float) $entry->amount + 0.01) {
                return response()->json([
                    'error' => 'That would pay more than is owed. At most Rs '
                        . number_format(max(0, $room), 2) . ' can go on this one.',
                ], 422);
            }
        }

        $entry->update($request->only(["amount", "payment_date", "mode", "notes"]));
        $this->restateSpPayable($spPayment);

        return response()->json(["success" => true]);
    }

    protected function getSpPaymentHistory(Request $request): JsonResponse
    {
        $entries = SpPaymentEntry::where("sp_payment_id", $request->sp_payment_id)
            ->with("recorder")
            ->orderBy("payment_date", "desc")
            ->get();
        return response()->json(["entries" => $entries]);
    }

    protected function getTravellerPaymentsOverview(Request $request): JsonResponse
    {
        // A traveller with credit (answers, 2026-11-12, Q4) has their open
        // trips listed too, paid or not, so the credit can be used on one.
        $withCredit = Trip::where('credit_kept', '>', 0)->distinct()->pluck('user_id')
            ->filter(fn ($userId) => $userId && Trip::creditAvailableFor((int) $userId) > 0)->values();

        $trips = Trip::where(function ($q) use ($withCredit) {
                $q->whereHas("travellerPayments")
                    ->orWhere('credit_used', '>', 0)
                    ->orWhere(fn ($q) => $q->whereIn('user_id', $withCredit)
                        ->whereNotIn('status', ['cancelled', 'completed'])->where('final_price', '>', 0));
            })
            ->with(["user", "travellerPayments"])
            ->get()
            ->map(function ($trip) {
                $totalPaid = $trip->travellerPayments->where('payment_status', 'paid')->sum("amount");
                $open = ! in_array($trip->status, ['cancelled', 'completed'], true);
                return [
                    "trip" => ["id" => $trip->id, "trip_id" => $trip->trip_id],
                    "user" => ["full_name" => $trip->user->full_name ?? '', "email" => $trip->user->email ?? ''],
                    "total_due" => $trip->final_price ?? 0,
                    "total_paid" => $totalPaid,
                    "balance" => ($trip->final_price ?? 0) - $totalPaid,
                    "status" => $trip->status,
                    "credit_used" => (float) $trip->credit_used,
                    // What this trip could take: the traveller's credit not used elsewhere.
                    "credit_available" => $open && $trip->user_id ? Trip::creditAvailableFor($trip->user_id, $trip->id) : 0,
                ];
            });

        return response()->json(["payments" => $trips]);
    }

    /**
     * Use the traveller's credit on this trip, or stop using it (answers,
     * 2026-11-12, Q4: "a check box ... in the traveller's payment tab to use
     * the credit and accordingly his final price will be adjusted").
     *
     * As much as they have, never more than the price still to be paid: the
     * Final Price is not taken below what they have already paid.
     */
    protected function applyTripCredit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'trip_id' => 'required|exists:trips,id',
            'use' => 'required|boolean',
        ]);
        $trip = Trip::findOrFail($data['trip_id']);
        if (in_array($trip->status, ['cancelled', 'completed'], true)) {
            return response()->json(['error' => 'Credit can only be used on a trip that has not run or been cancelled.'], 422);
        }

        $credit = 0.0;
        if ($data['use']) {
            $available = Trip::creditAvailableFor((int) $trip->user_id, $trip->id);
            if ($available <= 0) {
                return response()->json(['error' => 'This traveller has no credit to use.'], 422);
            }
            $priceWithout = (float) $trip->final_price + (float) $trip->credit_used;
            $paid = app(\App\Services\LeadService::class)->amountPaid($trip);
            $credit = min($available, max(0, $priceWithout - $paid));
        }

        $trip->update(['credit_used' => $credit]);
        $this->repriceTrip($trip);
        $trip->refresh();
        $this->logActivity($data['use'] ? 'trip_credit_used' : 'trip_credit_removed', 'Trip', $trip->id, ['credit_used' => (float) $trip->credit_used]);

        return response()->json([
            'success' => true,
            'credit_used' => (float) $trip->credit_used,
            'final_price' => (float) $trip->final_price,
        ]);
    }

    protected function getGstReport(Request $request): JsonResponse
    {
        $svc = app(\App\Services\GstReportService::class);
        $period = $svc->period($request->from_date, $request->to_date);
        if (is_string($period)) {
            return response()->json(["error" => $period], 422);
        }

        return response()->json(["success" => true] + $svc->report(...$period));
    }

    protected function getProviders(Request $request): JsonResponse
    {
        $query = ServiceProvider::with(["region", "lastUpdatedBy:id,full_name,email"]);

        // Blank means every provider - removal deletes the row, so there is no
        // archived state left to hide.
        $status = $request->get("status", "");
        if (!empty($status) && $status !== "all") {
            $query->where("status", $status);
        }
        // Any role the provider holds, not just the primary one - an HLH that
        // also runs a taxi has to appear under OSP too.
        if ($request->filled("provider_type")) {
            $query->ofType($request->provider_type);
        }
        if ($request->filled("region_id")) {
            $query->where("region_id", $request->region_id);
        }
        if ($request->filled("search")) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where("name", "like", "%{$search}%")->orWhere("email", "like", "%{$search}%");
            });
        }
        $providers = $query->orderBy("name")->paginate(config('pagination.admin_per_page', 20));
        return response()->json($providers);
    }

    /**
     * Admin manually adds a provider (bypassing the public application form).
     * By default the provider is created already approved and a login + set-
     * password email is issued via finalizeApproval(), so they can sign in.
     * Capability sub-lists / bank details can be filled afterwards on the edit
     * page - this keeps the quick-add form focused.
     */
    /** Import service providers from a CSV made from the template. */
    protected function importProviders(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|max:2048|mimes:csv,txt',
        ], [
            'file.required' => 'Choose the CSV file to import.',
            'file.mimes' => 'That is not a CSV file. In Excel or Google Sheets, save or download it as CSV.',
            'file.max' => 'That file is larger than 2 MB.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $result = app(\App\Services\ProviderImportService::class)->import($request->file('file'), Auth::user());
        if (isset($result['error'])) {
            return response()->json(['error' => $result['error']], 422);
        }
        $this->logActivity('providers_imported', 'ServiceProvider', null, [
            'created' => $result['created'], 'failed' => count($result['failed']),
        ]);

        return response()->json(['success' => true] + $result);
    }

    /**
     * Add a provider from inside the trip screen, so the team is not sent to
     * the Providers page halfway through an itinerary (answers, 2026-11-12,
     * Q2). Made the way an imported one is: an approved Other Service
     * Provider with no login and nothing emailed. Email is optional, the
     * phone is not. The full record can be filled in on the Providers page
     * later.
     */
    protected function quickAddProvider(Request $request): JsonResponse
    {
        $categories = SystemList::ofType('service_category')->where('is_active', true)->pluck('name')->all();
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'phone_1' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 \-]{5,19}$/'],
            'email' => 'nullable|email|max:255|unique:service_providers,email',
            'region_id' => 'required|exists:regions,id',
            'service_category' => ['required', Rule::in($categories)],
        ], [
            'name.required' => 'Give the provider a name.',
            'phone_1.required' => 'A phone number is needed.',
            'phone_1.regex' => 'That phone number does not look right (digits, spaces or dashes, 6 to 20).',
            'email.unique' => 'Another provider already uses this email address.',
            'region_id.required' => 'Pick the region this provider works in.',
            'service_category.required' => 'Pick what they offer.',
            'service_category.in' => 'That is not a service category.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $provider = ServiceProvider::create([
            'provider_types' => ['osp'],
            'name' => trim($request->name),
            'email' => $request->filled('email') ? mb_strtolower(trim($request->email)) : null,
            'phone_1' => trim($request->phone_1),
            'region_id' => $request->region_id,
            'service_categories' => [$request->service_category],
            'status' => 'approved',
            'approved_at' => now(),
            'approved_by' => Auth::id(),
            'last_updated_by' => Auth::id(),
            'last_updated_by_role' => 'admin',
        ]);
        $this->logActivity('provider_quick_added', 'ServiceProvider', $provider->id, ['from_trip' => $request->input('trip_id')]);

        return response()->json([
            'success' => true,
            'provider' => ['id' => $provider->id, 'name' => $provider->name, 'provider_type' => $provider->provider_type],
        ]);
    }

    protected function addProvider(Request $request): JsonResponse
    {
        if (!Auth::user()?->isHct()) {
            return response()->json(["error" => "Unauthorized"], 403);
        }

        // A member may hold any of the three roles, or several - an HLH who also
        // runs a taxi, a regional partner who hosts. `provider_type` is still
        // accepted so an older caller keeps working, but it is one value where
        // the answer is a set.
        if (! $request->has('provider_types') && $request->filled('provider_type')) {
            $request->merge(['provider_types' => [$request->input('provider_type')]]);
        }

        $validator = Validator::make($request->all(), [
            "provider_types" => "required|array|min:1",
            "provider_types.*" => ["required", Rule::in(array_keys(ServiceProvider::TYPE_LABELS))],
            "name" => "required|string|max:255",
            "email" => "required|email|unique:service_providers,email",
            "phone_1" => "required|string|max:20",
            "region_id" => "required|exists:regions,id",
            "status" => "nullable|in:pending,approved,rejected",
        ], [
            "email.unique" => "A provider with this email already exists.",
            "provider_types.required" => "Please choose at least one provider type.",
            "provider_types.*.in" => "That is not a provider type.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $status = $request->input('status', 'approved');

        $provider = ServiceProvider::create([
            "provider_types" => array_values(array_unique($request->input('provider_types'))),
            "business_type" => $request->business_type,
            "registration_number" => $request->registration_number,
            "year_established" => $request->year_established ?: null,
            "name" => $request->name,
            "contact_person" => $request->contact_person,
            "email" => $request->email,
            "phone_1" => $request->phone_1,
            "phone_2" => $request->phone_2,
            "region_id" => $request->region_id,
            "address" => $request->address,
            "city" => $request->city,
            "postal_code" => $request->postal_code,
            "country" => $request->country,
            "bank_name" => $request->bank_name,
            "bank_ifsc" => $request->bank_ifsc,
            "bank_account_name" => $request->bank_account_name,
            "bank_account_number" => $request->bank_account_number,
            "upi" => $request->upi,
            // What they told us they offer, each list kept to its own role, as
            // signup keeps it. The offerings columns (services, tiers, vehicles,
            // guide and activity types) are not written here: they are read off
            // the provider's approved rates (ServiceProvider::syncOfferings).
            "experience_categories" => in_array('hlh', (array) $request->input('provider_types'), true)
                ? $this->applicationArray($request, 'experience_categories') : null,
            "service_categories" => in_array('osp', (array) $request->input('provider_types'), true)
                ? $this->applicationArray($request, 'service_categories') : null,
            "notes" => $request->input('notes', $request->input('description')),
            "status" => $status,
            "approved_at" => $status === 'approved' ? now() : null,
            "approved_by" => $status === 'approved' ? Auth::id() : null,
            "last_updated_by" => Auth::id(),
            "last_updated_by_role" => 'admin',
        ]);

        // Approved on creation → issue the login + set-password email so the
        // provider can sign in (same side-effect as approving an application).
        if ($status === 'approved') {
            $this->finalizeApproval($provider->fresh());
        }

        return response()->json(["success" => true, "provider_id" => $provider->id]);
    }

    /**
     * The rules a provider's name and contact details answer to, whoever edits
     * them: HCT on the provider page or the partner on their own profile.
     *
     * Each is checked only when the save carries it, so a form that sends a
     * subset (the status box on the provider page, the app's profile screen)
     * is not refused for what it never showed. Sent blank is refused: the
     * columns cannot be empty, and phones are bounded by their 20-character
     * columns rather than by a looser figure that let the INSERT fail.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    protected function providerDetailRules(ServiceProvider $provider, bool $byHct = false): array
    {
        return [[
            'name' => 'sometimes|required|string|max:255',
            // HECO may keep a provider with no email (answers, 2026-11-12, Q2:
            // most imported ones have none, the phone is the hard contact). A
            // partner editing their own profile signs in by email, so keeps one.
            'email' => ['sometimes', $byHct ? 'nullable' : 'required', 'email', 'max:255',
                Rule::unique('service_providers', 'email')->ignore($provider->id)],
            'phone_1' => 'sometimes|required|string|max:20',
            'phone_2' => 'nullable|string|max:20',
        ], [
            'name.required' => 'The provider name cannot be empty.',
            'email.required' => 'An email address is needed.',
            'email.email' => 'That email address does not look right.',
            'email.unique' => 'Another provider already uses this email address.',
            'phone_1.required' => 'A phone number is needed.',
            'phone_1.max' => 'A phone number can be at most 20 characters.',
            'phone_2.max' => 'A phone number can be at most 20 characters.',
        ]];
    }

    protected function editProvider(Request $request): JsonResponse
    {
        // Hard gate - status (and every other admin-controlled field) can only be
        // changed by an HCT user, even if the request comes through portal /ajax.
        if (!Auth::user()?->isHct()) {
            return response()->json(["error" => "Unauthorized"], 403);
        }
        $provider = ServiceProvider::findOrFail($request->provider_id);
        $previousStatus = $provider->status;
        $wasApproved = $previousStatus === 'approved';

        // The status drives who can sign in and who gets sold, so it is the one
        // field here that cannot be taken on trust - an unknown value used to
        // reach the enum column and come back as a 500.
        if ($request->has('status')) {
            $validator = Validator::make($request->all(), [
                'status' => ['required', Rule::in(array_keys(ServiceProvider::STATUS_LABELS))],
            ], ['status.in' => 'That is not a status a provider can be set to.']);
            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()->first()], 422);
            }
        }

        // Everything else was written as sent, so a blank name or phone, an
        // email another provider already holds, or a year that is not a year
        // reached the database and came back as a 500 instead of a sentence.
        [$rules, $messages] = $this->providerDetailRules($provider, true);
        $validator = Validator::make($request->all(), $rules + [
            'contact_person' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'bank_ifsc' => 'nullable|string|max:20',
            'bank_account_number' => 'nullable|string|max:50',
            'business_type' => 'nullable|string|max:255',
            'registration_number' => 'nullable|string|max:255',
            'year_established' => 'nullable|integer|between:1800,' . date('Y'),
            'region_id' => 'sometimes|required|exists:regions,id',
            'experience_categories' => 'nullable|array',
            'experience_categories.*' => 'nullable|string|max:120',
            'service_categories' => 'nullable|array',
            'service_categories.*' => 'nullable|string|max:120',
            'other_services' => 'nullable|string|max:255',
            'sp_code' => ['nullable', 'string', 'max:50', Rule::unique('service_providers', 'sp_code')->ignore($provider->id)],
        ], $messages + [
            'sp_code.unique' => 'Another provider already has this SP ID.',
            'year_established.*' => 'Year established has to be a year between 1800 and ' . date('Y') . '.',
            'region_id.*' => 'Pick the region this provider works in.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $data = $request->only([
            "sp_code", "name", "contact_person", "email", "phone_1", "phone_2",
            "address", "city", "postal_code", "country",
            "business_type", "registration_number", "year_established",
            "region_id",
            "other_languages",
            // What they offer, per role held - the answers screen 8 of the
            // application asks for. HCT could read these on the application
            // and then never see them again once it was approved.
            "experience_categories", "service_categories", "other_services",
            // A regional partner's background, which is what their application
            // is judged on and the only thing they have to show.
            "education_level", "education_notes", "english_level",
            "computer_skill_level", "causes_note", "community_note",
            "bank_name", "bank_ifsc", "bank_account_name",
            "bank_account_number", "upi",
            // Services offered, comfort tiers, vehicle, guide and activity
            // types are not written here: they are read off the rate card
            // (ServiceProvider::syncOfferings).
            "notes", "status",
        ]);

        // Sent as 1/0 by the form on every save, so a cleared box is a real No
        // rather than a field the form forgot to mention.
        foreach (['speaks_english', 'speaks_hindi', 'contact_by_email', 'contact_by_whatsapp'] as $flag) {
            if ($request->has($flag)) {
                $data[$flag] = $request->boolean($flag);
            }
        }

        // Three-state: null means the question was never put to them, which is
        // a different answer from No, so the form can send it back unchanged.
        if ($request->has('has_business')) {
            $answer = $request->input('has_business');
            $data['has_business'] = ($answer === '' || $answer === null)
                ? null
                : filter_var($answer, FILTER_VALIDATE_BOOLEAN);
        }
        // Per-provider admin markup (req 3.3) - HCT-only (this whole method is gated).
        // Clamp to 0–100%. Blank means "no markup" (0).
        if ($request->has('markup_percent')) {
            $data['markup_percent'] = max(0, min(100, (float) $request->input('markup_percent', 0)));
        }

        // Track approval timestamp when status flips to approved for the first time
        if (($data['status'] ?? null) === 'approved' && !$wasApproved) {
            $data['approved_at'] = now();
            $data['approved_by'] = Auth::id();
        }
        // The roles this member holds. Validated rather than trusted: these
        // decide what the app lets them do, so an unknown value must not reach
        // the column. Absent means the form did not ask, not "none".
        if ($request->has('provider_types')) {
            $validator = Validator::make($request->all(), [
                'provider_types' => 'required|array|min:1',
                'provider_types.*' => ['required', Rule::in(array_keys(ServiceProvider::TYPE_LABELS))],
            ], ['provider_types.required' => 'A provider has to be at least one type.']);
            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()->first()], 422);
            }

            $data['provider_types'] = array_values(array_unique($request->input('provider_types')));

            // A role taken away takes its answers with it, as signup never
            // stores them for a role that was not ticked (AuthService::
            // createProvider). Left behind, a former host still carried
            // experience picks and a former regional partner a background
            // nobody would read again, and ticking the role back on later
            // brought stale answers back as though they were current.
            $types = $data['provider_types'];
            if (! in_array('hlh', $types, true)) {
                $data['experience_categories'] = null;
            }
            if (! in_array('osp', $types, true)) {
                $data['service_categories'] = null;
                $data['other_services'] = null;
            }
            if (! in_array('hrp', $types, true)) {
                foreach (['education_level', 'english_level', 'computer_skill_level', 'education_notes',
                          'causes_note', 'community_note', 'work_experience'] as $field) {
                    $data[$field] = null;
                }
            }
        }

        // Every category unticked arrives as a blank marker, because a form
        // post drops an empty list altogether and the old picks then stood.
        // Present and empty means none.
        foreach (['experience_categories', 'service_categories'] as $list) {
            if (array_key_exists($list, $data) && $data[$list] !== null) {
                $data[$list] = array_values(array_filter((array) $data[$list], 'filled')) ?: null;
            }
        }

        // "No" to a registered business is the answer that skips its details
        // at signup, so they go here too rather than outliving the business.
        if (($data['has_business'] ?? null) === false) {
            $data['business_type'] = null;
            $data['registration_number'] = null;
            $data['year_established'] = null;
        }

        $data['last_updated_by'] = Auth::id();
        $data['last_updated_by_role'] = 'admin';
        $provider->update($data);

        $this->applyProviderBan($provider->fresh(), $previousStatus);

        // If status flipped to approved here (not just via the Provider Applications
        // tab), run the same side-effects as approveProvider: ensure the SP has a
        // User account and email them the set-password link. Without this, the SP
        // can't log in and never knows they were approved.
        if (($data['status'] ?? null) === 'approved' && !$wasApproved) {
            $this->finalizeApproval($provider->fresh());
        }

        return response()->json(["success" => true]);
    }

    /**
     * Keep the linked login in step with a ban.
     *
     * A ban is the one status that shuts the door: the account is deactivated,
     * so neither the app nor the portal will authenticate it, and every API
     * token it holds stops working. Any other status hands the login back -
     * that is what un-banning is, and it has to be symmetrical or an admin
     * could ban someone and never let them back in.
     *
     * 'hidden' deliberately does nothing here. It is a pause, not a
     * punishment: the provider keeps their login and their data, they are just
     * not offered to travellers while it lasts.
     *
     * An HCT login is never touched - staff sign in to the admin with it, and
     * a provider record must not be able to lock the admin out.
     *
     * Only the transition acts. Reading the new status alone would reactivate
     * an account on every unrelated save, undoing a deactivation that was done
     * for some other reason entirely.
     */
    protected function applyProviderBan(ServiceProvider $provider, string $previousStatus): void
    {
        $wasBanned = $previousStatus === 'banned';
        if ($wasBanned === $provider->isBanned() || !$provider->user_id) {
            return;
        }
        $user = \App\Models\User::find($provider->user_id);
        if (!$user || $user->isHct()) {
            return;
        }

        $user->update(['status' => $provider->isBanned() ? 'inactive' : 'active']);
        if ($provider->isBanned()) {
            // Every way in closes at once. The status alone only stops the next
            // sign-in - an app already holding a token, or a browser already
            // holding a session, would carry on working until either expired.
            \App\Models\ApiToken::where('user_id', $user->id)->delete();
            if (config('session.driver') === 'database') {
                \DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
            }
        }
        // Audit trail only. There is no "un-banned" state to record - the ban
        // coming off just means the login goes back to active, so that is what
        // this says.
        $this->logActivity(
            $provider->isBanned() ? 'provider_banned' : 'provider_activated',
            'ServiceProvider',
            $provider->id
        );
    }

    /**
     * Side-effects of approving an SP - runs from approveProvider AND from
     * editProvider when status flips to approved.
     *
     * 1. Ensures the SP has a linked User account - reusing their existing
     *    provider account for this address, or creating one.
     * 2. Generates a password-reset token and emails the SP a set-password
     *    link via SpApplicationApprovedEmail.
     *
     * Idempotent - if the SP already has user_id, skips creation. If the
     * mail send fails, logs it and continues (non-fatal).
     */
    protected function finalizeApproval(ServiceProvider $provider): void
    {
        // 1. Ensure the provider has a login of its own.
        //
        // The role is checked, not just the link. Matching on email alone used
        // to find the applicant's *traveller* account and overwrite its
        // user_role, costing them their traveller identity to gain a provider
        // one - and rows linked that way before emails were unique per role are
        // still in the table. A traveller account found here is therefore left
        // exactly as it is and a provider account is used in its place.
        $user = $provider->user_id ? User::find($provider->user_id) : null;

        if ($provider->email && (!$user || (!$user->isServiceProvider() && !$user->isHct()))) {
            $user = User::findByEmailForRoles($provider->email, User::PROVIDER_ROLES)
                ?: User::create([
                    'full_name' => $provider->name,
                    'email'     => $provider->email,
                    'password'  => Str::random(40),
                    'auth_type' => 'email',
                    'user_role' => 'provider',
                ]);
            $provider->forceFill(['user_id' => $user->id])->save();
        }

        // 2. Email the SP a set-password link so they can log in.
        if (!$user || !$user->email) {
            Log::warning('finalizeApproval: SP has no linked user/email; skipping mail', ['provider_id' => $provider->id]);
            return;
        }

        // Nothing to bring back in line: the account's role is 'provider' and
        // stays that way however their types change. This used to copy
        // provider_type onto the user and repair the two when they drifted,
        // which was the cost of storing one fact in two tables.

        // Every type they signed up as, not just the first - a member who joined
        // as both should not be welcomed as only one of them.
        $providerLabel = $provider->typeSentence();
        $contactName = $provider->contact_person ?: $provider->name;
        try {
            if ($user->password_set_at) {
                // The provider already verified their email and set a password
                // during signup (OTP flow) - just tell them they're live.
                $this->sendMail(
                    $user->email,
                    new SpApplicationApprovedEmail($contactName, $providerLabel, null, $provider->types()),
                    'sp_approved:' . $provider->id
                );
            } else {
                // Never completed signup (e.g. an admin-added provider) - include
                // a link so they can set a password and get in.
                $token = Password::createToken($user);
                $setPasswordUrl = route('password.reset', [
                    'token' => $token,
                    'email' => $user->email,
                    // Their traveller account may share this address; the link
                    // must set the password on the provider login it approved.
                    'role' => $user->user_role,
                ]);
                $this->sendMail(
                    $user->email,
                    new SpApplicationApprovedEmail($contactName, $providerLabel, $setPasswordUrl, $provider->types()),
                    'sp_approved:' . $provider->id
                );
            }
        } catch (\Throwable $e) {
            Log::error('SP approval email failed [' . $provider->id . ']: ' . $e->getMessage());
        }
    }

    /**
     * Take a profile picture off the request, if it sent one.
     *
     * Shared by the portal's profile form, which posts everything at once, and
     * the app's photo-only endpoint. Says nothing about the photo when the
     * request says nothing - a save of other fields must not wipe it.
     *
     * Returns an error response, or null when there is nothing wrong.
     */
    protected function applyProviderPhoto(Request $request, array &$data): ?JsonResponse
    {
        if ($request->hasFile('photo')) {
            // Bounded the way the traveller's picture already is. Without this
            // there was nothing between the file bag and the disk: anything at
            // all, at any size, was stored under whatever name it arrived with.
            $validator = Validator::make(['photo' => $request->file('photo')], [
                // 10 MB, as everywhere else a provider sends a photo. Bounding
                // it more tightly than that would start refusing pictures that
                // used to upload - the point here is to keep out what is not an
                // image, not to make members shrink the ones that are.
                'photo' => 'image|mimes:jpg,jpeg,png,webp|max:10240',
            ], [
                'photo.image' => 'Please choose a JPG, PNG or WebP image.',
                'photo.mimes' => 'Please choose a JPG, PNG or WebP image.',
                'photo.max'   => 'The picture must be 10 MB or smaller.',
            ]);
            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()->first()], 422);
            }

            $stored = \App\Services\ImageUploadService::storeUploadedImage(
                $request->file('photo'), 'providers', 600
            );
            if (!$stored) {
                return response()->json(['error' => 'Failed to upload the photo. Use JPG, PNG, or WebP.'], 422);
            }
            $data['photo'] = $stored;
        } elseif ($request->boolean('remove_photo')) {
            $data['photo'] = null;
        }

        return null;
    }

    /**
     * Change just the profile picture.
     *
     * Its own action because the app's profile endpoint is a PUT, and PHP does
     * not parse a multipart body on PUT - and because changing a picture should
     * not mean re-posting the whole profile.
     */
    protected function updateSpPhoto(Request $request): JsonResponse
    {
        [$provider, $err] = $this->resolveApprovedSp();
        if ($err) return $err;

        $data = [];
        if ($errResponse = $this->applyProviderPhoto($request, $data)) {
            return $errResponse;
        }
        if (!array_key_exists('photo', $data)) {
            return response()->json(['error' => 'No photo was sent.'], 422);
        }

        $data['last_updated_by'] = Auth::id();
        $data['last_updated_by_role'] = 'provider';
        $provider->update($data);

        return response()->json([
            'success' => true,
            'provider' => \App\Http\Resources\ProviderAccountResource::make($provider->fresh()),
        ]);
    }

    /**
     * File one more verification document after the application went in.
     *
     * A member who was asked for a permit, or who only had their ID to hand at
     * signup, had no way to send it - the app's Documents screen could add a
     * row to itself and nothing else.
     *
     * Arrives as `documents[]` with `document_labels[]`, exactly as on the
     * application form, so the same helper stores it in the same place under
     * the same rules. A document is a document whenever it turns up.
     */
    protected function addSpDocument(Request $request): JsonResponse
    {
        [$provider, $err] = $this->resolveApprovedSp();
        if ($err) return $err;

        $validator = Validator::make($request->all(), [
            "documents" => "required|array|max:8",
            "documents.*" => "file|mimes:jpg,jpeg,png,pdf|max:2048",
            "document_labels" => "required|array|max:8",
            "document_labels.*" => "string|max:100",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // Same storage as a document filed at signup - same folder, same
        // naming, same rules. A document is a document whenever it turns up.
        $stored = app(AuthService::class)->storeDocuments(
            array_values((array) $request->file('documents', [])),
            (array) $request->input('document_labels', []),
        );
        if (!$stored) {
            return response()->json(["error" => "The document could not be saved."], 422);
        }

        $provider->update([
            'documents' => array_merge((array) $provider->documents, $stored),
            'last_updated_by' => Auth::id(),
            'last_updated_by_role' => 'provider',
        ]);

        return response()->json([
            'success' => true,
            'provider' => \App\Http\Resources\ProviderAccountResource::make($provider->fresh()),
        ]);
    }

    protected function updateSpProfile(Request $request): JsonResponse
    {
        [$provider, $err] = $this->resolveApprovedSp();
        if ($err) return $err;
        $user = Auth::user();

        // Name, email and phones by the same rules HCT edits them under. The
        // email and phone were nullable and the phones allowed 30 characters
        // against 20-character columns, so a blank or long one was a 500.
        [$detailRules, $detailMessages] = $this->providerDetailRules($provider);
        $validator = Validator::make($request->all(), array_merge($detailRules, [
            "name" => "required|string|max:255",
            "contact_person" => "nullable|string|max:255",
            "address" => "nullable|string|max:500",
            "bank_name" => "nullable|string|max:255",
            "bank_ifsc" => "nullable|string|max:20",
            "bank_account_name" => "nullable|string|max:255",
            "bank_account_number" => "nullable|string|max:30",
            "upi" => "nullable|string|max:100",
            "services_offered" => "nullable|array",
            "services_offered.*" => "string|max:100",
            "accommodation_categories" => "nullable|array",
            "accommodation_categories.*" => "string|max:100",
            "vehicle_types" => "nullable|array",
            "vehicle_types.*" => "string|max:100",
            "guide_types" => "nullable|array",
            "guide_types.*" => "string|max:100",
            "activity_types" => "nullable|array",
            "activity_types.*" => "string|max:100",
            // HRP competences - see the add_hrp_competences migration.
            "education_level" => "nullable|string|max:100",
            "education_notes" => "nullable|string|max:1000",
            "english_level" => "nullable|string|max:100",
            "computer_skill_level" => "nullable|string|max:100",
            "work_experience" => "nullable|array",
            "work_experience.*.role" => "nullable|string|max:255",
            "work_experience.*.organisation" => "nullable|string|max:255",
            "work_experience.*.years" => "nullable|string|max:100",
            "work_experience.*.description" => "nullable|string|max:1000",
            "causes_note" => "nullable|string|max:2000",
            "community_note" => "nullable|string|max:2000",
        ]), $detailMessages);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // SP cannot change own status, approval, or audit fields
        $data = $request->only([
            "name", "contact_person", "email", "phone_1", "phone_2",
            "address", "bank_name", "bank_ifsc", "bank_account_name",
            "bank_account_number", "upi",
            // What they offer is read off their rate card, not typed here
            // (ServiceProvider::syncOfferings).
        ]);

        // Competences belong to a regional partner. Silently dropping them for
        // anyone else keeps a non-HRP from stuffing the column via a raw post.
        if ($provider->isRegionalPartner()) {
            $data += $request->only([
                "education_level", "education_notes", "english_level",
                "computer_skill_level", "causes_note", "community_note",
            ]);
            // Only when the save carries it. Written unconditionally, a save
            // that never mentioned work experience emptied it - and the app
            // cannot send the field at all, so a regional partner changing
            // their phone number erased the history HCT approved them on.
            if ($request->has('work_experience')) {
                // Blank rows the repeater leaves behind should not be stored.
                $data['work_experience'] = array_values(array_filter(
                    (array) ($request->input('work_experience') ?: []),
                    fn ($row) => is_array($row) && trim(implode('', array_map('strval', $row))) !== '',
                ));
            }
        }
        if ($err = $this->applyProviderPhoto($request, $data)) {
            return $err;
        }

        $data['last_updated_by'] = $user->id;
        $data['last_updated_by_role'] = 'provider';
        $provider->update($data);

        return response()->json([
            'success' => true,
            'photo'   => $provider->fresh()->photo,
        ]);
    }

    /**
     * Trips the logged-in service provider is attached to. The primary link is
     * TripDayService.service_provider_id (per-day services); for HRPs the
     * tripRegions.hrp_id link is also folded in. Returns one row per trip with
     * the day numbers and the services the SP is providing.
     */
    /**
     * Trip context an assigned provider legitimately needs to prepare: group
     * size, where the guests are coming from, and the pickup/drop points.
     * Deliberately no traveller identity - the portal keeps that from SPs.
     */
    protected function spTripContext(Trip $trip): array
    {
        return [
            'region' => $trip->tripRegions->pluck('region.name')->filter()->unique()->implode(', '),
            'adults' => (int) $trip->adults,
            'children' => (int) $trip->children,
            'infants' => (int) $trip->infants,
            'traveller_origin' => $trip->traveller_origin,
            // The travel table, or the single pickup and drop of an older trip.
            'pickup_location' => $trip->travelLine('inbound') ?: $trip->pickup_location,
            'drop_location' => $trip->travelLine('outbound') ?: $trip->drop_location,
            'notes' => $trip->operations_notes,
        ];
    }

    protected function getSpDashboard(Request $request): JsonResponse
    {
        [$provider, $err] = $this->resolveApprovedSp();
        if ($err) return $err;

        return response()->json(app(ProviderDashboardService::class)->forProvider($provider));
    }

    protected function getSpAssignedTrips(Request $request): JsonResponse
    {
        [$provider, $err] = $this->resolveApprovedSp();
        if ($err) return $err;

        $tripsById = [];

        // 1) Per-day services assigned to this SP.
        $services = TripDayService::where('service_provider_id', $provider->id)
            ->with(['tripDay.trip.tripRegions.region'])
            ->get();
        foreach ($services as $svc) {
            $day = $svc->tripDay;
            $trip = $day?->trip;
            if (!$trip) {
                continue;
            }
            if (!isset($tripsById[$trip->id])) {
                $tripsById[$trip->id] = [
                    'id' => $trip->id,
                    'trip_id' => $trip->trip_id,
                    'trip_name' => $trip->trip_name,
                    'start_date' => $trip->start_date,
                    'end_date' => $trip->end_date,
                    'status' => $trip->status,
                ] + $this->spTripContext($trip) + [
                    '_days' => [],
                    '_services' => [],
                ];
            }
            if ($day->day_number !== null) {
                $tripsById[$trip->id]['_days'][$day->day_number] = true;
            }
            $label = $svc->description ?: ucfirst((string) $svc->service_type);
            $tripsById[$trip->id]['_services'][$label] = true;
        }

        // 1b) Trips that booked an experience of theirs.
        //
        // A host is not pinned to anything - their experience IS the trip - so
        // the day-service query above could never find them. They were invoiced
        // for a trek and shown no trip to go with it.
        // Their experiences reach a trip by two doors, and they write to
        // different tables: the traveller picking one on the site, and HCT
        // dropping one onto a day in the Trip Manager. Looking only at the
        // first meant a host could be invoiced for a trip built in the admin
        // panel and shown no trip to go with the invoice.
        $theirs = Experience::where('owner_provider_id', $provider->id)
            ->orWhere('hlh_id', $provider->id)
            ->pluck('id');

        $hosted = Trip::where(function ($q) use ($theirs) {
            $q->whereIn('id', TripSelectedExperience::whereIn('experience_id', $theirs)
                    ->select('trip_id'))
              ->orWhereIn('id', TripDayExperience::query()
                    ->join('trip_days', 'trip_days.id', '=', 'trip_day_experiences.trip_day_id')
                    ->whereIn('trip_day_experiences.experience_id', $theirs)
                    ->select('trip_days.trip_id'));
        })->with('tripRegions.region', 'selectedExperiences.experience')->get();

        foreach ($hosted as $trip) {
            if (! isset($tripsById[$trip->id])) {
                $tripsById[$trip->id] = [
                    'id' => $trip->id,
                    'trip_id' => $trip->trip_id,
                    'trip_name' => $trip->trip_name,
                    'start_date' => $trip->start_date,
                    'end_date' => $trip->end_date,
                    'status' => $trip->status,
                ] + $this->spTripContext($trip) + [
                    '_days' => [],
                    '_services' => [],
                ];
            }
            // Name the experiences of theirs the trip carries, so the row says
            // why they are on it.
            //
            // Through experienceIds(), not the traveller's table alone. The
            // query above was taught to find a trip built in the admin panel;
            // this loop was not, so the host saw their own trip listed with a
            // dash where the reason should be.
            foreach (Experience::whereIn('id', $trip->experienceIds())->get() as $exp) {
                if ((int) ($exp->owner_provider_id ?: $exp->hlh_id) === (int) $provider->id) {
                    $tripsById[$trip->id]['_services'][$exp->name] = true;
                }
            }
        }

        // 2) HRP-managed regions (if this provider is an HRP). Match on region_id -
        // the provider's region_id is populated at application, whereas hrp_id was
        // never written anywhere, so the old hrp_id match was always empty (#37).
        // hasType, not provider_type: the latter is only the first of the set, so
        // an HLH who is also an HRP would lose every region trip.
        if ($provider->hasType('hrp') && $provider->region_id) {
            $tripRegions = TripRegion::where('region_id', $provider->region_id)
                ->with('trip.tripRegions.region')
                ->get();
            foreach ($tripRegions as $tr) {
                $trip = $tr->trip;
                if (!$trip) {
                    continue;
                }
                if (!isset($tripsById[$trip->id])) {
                    $tripsById[$trip->id] = [
                        'id' => $trip->id,
                        'trip_id' => $trip->trip_id,
                        'trip_name' => $trip->trip_name,
                        'start_date' => $trip->start_date,
                        'end_date' => $trip->end_date,
                        'status' => $trip->status,
                    ] + $this->spTripContext($trip) + [
                        '_days' => [],
                        '_services' => [],
                    ];
                }
                $tripsById[$trip->id]['_services']['Regional Partner (HRP)'] = true;
            }
        }

        $trips = collect($tripsById)->map(function ($t) {
            $days = array_keys($t['_days']);
            sort($days);
            $services = array_keys($t['_services']);
            unset($t['_days'], $t['_services']);
            $t['days'] = $days ? implode(', ', $days) : '';
            $t['services'] = $services ? implode(', ', $services) : '';
            return $t;
        })->sortBy('start_date')->values();

        return response()->json(["trips" => $trips]);
    }

    protected function getProviderTrips(Request $request): JsonResponse
    {
        // Each row in the provider "Trip History" table is a service this SP is
        // attached to on some trip day (via TripDayService.service_provider_id).
        // The blade reads row.service_type and row.trip.{id,trip_id,status,...}.
        $services = TripDayService::where("service_provider_id", $request->provider_id)
            ->with(["tripDay.trip.user", "tripDay:id,trip_id,day_number,date"])
            ->get();

        $rows = $services->map(function ($svc) {
            $trip = optional(optional($svc->tripDay)->trip);
            if (!$trip || !$trip->id) {
                return null;
            }
            return [
                "service_type" => $svc->service_type,
                "description" => $svc->description,
                "day_number" => optional($svc->tripDay)->day_number,
                "date" => optional(optional($svc->tripDay)->date)?->toDateString(),
                "trip" => [
                    "id" => $trip->id,
                    "trip_id" => $trip->trip_id,
                    "trip_name" => $trip->trip_name,
                    "status" => $trip->status,
                    "start_date" => optional($trip->start_date)?->toDateString(),
                    "end_date" => optional($trip->end_date)?->toDateString(),
                    "traveller" => optional($trip->user)->full_name ?: optional($trip->user)->email,
                ],
            ];
        })->filter()->sortByDesc(fn($r) => $r["trip"]["start_date"] ?: "")->values();

        return response()->json(["trips" => $rows, "data" => $rows]);
    }

    protected function getProviderPaymentHistory(Request $request): JsonResponse
    {
        $payments = SpPayment::where("service_provider_id", $request->provider_id)
            ->with(["trip", "entries"])
            ->orderBy("created_at", "desc")
            ->get();
        return response()->json(["payments" => $payments]);
    }

    protected function getTravelerTrips(Request $request): JsonResponse
    {
        $trips = Trip::where("user_id", $request->user_id)
            ->with("tripRegions.region")
            ->orderBy("created_at", "desc")
            ->get();
        return response()->json(["trips" => $trips]);
    }

    protected function getTravelerPaymentHistory(Request $request): JsonResponse
    {
        $payments = TravellerPayment::where("user_id", $request->user_id)
            ->with(["trip", "recorder"])
            ->orderBy("payment_date", "desc")
            ->get();
        return response()->json(["payments" => $payments]);
    }

    protected function getProviderApplications(Request $request): JsonResponse
    {
        $query = ServiceProvider::with("region");

        // Status filter - blank / "all" means no filter; defaults to "pending"
        // because this screen is the SP application inbox.
        $status = $request->get("status", "");
        if (!empty($status) && $status !== "all") {
            $query->where("status", $status);
        }
        // Search across name / email / phone.
        $search = trim((string) $request->get("search", ""));
        if ($search !== "") {
            $query->where(function ($q) use ($search) {
                $q->where("name", "like", "%{$search}%")
                  ->orWhere("email", "like", "%{$search}%")
                  ->orWhere("phone_1", "like", "%{$search}%");
            });
        }

        $applications = $query->orderBy("created_at", "desc")->paginate(config('pagination.admin_per_page', 20));
        return response()->json($applications);
    }

    protected function approveProvider(Request $request): JsonResponse
    {
        $provider = ServiceProvider::findOrFail($request->provider_id);
        $wasApproved = $provider->status === 'approved';

        $provider->update([
            "status" => "approved",
            "approved_at" => $wasApproved ? $provider->approved_at : now(),
            "approved_by" => $wasApproved ? $provider->approved_by : Auth::id(),
        ]);

        // First-time approval → ensure linked user + send set-password email.
        if (!$wasApproved) {
            $this->finalizeApproval($provider->fresh());
        }

        $this->logActivity('provider_approved', 'ServiceProvider', $provider->id, ['first_time' => !$wasApproved]);
        return response()->json(["success" => true]);
    }

    protected function rejectProvider(Request $request): JsonResponse
    {
        $provider = ServiceProvider::findOrFail($request->provider_id);
        $provider->update(["status" => "rejected"]);
        $this->logActivity('provider_rejected', 'ServiceProvider', $provider->id);
        return response()->json(["success" => true]);
    }

    /**
     * Decide what the account behind a provider is allowed to suffer when that
     * provider is removed or deleted.
     *
     * A provider is not always only a provider. Someone can travel with HECO
     * first and sign up to host later, and the account they sign up with reads
     * 'provider' from then on while their trips stay behind it. Reading the
     * role alone therefore misses exactly the case this guards against, and the
     * traveller footprint has to be counted as well.
     *
     * Returns:
     *   keep_login - the account outlives this provider (traveller history or
     *                HCT staff). It must not be deactivated or deleted; it only
     *                loses its provider role.
     *   deletable  - the user row may be physically deleted: provider-only, and
     *                nothing anywhere still points at it. Every reference
     *                checked below is a RESTRICT foreign key, so deleting under
     *                one fails at the database - they are checked up front
     *                rather than discovered as a 500.
     *
     * @return array{keep_login: bool, deletable: bool, reason: ?string}
     */
    protected function providerUserDisposition(?int $userId): array
    {
        if (!$userId) {
            return ['keep_login' => false, 'deletable' => false, 'reason' => null];
        }
        $user = \App\Models\User::find($userId);
        if (!$user) {
            return ['keep_login' => false, 'deletable' => false, 'reason' => null];
        }
        if ($user->isHct()) {
            return ['keep_login' => true, 'deletable' => false, 'reason' => 'account is an HCT staff login'];
        }

        // Traveller-side belongings. Any one of these means a real person still
        // uses this login for something other than hosting.
        $travellerOwned = [
            'trip'    => \App\Models\Trip::where('user_id', $userId)->count(),
            'lead'    => \App\Models\Lead::where('user_id', $userId)->count(),
            'payment' => \App\Models\TravellerPayment::where('user_id', $userId)->count(),
        ];
        $held = array_filter($travellerOwned);

        if ($user->isTraveller() || !empty($held)) {
            return [
                'keep_login' => true,
                'deletable'  => false,
                'reason'     => empty($held)
                    ? 'account is also a traveller'
                    : 'account is also a traveller (' . $this->describeCounts($held) . ')',
            ];
        }

        // Provider-only, but rows that are neither traveller history nor
        // provider inventory can still block the delete. Keeping the (now
        // deactivated) user row is better than destroying their support or
        // chat history to force one through.
        $otherOwned = array_filter([
            'support request' => \App\Models\SupportRequest::where('user_id', $userId)->count(),
            'AI conversation' => \App\Models\AiConversation::where('user_id', $userId)->count(),
        ]);
        if (!empty($otherOwned)) {
            return [
                'keep_login' => false,
                'deletable'  => false,
                'reason'     => 'account still owns ' . $this->describeCounts($otherOwned),
            ];
        }

        return ['keep_login' => false, 'deletable' => true, 'reason' => null];
    }

    /**
     * "2 trips, 1 payment" - for the toast that explains why an account was
     * kept. Keys are singular labels, values their counts.
     */
    protected function describeCounts(array $counts): string
    {
        $parts = [];
        foreach ($counts as $label => $n) {
            $parts[] = $n . ' ' . \Illuminate\Support\Str::plural($label, $n);
        }
        return implode(', ', $parts);
    }

    /**
     * Strip the provider role off an account that is being kept, so the portal
     * stops offering provider screens while the traveller side keeps working.
     * Scoped to the provider role - an HCT login is never rewritten.
     */
    protected function demoteProviderUserToTraveller(int $userId): void
    {
        \App\Models\User::where('id', $userId)
            ->where('user_role', 'provider')
            ->update(['user_role' => 'traveller']);
    }

    /**
     * Delete a provider - the shared body of the single-row and bulk paths;
     * both callers check for HCT admin first.
     *
     * Removal is a real delete, not a status flag. A row kept under a 'removed'
     * status still owns its email, and `unique:service_providers,email` counts
     * it - so a member who was taken off the platform could never apply again,
     * and was told "an application with this email already exists" instead.
     * Nothing is archived here: once the row is gone the address is free and a
     * fresh application behaves like any other.
     *
     * Blocked if any sp_payments rows reference this provider (financial
     * history) - those must be archived by the admin first.
     *
     * Cascades automatically via DB FKs:
     *   - sp_pricing            → cascadeOnDelete
     *   - sp_availability       → cascadeOnDelete
     *   - sp_room_bookings      → cascade via sp_pricing
     *   - trip_day_services     → service_provider_id set NULL (history kept)
     *   - trip_day_services     → sp_pricing_id set NULL via sp_pricing FK
     *
     * The linked user row is deleted only when it belongs to this provider and
     * nothing else - see providerUserDisposition(). A login that is also a
     * traveller's survives, minus its provider role.
     *
     * Returns a blocker rather than throwing, so a bulk caller can skip this
     * provider and carry on with the rest of the selection.
     *
     * @return array{ok: bool, error: ?string, blockers: ?array, user: string, reason: ?string, detached_experiences: int}
     */
    protected function hardDeleteProvider(ServiceProvider $provider): array
    {
        $fail = fn (string $error, ?array $blockers = null) => [
            'ok' => false, 'error' => $error, 'blockers' => $blockers,
            'user' => 'none', 'reason' => null, 'detached_experiences' => 0, 'deleted_experiences' => 0,
        ];

        // Only sp_payments hard-blocks - financial history must be archived
        // separately. Experiences are auto-detached: hlh_id set to NULL (now
        // nullable as of 2026_05_16_140000) and the experience deactivated so
        // it stops appearing in active listings.
        $paymentCount = \App\Models\SpPayment::where('service_provider_id', $provider->id)->count();
        if ($paymentCount > 0) {
            return $fail(
                "Cannot delete - provider has {$paymentCount} payment record(s). Archive those first.",
                ['sp_payments' => $paymentCount]
            );
        }

        $userId = $provider->user_id;
        $providerId = $provider->id;
        $disposition = $this->providerUserDisposition($userId);
        // An experience belongs to the host who runs it. When the host goes,
        // the listing goes with them - it is their homestay, their kitchen, and
        // nobody else can deliver it. Detaching them was leaving hostless rows
        // behind that HCT then had to find and tidy by hand.
        //
        // One kind survives: a listing some traveller's itinerary has already
        // picked up. Deleting that would empty a trip somebody planned, which is
        // the one thing deleteExperience() refuses to do, and it is refused here
        // for the same reason. Those are detached and switched off instead, so
        // the trip keeps its record and the listing tells anyone looking that it
        // is no longer active.
        $hosted = \App\Models\Experience::where('hlh_id', $provider->id)->pluck('id')->all();
        $onTrips = $hosted === [] ? [] : array_values(array_unique(array_merge(
            DB::table('trip_day_experiences')->whereIn('experience_id', $hosted)->pluck('experience_id')->all(),
            DB::table('trip_selected_experiences')->whereIn('experience_id', $hosted)->pluck('experience_id')->all(),
        )));
        $toDelete = array_values(array_diff($hosted, $onTrips));
        $detachedExperiences = count($onTrips);
        $deletedExperiences = count($toDelete);

        \DB::transaction(function () use ($provider, $userId, $disposition, $onTrips, $toDelete) {
            if ($onTrips !== []) {
                \App\Models\Experience::whereIn('id', $onTrips)->update([
                    'hlh_id'    => null,
                    'is_active' => false,
                ]);
            }
            if ($toDelete !== []) {
                // Days, price slabs, add-ons and reviews go with them by FK.
                \App\Models\Experience::whereIn('id', $toDelete)->delete();
            }
            $provider->delete();  // cascades to sp_pricing, sp_availability, sp_room_bookings
            if (!$userId) {
                return;
            }
            if ($disposition['deletable']) {
                \App\Models\User::where('id', $userId)->delete();
                return;
            }
            // service_providers.user_id is nullOnDelete, so the link is already
            // gone. Hand the account back to the traveller side - it keeps its
            // trips and can sign in to the portal, it just stops being a
            // provider. Its email is free for a fresh application either way,
            // because uniqueness is per role.
            $this->demoteProviderUserToTraveller($userId);
            if ($disposition['keep_login']) {
                \App\Models\User::where('id', $userId)->update(['status' => 'active']);
            }
        });

        $userOutcome = 'none';
        if ($userId) {
            $userOutcome = $disposition['deletable']
                ? 'deleted'
                : ($disposition['keep_login'] ? 'kept' : 'orphaned');
        }
        $this->logActivity('provider_deleted', 'ServiceProvider', $providerId);

        return [
            'ok' => true, 'error' => null, 'blockers' => null,
            'user' => $userOutcome,
            'reason' => $disposition['reason'],
            'detached_experiences' => $detachedExperiences,
            'deleted_experiences' => $deletedExperiences,
        ];
    }

    /**
     * Delete one provider. HCT admin only.
     */
    protected function removeProvider(Request $request): JsonResponse
    {
        if (!Auth::user() || !Auth::user()->isHctAdmin()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $provider = ServiceProvider::findOrFail($request->provider_id);
        $result = $this->hardDeleteProvider($provider);

        if (!$result['ok']) {
            return response()->json(array_filter([
                'error'    => $result['error'],
                'blockers' => $result['blockers'],
            ]), 422);
        }

        $message = 'Provider deleted.';
        if ($result['user'] === 'kept') {
            $message .= ' Login kept - ' . $result['reason'] . '.';
        } elseif ($result['user'] === 'orphaned') {
            $message .= ' Login kept (deactivated) - ' . $result['reason'] . '.';
        }
        return response()->json([
            'success' => true,
            'message' => $message,
            'user'    => $result['user'],
            'detached_experiences' => $result['detached_experiences'],
        ]);
    }

    /**
     * Bulk delete. Each provider goes through the same blocker and account
     * checks as the single-row path; a blocked one is named in the summary and
     * the rest still go through.
     */
    protected function bulkRemoveProviders(Request $request): JsonResponse
    {
        if (!Auth::user() || !Auth::user()->isHctAdmin()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $ids = $this->bulkIds($request);
        if (empty($ids)) {
            return response()->json(['error' => 'No providers selected'], 422);
        }

        $deleted = 0;
        $keptLogins = [];
        $blocked = [];
        foreach (ServiceProvider::whereIn('id', $ids)->get() as $provider) {
            $name = $provider->name;
            $result = $this->hardDeleteProvider($provider);
            if (!$result['ok']) {
                $blocked[] = $name . ' - ' . $result['error'];
                continue;
            }
            if (in_array($result['user'], ['kept', 'orphaned'], true)) {
                $keptLogins[] = $name;
            }
            $deleted++;
        }

        $msg = $deleted . ' provider(s) deleted';
        if (!empty($keptLogins)) {
            $msg .= '. Login kept: ' . implode(', ', $keptLogins);
        }
        if (!empty($blocked)) {
            $msg .= '. Blocked: ' . implode('; ', $blocked);
        }
        return response()->json([
            'success'     => true,
            'message'     => $msg,
            'deleted'     => $deleted,
            'kept_logins' => count($keptLogins),
            'blocked'     => count($blocked),
        ]);
    }

    // ===========================
    // REGION MANAGEMENT
    // ===========================

    protected function getRegionsList(Request $request): JsonResponse
    {
        $query = Region::withCount("experiences");

        if ($request->filled("search")) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where("name", "like", "%{$search}%")
                  ->orWhere("country", "like", "%{$search}%")
                  ->orWhere("continent", "like", "%{$search}%");
            });
        }
        if ($request->filled("continent")) {
            $query->where("continent", $request->continent);
        }
        if ($request->filled("country")) {
            $query->where("country", $request->country);
        }
        if ($request->filled("status") && $request->status !== "") {
            $query->where("is_active", $request->status);
        }

        $query->orderBy("continent")->orderBy("country")->orderBy("sort_order");

        // List view opts into pagination; the cascading-filter dropdown builder
        // (buildRegionMap) calls this without the flag and needs the full set.
        if ($request->boolean("paginate")) {
            $regions = $query->paginate(config('pagination.admin_per_page', 20));
            return response()->json([
                "data" => $regions->items(),
                "pagination" => [
                    "current_page" => $regions->currentPage(),
                    "last_page" => $regions->lastPage(),
                    "total" => $regions->total(),
                    "per_page" => $regions->perPage(),
                ],
            ]);
        }

        $regions = $query->get();
        return response()->json(["data" => $regions]);
    }

    protected function saveRegion(Request $request): JsonResponse
    {
        $rules = [
            "name" => [
                "required", "string", "max:255",
                \Illuminate\Validation\Rule::unique("regions", "name")->ignore($request->region_id),
            ],
            "continent" => "required|string|max:100",
            "country" => "required|string|max:100",
            "image" => "nullable|file|mimes:jpg,jpeg,png,webp|max:6144",
        ];

        $validator = Validator::make($request->all(), $rules, [
            "name.unique" => "A region with this name already exists.",
            "image.mimes" => "Please choose a JPG, PNG or WEBP image.",
            "image.max"   => "The image must be 6 MB or smaller.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $data = [
            "name" => $request->name,
            "slug" => Str::slug($request->name),
            "description" => $request->description,
            "continent" => $request->continent,
            "country" => $request->country,
            "latitude" => $request->latitude,
            "longitude" => $request->longitude,
            "external_url" => $request->external_url,
            "is_active" => $request->boolean("is_active", true),
        ];

        // Anchor points (map markers) - accept a JSON string or an array; the
        // model casts to array. Only overwrite when the field is present (#25).
        if ($request->has("anchor_points")) {
            $anchors = $request->input("anchor_points");
            if (is_string($anchors)) {
                $decoded = json_decode($anchors, true);
                $anchors = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
            }
            $data["anchor_points"] = is_array($anchors) ? array_values($anchors) : null;
        }

        // sort_order - allow reordering on UPDATE too (was create-only, #25).
        if ($request->filled("sort_order")) {
            $data["sort_order"] = (int) $request->sort_order;
        }

        $isNew = !$request->filled("region_id");
        $region = $isNew ? new Region() : Region::findOrFail($request->region_id);
        $oldImage = $region->image;

        // Image upload - stored year/month-wise + resized (ImageUploadService, #25).
        if ($request->hasFile("image")) {
            $path = \App\Services\ImageUploadService::storeUploadedImage($request->file("image"), 'regions', 1200);
            if (!$path) {
                return response()->json(["error" => "Could not process the image. Please try a different file."], 422);
            }
            $data["image"] = $path;
        }

        if ($isNew && !isset($data["sort_order"])) {
            $data["sort_order"] = Region::max("sort_order") + 1;
        }

        $region->fill($data)->save();

        // Delete the replaced image only after the new one is safely stored.
        if (!empty($data["image"]) && $oldImage && $oldImage !== $data["image"]) {
            \App\Services\ImageUploadService::deleteLocal($oldImage);
        }

        $this->logActivity('region_saved', 'Region', $region->id, [
            'name' => $region->name, 'created' => $isNew,
        ]);
        return response()->json([
            "success" => $isNew ? "Region created successfully" : "Region updated successfully",
            "region" => $region,
        ]);
    }

    protected function toggleRegion(Request $request): JsonResponse
    {
        $region = Region::findOrFail($request->region_id);
        $region->update(["is_active" => !$region->is_active]);
        return response()->json(["success" => "Region " . ($region->is_active ? "activated" : "deactivated")]);
    }

    protected function deleteRegion(Request $request): JsonResponse
    {
        $region = Region::findOrFail($request->region_id);

        // Experiences are the obvious tie, but not the only one: a trip records
        // the regions it visits and a partner records the region they work in,
        // and neither has a foreign key to stop the row vanishing underneath it.
        // Taking the region away would leave an HRP's dashboard and a traveller's
        // itinerary pointing at a number with nothing behind it.
        $blockers = array_filter([
            'experience'      => $region->experiences()->count(),
            'trip'            => TripRegion::where('region_id', $region->id)->distinct('trip_id')->count('trip_id'),
            'service partner' => ServiceProvider::where('region_id', $region->id)->count(),
        ]);

        if ($blockers) {
            $parts = [];
            foreach ($blockers as $what => $n) {
                $parts[] = $n . ' ' . $what . ($n === 1 ? '' : 's');
            }
            return response()->json([
                "error" => "This region is still used by " . implode(', ', $parts)
                    . ". Deactivate it instead, or move them to another region first.",
            ], 422);
        }

        $region->delete();
        return response()->json(["success" => "Region deleted"]);
    }

    // ===========================
    // CURRENCY MANAGEMENT
    // ===========================

    protected function getCurrenciesList(Request $request): JsonResponse
    {
        $query = Currency::query();

        if ($request->filled("search")) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where("name", "like", "%{$search}%")
                  ->orWhere("code", "like", "%{$search}%")
                  ->orWhere("symbol", "like", "%{$search}%");
            });
        }
        if ($request->filled("status")) {
            $query->where("is_active", $request->status);
        }

        $currencies = $query->orderBy("sort_order")->paginate(config('pagination.admin_per_page', 20));
        return response()->json([
            "data" => $currencies->items(),
            "pagination" => [
                "current_page" => $currencies->currentPage(),
                "last_page" => $currencies->lastPage(),
                "total" => $currencies->total(),
                "per_page" => $currencies->perPage(),
            ],
        ]);
    }

    protected function saveCurrency(Request $request): JsonResponse
    {
        $rules = [
            "code" => "required|string|size:3",
            "name" => "required|string|max:100",
            "symbol" => "required|string|max:10",
            "rate_to_usd" => "required|numeric|min:0.000001",
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $data = [
            "code" => strtoupper($request->code),
            "name" => $request->name,
            "symbol" => $request->symbol,
            "locale" => $request->locale ?? "en-US",
            "flag" => $request->flag ?? "",
            "rate_to_usd" => $request->rate_to_usd,
            "is_active" => $request->is_active ? true : false,
            "sort_order" => $request->sort_order ?? 0,
        ];

        if ($request->filled("currency_id")) {
            $currency = Currency::findOrFail($request->currency_id);
            $currency->update($data);
            return response()->json(["success" => "Currency updated"]);
        }

        // Check for duplicate code
        if (Currency::where("code", $data["code"])->exists()) {
            return response()->json(["error" => "Currency code already exists"], 422);
        }

        Currency::create($data);
        return response()->json(["success" => "Currency added"]);
    }

    protected function toggleCurrency(Request $request): JsonResponse
    {
        $currency = Currency::findOrFail($request->currency_id);
        $currency->update(["is_active" => !$currency->is_active]);
        return response()->json(["success" => "Currency " . ($currency->is_active ? "activated" : "deactivated")]);
    }

    protected function deleteCurrency(Request $request): JsonResponse
    {
        $currency = Currency::findOrFail($request->currency_id);
        if (in_array($currency->code, ["USD", "INR"])) {
            return response()->json(["error" => "Cannot delete base currencies (USD, INR)"], 422);
        }
        $currency->delete();
        return response()->json(["success" => "Currency deleted"]);
    }

    // ===========================
    // EXPERIENCE & RP MANAGEMENT
    // ===========================

    protected function getExperiencesList(Request $request): JsonResponse
    {
        $query = Experience::with(["region", "hlh", "days"]);
        if ($request->filled("search")) {
            $search = $request->search;
            $query->where("name", "like", "%{$search}%");
        }
        if ($request->filled("region_id")) {
            $query->where("region_id", $request->region_id);
        }
        if ($request->filled("type")) {
            $query->where("type", $request->type);
        }
        if ($request->filled("difficulty")) {
            $query->where("difficulty_level", $request->difficulty);
        }
        // One Status filter covering both axes, so HCT does not need a separate
        // page to find what is waiting on them:
        //   "1" / "0"                    → live or switched off
        //   draft|pending|approved|...   → where it stands in review
        //
        // They stay separate columns because they answer different questions -
        // an approved listing switched off for the season is not "pending".
        if ($request->filled("status")) {
            $status = (string) $request->status;
            if (in_array($status, ["0", "1"], true)) {
                $query->where("is_active", (bool) $status);
            } elseif (in_array($status, ["draft", "pending", "approved", "rejected"], true)) {
                $status === "pending"
                    ? $query->pending()      // includes a live listing with a parked edit
                    : $query->where("approval_status", $status);
            }
        }

        $experiences = $query->orderBy("sort_order")->paginate(config('pagination.admin_per_page', 20));

        return response()->json([
            "experiences" => $experiences->items(),
            "data" => $experiences->items(),
            "pagination" => [
                "current_page" => $experiences->currentPage(),
                "last_page" => $experiences->lastPage(),
                "total" => $experiences->total(),
                "per_page" => $experiences->perPage(),
            ],
        ]);
    }

    /**
     * A slug nobody else is using, built from the name.
     *
     * Two hosts may perfectly well both run a "Village Walk", and the slug is
     * only a URL key - but the column is unique, so the second one to file it
     * hit the constraint and the provider was shown a raw SQL error and told
     * "Server error". The name stays exactly as they typed it; the key counts
     * itself up.
     */
    protected function uniqueExperienceSlug(string $from, $ignoreId = null): string
    {
        $base = Str::slug($from) ?: 'experience';
        $slug = $base;

        for ($suffix = 2; ; $suffix++) {
            $taken = Experience::where('slug', $slug)
                ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->exists();

            if (! $taken) {
                return $slug;
            }
            $slug = "{$base}-{$suffix}";
        }
    }

    protected function saveExperience(Request $request): JsonResponse
    {
        if ($err = $this->validateExperiencePhotos($request)) {
            return $err;
        }

        // An empty set of boxes has to be sayable. A form with none ticked
        // posts nothing at all, which reads as "not sent" and keeps what was
        // stored, so the forms send one blank entry instead. The blanks go
        // here, before validation, so the month rules judge real months only
        // and what is left - an empty list - is what gets written.
        foreach (['best_seasons', 'available_months', 'restricted_months', 'unavailable_months', 'osp_services'] as $list) {
            if (is_array($request->input($list))) {
                $request->merge([$list => array_values(array_filter(
                    $request->input($list),
                    fn ($value) => $value !== null && $value !== '',
                ))]);
            }
        }

        // Which category the stay rules below judge. A save that does not
        // mention it - the admin form before it had the box, or any partial
        // update - means the listing is still what it was, and reading the
        // request alone took every such stay for an outing and refused it for
        // having no per-person price.
        $category = $request->has('category')
            ? $request->input('category')
            : ($request->filled('id') ? Experience::whereKey($request->input('id'))->value('category') : null);
        $isStay = $category === Experience::CATEGORY_STAY;

        // A draft is a half-finished listing kept for later - the client's
        // reason being that "many users won't have all the information or
        // photos ready in one session". Demanding a full field set in order to
        // store one defeats the point, so a draft insists only on the name:
        // without it the provider cannot find their own draft again. Nothing is
        // published or reviewed off a draft, and submitting for review still
        // validates in full.
        $isDraft = $request->input('approval_status') === 'draft';
        $unlessDraft = fn (string $rules) => $isDraft
            ? str_replace('required', 'nullable', $rules)
            : $rules;

        $validator = Validator::make($request->all(), [
            "id"                => "nullable|integer|exists:experiences,id",
            // Where the listing stands. Admin-only - the provider path strips
            // it further down - but it reaches $data unread otherwise, and a
            // typo would be written to the column as-is.
            "approval_status"   => "nullable|in:draft,pending,approved,rejected",
            "name"              => "required|string|max:255",
            "region_id"         => $unlessDraft("required|integer|exists:regions,id"),
            // Relaxed for a draft like everything else around it. The comment
            // above says a draft insists only on the name; this rule did not,
            // so an admin parking a half-finished listing was refused for a
            // host they had not chosen yet. The column is nullable, and a
            // draft is never live - nothing reads it until it is published.
            // The provider app files through saveSpExperience(), which stamps
            // the host from the signed-in provider and is untouched by this.
            "hlh_id"            => $unlessDraft("required|integer|exists:service_providers,id"),
            "type"              => $unlessDraft("required|string|max:100"),
            // Which of the three structural categories this is - it decides
            // which fields the form even shows. Nullable so rows created before
            // categories existed can still be saved by HCT.
            "category"          => "nullable|string|max:120",
            "short_description" => $unlessDraft("required|string|max:500"),
            // A stay has no duration. It is sold by the night, and both forms
            // that offer one - the app's and the portal's - leave the whole
            // section out for this category. Demanding it here meant a stay
            // could be filled in completely and still be refused for a field
            // nobody was shown, which no member could act on.
            "duration_type"     => $isStay
                ? "nullable|in:less_than_day,single_day,multi_day"
                : $unlessDraft("required|in:less_than_day,single_day,multi_day"),
            // Capacity of an experiential stay - the client's "no of rooms, no
            // guests". Distinct from group_size_max, which is the largest party
            // this experience will take rather than what the place sleeps.
            "total_rooms"       => "nullable|integer|min:1|max:500",
            "total_guests"      => "nullable|integer|min:1|max:2000",
            "room_rates"        => "nullable|array|max:40",
            // The other three collections had no rule at all, so a string in
            // place of a list read as "sent, and empty" and quietly deleted the
            // itinerary or the price grid it was meant to replace.
            "price_slabs"       => "nullable|array|max:20",
            "experience_days"   => "nullable|array|max:60",
            "experience_days.*.title" => "nullable|string|max:255",
            "experience_days.*.short_description" => "nullable|string|max:2000",
            "experience_days.*.day_number" => "nullable|integer|min:1|max:365",
            "gallery"           => "nullable|array|max:30",
            // Columns these overflowed straight into the driver.
            "long_description"  => "nullable|string|max:65000",
            "area"              => "nullable|string|max:255",
            "duration_hours"    => "nullable|numeric|min:0|max:999.99",
            "duration_days"     => "nullable|integer|min:0|max:365",
            "duration_nights"   => "nullable|integer|min:0|max:365",
            "group_size_min"    => "nullable|integer|min:0|max:2000",
            "group_size_max"    => "nullable|integer|min:0|max:2000|gte:group_size_min",
            "age_min"           => "nullable|integer|min:0|max:120",
            "age_max"           => "nullable|integer|min:0|max:120|gte:age_min",
            "altitude_min"      => "nullable|integer|min:-500|max:9000",
            "altitude_max"      => "nullable|integer|min:-500|max:9000|gte:altitude_min",
            "price_slabs.*.price_per_person" => "nullable|numeric|min:0|max:9999999.99",
            "room_rates.*.price" => "nullable|numeric|min:0|max:9999999.99",
            "room_rates.*.occupancy" => "nullable|string|max:100",
            "room_rates.*.meal_plan" => "nullable|string|max:100",
            "addons"            => "nullable|array|max:20",
            "addons.*.name"     => "nullable|string|max:150",
            "addons.*.description" => "nullable|string|max:1000",
            "addons.*.price"    => "nullable|numeric|min:0",
            "addons.*.price_unit"  => "nullable|string|max:50",

            // The rest of what a listing carries. Every one of these is written
            // straight to its column, and a column with no rule over it is a
            // 500 waiting to happen: a time that is not a time, a cost too big
            // for decimal(10,2), or a season list longer than the varchar(255)
            // it is encoded into, all reached the driver and came back as a
            // crash the member could make no sense of.
            // The four grades every form offers. The column is a varchar, so
            // anything else was stored as written and then matched no filter.
            "difficulty_level"  => "nullable|in:easy,moderate,challenging,extreme",
            "start_time"        => "nullable|date_format:H:i,H:i:s",
            "end_time"          => "nullable|date_format:H:i,H:i:s",
            "accommodation_category" => "nullable|string|max:50",
            // Stored JSON-encoded in a varchar(255), so the cap is on how many
            // rather than how long each one is.
            "best_seasons"        => "nullable|array|max:12",
            "best_seasons.*"      => "string|max:30",
            // Months are month numbers, not names: the admin form's checkboxes
            // post 1–12 as form strings and the app sends them as integers, so
            // the rule has to accept both - `integer` reads a numeric string
            // the same way it reads a number.
            "available_months"    => "nullable|array|max:12",
            "available_months.*"  => "integer|between:1,12",
            "restricted_months"   => "nullable|array|max:12",
            "restricted_months.*" => "integer|between:1,12",
            "unavailable_months"  => "nullable|array|max:12",
            "unavailable_months.*" => "integer|between:1,12",
            "seasonality_notes" => "nullable|string|max:1000",
            // Where it starts and where it ends.
            "start_latitude"    => "nullable|numeric|between:-90,90",
            "start_longitude"   => "nullable|numeric|between:-180,180",
            "end_latitude"      => "nullable|numeric|between:-90,90",
            "end_longitude"     => "nullable|numeric|between:-180,180",
            // decimal(10,2), every one.
            "base_cost_per_person" => "nullable|numeric|min:0|max:99999999.99",
            "cost_accommodation"   => "nullable|numeric|min:0|max:99999999.99",
            "cost_logistics"       => "nullable|numeric|min:0|max:99999999.99",
            "cost_guide"           => "nullable|numeric|min:0|max:99999999.99",
            "cost_activities"      => "nullable|numeric|min:0|max:99999999.99",
            "cost_other"           => "nullable|numeric|min:0|max:99999999.99",
            "single_supplement"    => "nullable|numeric|min:0|max:99999999.99",
            "price_currency"       => "nullable|string|size:3",
            "markup_percent"       => "nullable|numeric|min:0|max:100",
            // What the price covers, and what the ground is like.
            "includes_accommodation"   => "nullable|boolean",
            "includes_meals_breakfast" => "nullable|boolean",
            "includes_meals_lunch"     => "nullable|boolean",
            "includes_meals_dinner"    => "nullable|boolean",
            "includes_guide"           => "nullable|boolean",
            "includes_transport"       => "nullable|boolean",
            "trekking_required"        => "nullable|boolean",
            "road_seasonal_closure"    => "nullable|boolean",
            "osps_involved"            => "nullable|boolean",
        ], [
            "name.required"              => "Please enter an experience name.",
            "region_id.required"         => "Please choose a region.",
            "region_id.exists"           => "The selected region is invalid.",
            // Says what to do, not just what is wrong: with no active host on
            // the platform the dropdown is empty, and this is the only thing
            // that tells the admin one has to be added and activated first.
            "hlh_id.required"            => "No provider selected. An experience must belong to an active provider - add and activate one first.",
            "hlh_id.exists"              => "The selected provider no longer exists.",
            "type.required"              => "Please choose an experience type.",
            "short_description.required" => "Please write a short description.",
            "duration_type.required"     => "Please choose a duration type.",
        ]);

        // Nothing goes on sale at nothing.
        //
        // Filling only the five required boxes published a live, bookable
        // listing at ₹0.00 - it appeared on the explore page with no price and
        // priced at zero inside a trip. The same happened on an edit: clearing
        // the slab rows on a listing that was already selling set its headline
        // price to 0 and left it up.
        //
        // Drafts are exempt: a draft is a half-finished thing by definition,
        // and a price is one of the things somebody comes back to add.
        $validator->after(function ($v) use ($request, $isDraft, $isStay) {
            if ($isDraft) {
                return;
            }

            // An experiential stay is sold by the room, so its price lives in
            // the occupancy x meal-plan grid and nowhere else - it has no
            // per-person figure at all, and asking it for one refused every
            // stay a host tried to publish.
            if ($isStay) {
                $priced = collect((array) $request->input('room_rates', []))
                    ->contains(fn ($row) => is_array($row) && (float) ($row['price'] ?? 0) > 0);
                // The stored rates count only when this save leaves them
                // alone. A save that sends the list replaces it, so an emptied
                // list published a stay whose every rate it was deleting.
                if (! $priced && ! $request->has('room_rates') && $request->filled('id')) {
                    $priced = ExperienceRoomRate::where('experience_id', $request->input('id'))
                        ->where('price', '>', 0)->exists();
                }
                if (! $priced) {
                    $v->errors()->add('room_rates',
                        'This stay has no room rate. Add at least one room and its price per night before publishing it - or save it as a draft for now.');
                }
                return;
            }

            // A slab counts only if it is kept, and the code that keeps them
            // wants a party size as well as a price: min_persons >= 1 && price
            // > 0. Counting on the price alone let a payload with no
            // min_persons through - the guard saw a priced listing, the saver
            // threw the row away, and the listing reached HCT's review queue
            // with a headline price of zero and an answer of "success".
            $slabs = 0;
            foreach ((array) $request->input('price_slabs', []) as $row) {
                if (is_array($row)
                    && (int) ($row['min_persons'] ?? 0) >= 1
                    && (float) ($row['price_per_person'] ?? 0) > 0) {
                    $slabs++;
                }
            }

            $headline = (float) $request->input('base_cost_per_person', 0);
            $components = 0;
            foreach (['cost_accommodation', 'cost_logistics', 'cost_guide',
                      'cost_activities', 'cost_other'] as $part) {
                $components += (float) $request->input($part, 0);
            }

            // An edit that says nothing about pricing leaves the stored price
            // alone, so what is already there counts. Only a save that would
            // leave the listing at zero is refused.
            $stored = $request->filled('id')
                ? (float) (Experience::whereKey($request->input('id'))->value('base_cost_per_person') ?? 0)
                : 0.0;
            $sendsPricing = $request->has('price_slabs') || $request->has('base_cost_per_person');

            if ($slabs === 0 && $headline <= 0 && $components <= 0 && ($sendsPricing || $stored <= 0)) {
                $v->errors()->add('base_cost_per_person',
                    'This experience has no price. Add a cost per person, a price slab, or the cost breakdown before publishing it - or save it as a draft for now.');
            }
        });

        // Field names as the form labels them. Without these a rule that has no
        // hand-written message above reads as "The hlh id field is required",
        // which names a column rather than anything on the page.
        $validator->setAttributeNames([
            "name" => "Experience name",
            "region_id" => "Region",
            "hlh_id" => "HLH Provider",
            "type" => "Experience type",
            "category" => "Category",
            "short_description" => "Short description",
            "long_description" => "Full description",
            "duration_type" => "Duration type",
            "duration_hours" => "Duration (hours)",
            "duration_days" => "Duration (days)",
            "duration_nights" => "Duration (nights)",
            "difficulty_level" => "Difficulty",
            "total_rooms" => "Number of rooms",
            "total_guests" => "Number of guests",
            "base_cost_per_person" => "Cost per person",
            "markup_percent" => "HECO margin %",
            "price_currency" => "Currency",
            "group_size_min" => "Minimum group size",
            "group_size_max" => "Maximum group size",
            "start_latitude" => "Start latitude",
            "start_longitude" => "Start longitude",
            "end_latitude" => "End latitude",
            "end_longitude" => "End longitude",
        ]);

        // EVERY reason, not just the first. One at a time meant an admin who
        // had left four boxes empty saved four times to be told four things,
        // and each attempt looked like the same refusal.
        if ($validator->fails()) {
            $reasons = array_values(array_unique($validator->errors()->all()));

            // `error` stays the first reason, the shape every existing caller
            // already reads - the provider app among them. The heading and the
            // full list are additions, so a caller that ignores them behaves
            // exactly as it did.
            return response()->json([
                "error" => $reasons[0],
                "error_title" => $isDraft
                    ? "This draft could not be saved."
                    : "This experience cannot be published yet.",
                "reasons" => $reasons,
            ], 422);
        }

        // Which providers may host is decided by the form's dropdown, which
        // lists active HLHs only. There is no second check here: this action is
        // HCT-only, so the only way to post anything else is an HCT user going
        // round their own form.
        $data = $request->except(["_token", "save_experience", "experience_days", "gallery", "price_slabs"]);

        if ($request->hasFile("card_image")) {
            $stored = \App\Services\ImageUploadService::storeUploadedImage($request->file("card_image"), "experiences", 1200);
            if ($stored) {
                $data["card_image"] = $stored;
            } else {
                return response()->json(["error" => "Failed to upload card image. Use JPG, PNG, or WebP."], 422);
            }
        } elseif ($request->boolean("remove_card_image")) {
            // Taking the photo down is its own instruction. A blank card_image
            // cannot say it: the field is absent on every partial save too, and
            // reading that as "clear it" would wipe the photo on any edit.
            $data["card_image"] = null;
        } else {
            unset($data["card_image"]);
        }

        // Handle JSON fields (gallery handled separately below - it's both an
        // existing-paths JSON string AND new multipart uploads).
        foreach (["best_seasons", "available_months", "restricted_months", "unavailable_months", "osp_services", "seasonal_price_variation"] as $jsonField) {
            if (isset($data[$jsonField]) && is_string($data[$jsonField])) {
                $data[$jsonField] = json_decode($data[$jsonField], true);
            }
        }

        // Seasonal price variation now comes from the friendly row editor
        // (label + % change) rather than a raw JSON textarea. Keep only rows the
        // admin actually named, and store the % as a clean number.
        if (isset($data["seasonal_price_variation"]) && is_array($data["seasonal_price_variation"])) {
            $data["seasonal_price_variation"] = array_values(array_filter(array_map(function ($row) {
                if (!is_array($row)) return null;
                $label = trim((string) ($row["label"] ?? ""));
                if ($label === "") return null;
                return [
                    "label" => $label,
                    "adjustment_percent" => (float) ($row["adjustment_percent"] ?? 0),
                ];
            }, $data["seasonal_price_variation"]))) ?: null;
        }

        // An empty box is "no margin", not a number. A browser never posts the
        // empty string - ConvertEmptyStringsToNull gets there first - but an
        // API client posting "" reached the decimal cast and 500'd on it.
        if (array_key_exists("markup_percent", $data) && trim((string) $data["markup_percent"]) === "") {
            $data["markup_percent"] = null;
        }

        if (!empty($data["slug"])) {
            $data["slug"] = $this->uniqueExperienceSlug($data["slug"], $request->input('id'));
        } elseif (!empty($data["name"])) {
            $data["slug"] = $this->uniqueExperienceSlug($data["name"], $request->input('id'));
        }

        // Per-person price slabs by group size (req 3.2). Normalize the posted rows to
        // a {min_persons => price_per_person} map (deduped, sorted, only valid rows).
        $slabs = [];
        foreach ((array) $request->input('price_slabs', []) as $row) {
            // A blank entry is how a form says "this list is empty" - it has no
            // fields to read, and reaching into it as an array was a 500.
            if (! is_array($row)) continue;
            $mp = (int) ($row['min_persons'] ?? 0);
            $pp = (float) ($row['price_per_person'] ?? 0);
            if ($mp >= 1 && $pp > 0) $slabs[$mp] = $pp;
        }
        ksort($slabs);

        // Headline base_cost_per_person: when slabs are set, the cheapest
        // per-person (the "from" price on cards) and the calculator's fallback;
        // otherwise the component breakdown, for listings priced that way.
        //
        // Only recomputed when this save actually carries pricing. A save that
        // says nothing about it - the app's, when the provider only fixed a
        // typo, or a category whose form has no costing section - used to fall
        // to the sum of five absent components and write 0, so a live listing
        // lost its "from" price to a wording change.
        $existingSlabs = $request->filled('id')
            ? Experience::find($request->input('id'))?->priceSlabs()->pluck('price_per_person')->all() ?? []
            : [];
        $sendsCosts = (bool) array_filter([
            $data['cost_accommodation'] ?? null, $data['cost_logistics'] ?? null,
            $data['cost_guide'] ?? null, $data['cost_activities'] ?? null,
            $data['cost_other'] ?? null,
        ]);
        $componentSum = (float) ($data["cost_accommodation"] ?? 0)
            + (float) ($data["cost_logistics"] ?? 0)
            + (float) ($data["cost_guide"] ?? 0)
            + (float) ($data["cost_activities"] ?? 0)
            + (float) ($data["cost_other"] ?? 0);

        if (!empty($slabs)) {
            $data["base_cost_per_person"] = min($slabs);
        } elseif ($request->has('price_slabs') && $existingSlabs) {
            // The slabs were sent and cleared out - the price goes with them,
            // down to the components where the same save priced it that way.
            // A flat zero here took a listing the validator had just accepted
            // for its components off sale at nothing.
            $data["base_cost_per_person"] = $componentSum;
        } elseif ($existingSlabs) {
            $data["base_cost_per_person"] = min(array_map('floatval', $existingSlabs));
        } elseif ($sendsCosts || !$request->filled('id')) {
            $data["base_cost_per_person"] = $componentSum;
        }

        // A box left alone is not an instruction to store nothing.
        //
        // The browser posts every field on the page, filled or not, and
        // ConvertEmptyStringsToNull turns each untouched one into null. Most
        // columns take that happily. The money ones do not: they were built
        // `decimal(10,2) default 0`, which in MySQL is NOT NULL, so an admin
        // who opened Costing and left one box empty got
        // "Column 'cost_accommodation' cannot be null" and a 500 - for a box
        // they had never touched, on a form of eighty-five fields where
        // leaving most alone is the normal case. This is what the client was
        // hitting; it is not the missing column it looked like from outside.
        //
        // Dropping the key rather than writing a zero is deliberate: on a
        // create the column's own default applies, and on an edit the stored
        // value is left alone instead of being quietly reset.
        foreach ($data as $column => $value) {
            if ($value === null && $this->columnRefusesNull('experiences', $column)) {
                unset($data[$column]);
            }
        }

        // One save, all of it or none of it.
        //
        // The day cards, slabs, rooms and add-ons are replaced by deleting the
        // lot and writing them back one row at a time. Without a transaction a
        // failure part-way - one over-long title is enough - left the itinerary
        // half-deleted while the provider was told the save had failed, and on
        // a create it left a stranded listing counting against their allowance.
        DB::beginTransaction();
        try {

        if ($request->filled("id")) {
            $experience = Experience::findOrFail($request->id);
            $experience->update($data);
        } else {
            $experience = Experience::create($data);
        }

        // The gallery is the photos to keep plus any newly uploaded ones.
        //
        // Which photos to keep comes from the caller when they say so, and that
        // is the only way to remove one - this read the stored column instead,
        // so a gallery could only ever grow. Sending nothing still leaves the
        // stored set alone, since most saves do not touch photos at all.
        $storedGallery = $experience->gallery ?? [];
        if (is_string($storedGallery)) {
            $storedGallery = json_decode($storedGallery, true) ?: [];
        }
        $keptGallery = $this->galleryToKeep($request) ?? $storedGallery;

        $newPaths = [];
        foreach ((array) $request->file("gallery", []) as $galleryFile) {
            if ($galleryFile) {
                $stored = \App\Services\ImageUploadService::storeUploadedImage($galleryFile, "experiences", 1200);
                if ($stored) $newPaths[] = $stored;
            }
        }
        if ($newPaths || $keptGallery !== $storedGallery) {
            $experience->update(["gallery" => array_values(array_merge($keptGallery, $newPaths))]);
        }

        // Day-wise itinerary. Replaced ONLY when the caller sent it - these used
        // to be deleted and rebuilt unconditionally, so any save that omitted
        // them wiped the itinerary. That is no longer a rare edge: per-category
        // forms omit whole sections by design (an experiential stay has no
        // day-by-day plan), and the mobile API can post a partial update too.
        if ($request->has('experience_days')) {
            $experience->days()->delete();
            foreach ((array) $request->input('experience_days', []) as $idx => $dayData) {
                if (! is_array($dayData)) continue;
                $experience->days()->create([
                    'day_number' => $dayData['day_number'] ?? ($idx + 1),
                    'title' => $dayData['title'] ?? null,
                    'short_description' => $dayData['short_description'] ?? null,
                    'start_time' => $dayData['start_time'] ?? null,
                    'end_time' => $dayData['end_time'] ?? null,
                    // Always a list. The column is cast to array and every
                    // reader - the admin table, the detail page, the app -
                    // iterates it, so a string stored here takes those screens
                    // down rather than showing one odd row.
                    'inclusions' => $this->normaliseInclusions($dayData['inclusions'] ?? []),
                    'sort_order' => $idx,
                ]);
            }
        }

        // Per-person price slabs (req 3.2) - same rule, same reason.
        if ($request->has('price_slabs')) {
            $experience->priceSlabs()->delete();
            foreach ($slabs as $mp => $pp) {
                $experience->priceSlabs()->create(['min_persons' => $mp, 'price_per_person' => $pp]);
            }
        }

        // An experiential stay's occupancy × meal-plan grid. Same rule again:
        // only replaced when the caller actually sent it.
        if ($request->has('room_rates')) {
            $experience->roomRates()->delete();
            $seen = [];
            foreach ((array) $request->input('room_rates', []) as $idx => $rate) {
                if (! is_array($rate)) continue;
                $occupancy = trim((string) ($rate['occupancy'] ?? ''));
                $mealPlan = trim((string) ($rate['meal_plan'] ?? ''));
                $price = $rate['price'] ?? '';
                if ($occupancy === '' || $mealPlan === '' || $price === '') continue;

                // The grid must have one answer per cell; a repeated pair would
                // make the price ambiguous, so the first one entered wins.
                $cell = $occupancy . '|' . $mealPlan;
                if (isset($seen[$cell])) continue;
                $seen[$cell] = true;

                $experience->roomRates()->create([
                    'occupancy' => $occupancy,
                    'meal_plan' => $mealPlan,
                    'price' => $price,
                    'sort_order' => $idx,
                ]);
            }
        }

        // Optional extras hung off this experience.
        if ($request->has('addons')) {
            $experience->addons()->delete();
            $seenAddons = [];
            foreach ((array) $request->input('addons', []) as $idx => $addon) {
                if (! is_array($addon)) continue;
                $name = trim((string) ($addon['name'] ?? ''));
                if ($name === '') continue; // blank repeater rows are not add-ons
                // One name, one extra - the same rule the rate card keeps.
                $key = mb_strtolower($name);
                if (isset($seenAddons[$key])) continue;
                $seenAddons[$key] = true;

                $experience->addons()->create([
                    'name' => $name,
                    'description' => $addon['description'] ?? null,
                    'price' => ($addon['price'] ?? '') === '' ? null : $addon['price'],
                    'price_unit' => $addon['price_unit'] ?? null,
                    'is_active' => filter_var($addon['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'sort_order' => $idx,
                ]);
            }
        }

        DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return response()->json([
            "success" => true,
            // days too: the reply claimed an empty itinerary on every save.
            "experience" => $experience->load(['days', 'priceSlabs', 'addons', 'roomRates']),
        ]);
    }

    protected function disableExperience(Request $request): JsonResponse
    {
        $experience = Experience::findOrFail($request->id);

        // The switch is not the approval. Turned on for a pending listing it
        // changed nothing a traveller sees, yet read as "approved", and HECO
        // waited for a listing nobody had approved.
        if ($experience->approval_status !== 'approved') {
            return response()->json([
                "error" => match ($experience->approval_status) {
                    'draft'    => "{$experience->name} is still a draft. Open it and press Save Experience to publish it.",
                    'rejected' => "{$experience->name} was rejected. Open it and press Approve to publish it.",
                    default    => "{$experience->name} is not approved yet. Open it and press Approve - that switches it on too.",
                },
            ], 422);
        }

        // Taking one down needs no permission; putting one back up does. An
        // experience is hosted - it is somebody's homestay, somebody's kitchen -
        // and one with no host is a listing a traveller can book from nobody.
        //
        // That state is reachable: deleting a provider empties hlh_id on every
        // experience it hosted and switches them off in the same breath. Off is
        // where they should stay until HCT gives them a new host, and this
        // toggle was the one door that let them back on with the column still
        // empty. The form cannot produce it - its dropdown lists approved HLHs
        // and hlh_id is required - so this is the only place to hold the line.
        if (! $experience->is_active) {
            $hlh = $experience->hlh_id ? ServiceProvider::find($experience->hlh_id) : null;

            if (! $hlh) {
                return response()->json([
                    "error" => "This experience has no host. Assign it to an HLH - edit it and choose one - before publishing it.",
                ], 422);
            }
            if ($hlh->status !== "approved") {
                return response()->json([
                    "error" => "Its host, {$hlh->name}, is not approved. Approve that provider, or give the experience to another HLH, before publishing it.",
                ], 422);
            }
            if (! $hlh->hasType("hlh")) {
                return response()->json([
                    "error" => "Its host, {$hlh->name}, is not an HLH. An experience is hosted by an HLH; assign one before publishing it.",
                ], 422);
            }
        }

        $experience->update(["is_active" => !$experience->is_active]);
        return response()->json(["success" => true, "is_active" => $experience->is_active]);
    }

    /**
     * Remove a listing outright.
     *
     * Deactivating was the only thing HCT could do, which is right for a
     * listing travellers have booked and wrong for one filed by mistake: a
     * duplicate or a test row stayed on the list forever, only greyed out.
     *
     * A listing any trip has picked up is refused rather than deleted. Those
     * two tables carry no cascade - pulling the row out from under them would
     * either fail at the driver or leave a trip pointing at nothing, and the
     * itinerary is somebody's holiday. Everything else about a listing (its
     * days, price slabs, room rates, add-ons and reviews) cascades away with
     * it, as those tables declare.
     *
     * Photos on disk are left alone. Deleting a file cannot be undone, and one
     * shared with another row would take that row's picture with it.
     */
    protected function deleteExperience(Request $request): JsonResponse
    {
        $experience = Experience::findOrFail($request->id);

        $onTrips = DB::table('trip_day_experiences')->where('experience_id', $experience->id)->count()
            + DB::table('trip_selected_experiences')->where('experience_id', $experience->id)->count();

        if ($onTrips > 0) {
            return response()->json([
                "error" => "This experience is on {$onTrips} " . ($onTrips === 1 ? 'itinerary' : 'itineraries')
                    . ". Deactivate it instead so those trips keep their record.",
            ], 422);
        }

        $name = $experience->name;
        $experience->delete();

        return response()->json(["success" => true, "deleted" => true, "name" => $name]);
    }

    // ===================================================================
    // SP-AUTHORED EXPERIENCES
    //
    // An experience hangs off the host that runs it, so only a provider acting
    // as an HLH (homestay/lodge host) authors them - alongside HCT, who keeps
    // full control from the admin side. Ownership lives on
    // experiences.owner_provider_id, so a host can only ever see and touch
    // their own rows. A provider that is only an HRP or only an OSP is
    // excluded: a regional partner and a service supplier feed services into
    // an experience, they do not host one. Note a provider may be several
    // types at once, so this asks hasType() rather than reading provider_type.
    // ===================================================================

    /** Resolve the caller as an approved host, or return the error response. */
    protected function resolveExperienceAuthor(): array
    {
        [$sp, $err] = $this->resolveApprovedSp();
        if ($err) return [null, $err];

        if (!$sp->isHost()) {
            return [null, response()->json([
                'error' => 'Only homestay/lodge hosts can publish experiences.',
            ], 403)];
        }
        return [$sp, null];
    }

    /** The caller's own experience by id, or an error response. */
    protected function resolveOwnExperience(int $id, ServiceProvider $sp): array
    {
        // Whose it is, asked the way the rest of the system asks it: the author
        // if there is one, otherwise the host who delivers it. Asking only for
        // the author locked a host out of the listing HCT had typed in for them.
        // Widening it is safe because a host's edit to a live listing is parked
        // for review rather than applied, so HECO still approves every change.
        $experience = Experience::find($id);
        $owner = (int) ($experience?->owner_provider_id ?: $experience?->hlh_id);
        if (!$experience || $owner !== (int) $sp->id) {
            return [null, response()->json(['error' => 'Not your experience.'], 403)];
        }
        return [$experience, null];
    }

    /**
     * How many listings a provider may create for itself.
     *
     * A bad-faith signup could otherwise bury HCT's review queue, so
     * self-service creation is capped. The limit lives in settings rather than
     * in code so HCT can lift it for a genuinely large provider without a
     * deploy, and 0 (or a blank setting) means no cap at all.
     */
    protected function listingCap(string $key): int
    {
        $value = Setting::getValue($key, 10);
        return is_numeric($value) ? (int) $value : 10;
    }

    /**
     * Refuse a NEW listing once the cap is reached. Editing an existing row is
     * never blocked, and HCT is never capped - the cap exists to protect them.
     *
     * Rejected listings are deliberately not counted by the callers. An
     * experience cannot be deleted at all (it may sit inside a booked trip, so
     * it is only ever hidden), which would otherwise let ten refusals lock a
     * provider out for good. Leaving rejections uncounted still bounds what
     * reaches HCT, because a rejected row only returns to the queue by being
     * edited and resubmitted - at which point it is pending, and counts again.
     */
    protected function listingCapError(string $key, int $current, string $noun): ?JsonResponse
    {
        $cap = $this->listingCap($key);
        if ($cap <= 0 || $current < $cap) {
            return null;
        }
        return response()->json([
            'error' => "You have reached the limit of {$cap} {$noun}. "
                     . "Please contact HECO if you need to list more.",
        ], 422);
    }

    /**
     * The hosts and service providers a regional partner oversees.
     *
     * The client's brief: "HRPs should have a dashboard listing all HLHs and
     * OSPs within their region so they can oversee local development." It is
     * READ-ONLY on purpose - no document gives an HRP approval powers, and MVP
     * doc 8.2.1 keeps their MVP role to coordination rather than decisions.
     *
     * Scoped to the partner's own region, and to approved providers only: a
     * pending applicant has not been vetted by HCT yet and is not yet theirs to
     * oversee. Bank details and documents are deliberately not returned - an
     * HRP coordinates these providers, they do not administer them.
     */
    protected function getHrpRegionProviders(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveApprovedSp();
        if ($err) return $err;

        if (!$sp->isRegionalPartner()) {
            return response()->json([
                'error' => 'Only regional partners oversee a region.',
            ], 403);
        }

        if (!$sp->region_id) {
            return response()->json(['success' => true, 'region' => null, 'providers' => []]);
        }

        $providers = ServiceProvider::where('region_id', $sp->region_id)
            ->where('status', 'approved')
            ->where('id', '!=', $sp->id)
            ->orderBy('name')
            ->get()
            ->filter(fn ($p) => $p->isHost() || $p->suppliesServices())
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'contact_person' => $p->contact_person,
                'email' => $p->email,
                'phone_1' => $p->phone_1,
                'types' => $p->types(),
                'type_labels' => $p->typeLabels(),
                'experience_categories' => $p->experience_categories ?: [],
                'service_categories' => $p->service_categories ?: [],
            ])
            ->values();

        return response()->json([
            'success' => true,
            'region' => $sp->region?->only(['id', 'name', 'country']),
            'providers' => $providers,
        ]);
    }

    protected function getSpExperiences(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveExperienceAuthor();
        if ($err) return $err;

        $experiences = Experience::ownedBy($sp->id)
            ->with(['region', 'priceSlabs', 'days', 'roomRates', 'addons'])
            ->orderByDesc('id')
            ->get();

        // The host's own costs are theirs to read back and edit. What HECO adds
        // on top of them is not: a host cannot set it, and telling them the
        // number tells them HECO's margin on their own listing.
        $experiences->each->makeHidden('markup_percent');

        return response()->json(['success' => true, 'experiences' => $experiences]);
    }

    /**
     * Operational periods as a clean list of {start, end} rows.
     *
     * Accepts the rows the form posts, and still accepts a JSON string so a
     * project saved before the date-row editor existed keeps its data.
     */
    protected function normalisePeriods(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value)) {
            return [];
        }

        $periods = [];
        foreach ($value as $row) {
            $start = is_array($row) ? trim((string) ($row['start'] ?? '')) : '';
            $end   = is_array($row) ? trim((string) ($row['end'] ?? '')) : '';
            if ($start === '' && $end === '') {
                continue;
            }
            $periods[] = ['start' => $start ?: null, 'end' => $end ?: null];
        }

        return $periods;
    }

    /**
     * A day's inclusions as a clean list of non-empty strings.
     *
     * The column is cast to array and every reader iterates it, so anything
     * else stored here breaks a whole screen rather than one row. Comma-
     * separated text is accepted because that is what a plain form field or an
     * import naturally sends.
     */
    protected function normaliseInclusions(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($item) => is_scalar($item) ? trim((string) $item) : '',
            $value,
        ), fn ($item) => $item !== ''));
    }

    protected function saveSpExperience(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveExperienceAuthor();
        if ($err) return $err;

        $existing = null;
        if ($request->filled('id')) {
            [$existing, $ownErr] = $this->resolveOwnExperience((int) $request->id, $sp);
            if ($ownErr) return $ownErr;
        }

        if (!$existing) {
            $capErr = $this->listingCapError(
                'max_experiences_per_provider',
                Experience::ownedBy($sp->id)->where('approval_status', '!=', 'rejected')->count(),
                'experiences',
            );
            if ($capErr) return $capErr;
        }

        // Ownership is never taken from the client. Only a host reaches this
        // line - resolveExperienceAuthor() above answers 403 to anyone else -
        // so the host is always this provider. The branch that used to let a
        // non-host name the host it runs at could not be reached, and read as
        // though OSPs authored experiences, which they do not.
        $request->merge([
            'owner_provider_id' => $sp->id,
            // Not $sp->provider_type: that accessor returns the FIRST of the
            // set a partner holds, so a host who is also an OSP was recorded as
            // owning their own experience as an OSP. Only a host reaches this
            // line - resolveExperienceAuthor() answers 403 to everyone else -
            // so the owner of an experience is a host, always.
            'owner_type'        => 'hlh',
            'hlh_id'            => $sp->id,
        ]);

        // Fields only HCT controls - a provider must not be able to reorder the
        // catalogue, publish itself, or stamp its own approval.
        foreach ([
            'sort_order', 'approval_status', 'approved_at', 'approved_by', 'rejection_reason',
            // What HECO adds on top is HECO's to decide. A host setting
            // their own margin would be setting the traveller's price.
            'markup_percent',
            'pending_changes', 'pending_submitted_at', 'pending_submitted_by',
        ] as $field) {
            $request->request->remove($field);
        }

        // Revising an experience that is already live: park the edit and leave
        // the approved version selling untouched until HCT reviews it.
        if ($existing && $existing->approval_status === 'approved') {
            // Uploads cannot live in a JSON column, so store them now and park
            // the resulting paths. The live row's photos are left alone until
            // the revision is approved.
            if ($err = $this->stashExperienceUploads($request, $existing)) {
                return $err;
            }

            // Complete the revision from the listing it revises, then park it.
            //
            // A save that mentions only what changed used to be parked as-is,
            // and the payload was not validated until HCT pressed Approve -
            // which then failed, forever. The provider had been told their
            // change was queued, HCT could only reject it, and the listing sat
            // in the queue with no way out. Filling the gaps from the live row
            // makes a partial revision both complete and answerable.
            $revision = $this->experiencePayload($request);
            foreach ($this->copyableExperienceAttributes($existing) as $field => $value) {
                if (! array_key_exists($field, $revision)) {
                    $revision[$field] = $value;
                }
            }

            $existing->update([
                'pending_changes'      => $revision,
                'pending_submitted_at' => now(),
                'pending_submitted_by' => Auth::id(),
            ]);

            $this->announceExperience($existing, $sp);

            return response()->json([
                'success' => true,
                'pending_changes' => true,
                'message' => 'Your changes are with HECO for review. The live version stays available until then.',
            ]);
        }

        // Nothing live to protect - a new experience, or one still pending, a
        // draft, or rejected.
        //
        // "Save as draft" keeps it out of HCT's queue entirely: the client's
        // reason is that "many users won't have all the information or photos
        // ready in one session", so a half-finished listing must be storable
        // without asking anyone to review it. A draft is never submitted, so it
        // carries no submitted_at/by - those record an actual submission.
        //
        // Note this branch is only reached when nothing is live. Editing an
        // APPROVED listing always parks as a revision above, which is right: a
        // member should not be able to pull a selling listing back into a draft.
        $asDraft = $request->boolean('save_as_draft');

        $request->merge([
            'approval_status' => $asDraft ? 'draft' : 'pending',
            'is_active'       => false,
        ]);

        if (!$asDraft) {
            $request->merge([
                'submitted_at' => now(),
                'submitted_by' => Auth::id(),
            ]);
        }

        $response = $this->saveExperience($request);

        // A draft is nobody's work but the member's own, so it announces
        // nothing. A submission is: until now it joined the queue in silence
        // and was found only by someone opening that page on the off chance.
        if (! $asDraft && $response->getStatusCode() === 200) {
            $saved = json_decode($response->getContent(), true)['experience']['id'] ?? null;
            if ($saved && $experience = Experience::find($saved)) {
                $this->announceExperience($experience, $sp);
            }
        }

        return $response;
    }

    /**
     * Tell HCT a listing is waiting on them.
     *
     * Sent for a new submission and for a revision of a live one alike: both
     * are a review somebody has to do, and neither said anything before.
     */
    private function announceExperience(Experience $experience, ServiceProvider $provider): void
    {
        $this->sendMail(
            Setting::getValue('site_email') ?: 'info@heco.eco',
            new AdminNewExperienceEmail(
                $experience->fresh(['region']),
                $provider->contact_person ?: ($provider->name ?: 'Partner'),
            ),
            'admin_new_experience:' . $experience->id,
        );
    }

    /**
     * Move any uploaded photos into storage and replace them on the request
     * with their stored paths, so a parked revision carries paths rather than
     * files. Returns an error response if an upload was rejected.
     */
    /**
     * The stored photos a save says to keep, or null when it says nothing.
     *
     * Only an array counts. `$request->has('gallery')` will not do: has() looks
     * at the file bag too, and a browser posts an empty `gallery[]` file part
     * whenever the form has a file input and nothing was chosen - so every
     * ordinary save looked like "keep none of them" and emptied the column.
     * Files are how photos are ADDED; this list is only about what stays.
     */
    protected function galleryToKeep(Request $request): ?array
    {
        $gallery = $request->input('gallery');
        if (! is_array($gallery)) {
            return null;
        }

        // Only paths this site actually stores, and only under /uploads. The
        // keep-list is whatever the caller sends back, so an absolute URL was
        // written into the column verbatim - binding a listing's photos to one
        // build's host, and letting any address at all be presented as the
        // member's own photo.
        return array_values(array_filter(
            $gallery,
            fn ($path) => is_string($path)
                && str_starts_with($path, '/uploads/')
                && ! str_contains($path, '..'),
        ));
    }

    /**
     * Check the photos before anything is written.
     *
     * Only the file bag is handed to the validator. `gallery` names both the
     * paths a save keeps and the files it adds, and Request::all() merges the
     * two - so a rule on `gallery.*` would judge a kept path as though it were
     * an upload. Feeding it the files alone keeps the two apart.
     *
     * Until this ran, a photo that was not an image was dropped without a word:
     * the member was told the save worked and the picture simply never showed.
     */
    protected function validateExperiencePhotos(Request $request): ?JsonResponse
    {
        $validator = Validator::make([
            'card_image' => $request->file('card_image'),
            'gallery'    => $request->file('gallery'),
        ], [
            'card_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240',
            'gallery'    => 'nullable|array|max:30',
            'gallery.*'  => 'image|mimes:jpg,jpeg,png,webp|max:10240',
        ], [
            'card_image.image' => 'The card photo must be a JPG, PNG or WebP image.',
            'card_image.mimes' => 'The card photo must be a JPG, PNG or WebP image.',
            'card_image.max'   => 'The card photo must be 10 MB or smaller.',
            'gallery.max'      => 'An experience can carry up to 30 photos.',
            'gallery.*.image'  => 'Every gallery photo must be a JPG, PNG or WebP image.',
            'gallery.*.mimes'  => 'Every gallery photo must be a JPG, PNG or WebP image.',
            'gallery.*.max'    => 'Each gallery photo must be 10 MB or smaller.',
        ]);

        return $validator->fails()
            ? response()->json(['error' => $validator->errors()->first()], 422)
            : null;
    }

    protected function stashExperienceUploads(Request $request, Experience $existing): ?JsonResponse
    {
        if ($err = $this->validateExperiencePhotos($request)) {
            return $err;
        }

        if ($request->hasFile('card_image')) {
            $stored = \App\Services\ImageUploadService::storeUploadedImage(
                $request->file('card_image'), 'experiences', 1200
            );
            if (!$stored) {
                return response()->json(['error' => 'Failed to upload the card image. Use JPG, PNG, or WebP.'], 422);
            }
            $request->request->set('card_image', $stored);
            // Drop the upload itself: Request::all() merges the file bag over
            // the input bag, so leaving it here would put an UploadedFile -
            // not the path - into the JSON payload.
            $request->files->remove('card_image');
        } elseif ($request->boolean('remove_card_image')) {
            // Parked like any other change - the live listing keeps its photo
            // until HCT accepts the revision.
            $request->request->set('card_image', null);
        }

        // The photos to keep, as the caller listed them, plus any new uploads.
        // Falling back to the live row means a save that says nothing about
        // photos leaves them alone.
        $gallery = $this->galleryToKeep($request) ?? ($existing->gallery ?? []);
        if (is_string($gallery)) {
            $gallery = json_decode($gallery, true) ?: [];
        }
        foreach ((array) $request->file('gallery', []) as $file) {
            if (!$file) continue;
            $stored = \App\Services\ImageUploadService::storeUploadedImage($file, 'experiences', 1200);
            if ($stored) $gallery[] = $stored;
        }
        $request->files->remove('gallery');
        $request->request->set('gallery', array_values($gallery));

        return null;
    }

    /**
     * The submitted experience fields, as stored in `pending_changes` and
     * replayed through saveExperience() on approval. Ownership and review
     * columns are excluded - those are decided at replay time, not by whatever
     * was posted.
     */
    /**
     * What a revision inherits from the listing it revises.
     *
     * Identity, ownership, the review trail and the parked payload itself
     * belong to the row that holds them; everything else is the listing, and a
     * revision that did not mention a field means to keep it.
     */
    protected function copyableExperienceAttributes(Experience $experience): array
    {
        return collect($experience->getAttributes())
            ->except([
                'id', 'slug', 'created_at', 'updated_at',
                'owner_provider_id', 'owner_type', 'hlh_id',
                'approval_status', 'is_active', 'sort_order',
                'submitted_at', 'submitted_by',
                'approved_at', 'approved_by', 'rejection_reason',
                'pending_changes', 'pending_submitted_at', 'pending_submitted_by',
                // Photos are parked by stashExperienceUploads, which has
                // already decided what the revision carries.
                'card_image', 'gallery',
            ])
            ->map(fn ($value, $key) => $experience->getAttribute($key))
            ->all();
    }

    protected function experiencePayload(Request $request): array
    {
        // Read the POST bag directly rather than $request->except(): all()
        // merges in uploaded files, and Request memoises that conversion, so a
        // file would survive here even after being removed - and an
        // UploadedFile cannot be stored in a JSON column.
        $payload = $request->request->all();

        foreach ([
            '_token', 'save_sp_experience', 'id',
            'owner_provider_id', 'owner_type',
            'approval_status', 'is_active', 'sort_order',
            'submitted_at', 'submitted_by',
            'approved_at', 'approved_by', 'rejection_reason',
            'pending_changes', 'pending_submitted_at', 'pending_submitted_by',
        ] as $field) {
            unset($payload[$field]);
        }

        return $payload;
    }

    protected function toggleSpExperience(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveExperienceAuthor();
        if ($err) return $err;
        [$experience, $ownErr] = $this->resolveOwnExperience((int) $request->id, $sp);
        if ($ownErr) return $ownErr;

        // Visibility is the provider's to control only once HCT has approved -
        // otherwise this would be a way to publish unreviewed content.
        if ($experience->approval_status !== 'approved') {
            return response()->json([
                'error' => 'This experience is still under review by HECO.',
            ], 422);
        }

        $experience->update(['is_active' => !$experience->is_active]);
        return response()->json(['success' => true, 'is_active' => $experience->is_active]);
    }

    // ── HCT review of provider-authored experiences ──────────────────────

    protected function getPendingExperiences(Request $request): JsonResponse
    {
        $rows = Experience::pending()
            ->with([
                'ownerProvider:id,name,provider_types',
                'region:id,name',
                'submitter:id,full_name,email',
            ])
            ->orderBy('submitted_at', 'desc')
            ->paginate(config('pagination.admin_per_page', 20));

        return response()->json([
            'rows' => $rows->items(),
            'pagination' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
                'per_page' => $rows->perPage(),
            ],
        ]);
    }

    protected function approveExperience(Request $request): JsonResponse
    {
        // Rejected counts too - see Experience::scopeAwaitingDecision. A host
        // who fixes what was wrong has to be able to get a yes afterwards.
        $experience = Experience::awaitingDecision()->findOrFail($request->id);

        // A revision of a live experience: replay the parked payload through
        // the normal save path so slug, headline price, days and price slabs
        // are all derived exactly as they would be on any other save.
        if ($experience->hasPendingChanges()) {
            $parked = $experience->pending_changes;

            $replay = Request::create('/ajax', 'POST', array_merge(
                $parked,
                ['id' => $experience->id],
            ));
            $replay->setUserResolver($request->getUserResolver());

            $result = $this->saveExperience($replay);
            if ($result->getStatusCode() !== 200) {
                return $result;
            }

            // saveExperience only takes photos as uploaded files; a parked
            // revision carries already-stored paths, so apply those by hand.
            $media = [];
            if (!empty($parked['card_image'])) {
                $media['card_image'] = $parked['card_image'];
            }
            if (!empty($parked['gallery'])) {
                $media['gallery'] = (array) $parked['gallery'];
            }

            $experience->refresh()->update($media + [
                'approval_status'      => 'approved',
                'is_active'            => true,
                'approved_at'          => now(),
                'approved_by'          => Auth::id(),
                'rejection_reason'     => null,
                'pending_changes'      => null,
                'pending_submitted_at' => null,
                'pending_submitted_by' => null,
            ]);

            $this->announceExperienceApproved($experience->fresh(['region']));

            return response()->json(['success' => true]);
        }

        $experience->update([
            'approval_status'  => 'approved',
            'is_active'        => true,
            'approved_at'      => now(),
            'approved_by'      => Auth::id(),
            'rejection_reason' => null,
        ]);

        $this->announceExperienceApproved($experience->fresh(['region']));

        return response()->json(['success' => true]);
    }

    /**
     * Tell the member their listing is live.
     *
     * A rate card has said this since it existed. An experience is the larger
     * piece of work and said nothing: it simply began selling, and the only
     * way to learn that was to open the app and look.
     */
    private function announceExperienceApproved(Experience $experience): void
    {
        $provider = $experience->owner_provider_id
            ? ServiceProvider::find($experience->owner_provider_id)
            : null;
        if (! $provider || ! $provider->email) {
            Log::warning('experience approved: no provider email to write to', [
                'experience_id' => $experience->id,
            ]);
            return;
        }

        $this->sendMail(
            $provider->email,
            new ExperienceApprovedEmail(
                $provider->contact_person ?: ($provider->name ?: 'Partner'),
                $experience,
            ),
            'experience_approved:' . $experience->id,
        );
    }

    protected function rejectExperience(Request $request): JsonResponse
    {
        $request->validate([
            'id' => 'required|integer',
            'reason' => 'nullable|string|max:500',
        ]);

        $experience = Experience::pending()->findOrFail($request->id);

        // Discarding a revision leaves the approved version exactly as it was -
        // it never stopped selling, so there is nothing to restore.
        if ($experience->hasPendingChanges()) {
            $experience->update([
                'pending_changes'      => null,
                'pending_submitted_at' => null,
                'pending_submitted_by' => null,
                'rejection_reason'     => $request->input('reason') ?: null,
            ]);

            return response()->json(['success' => true, 'kept_live' => true]);
        }

        $experience->update([
            'approval_status'  => 'rejected',
            'is_active'        => false,
            'approved_at'      => now(),
            'approved_by'      => Auth::id(),
            'rejection_reason' => $request->input('reason') ?: null,
        ]);

        return response()->json(['success' => true]);
    }

    protected function deleteSpExperience(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveExperienceAuthor();
        if ($err) return $err;
        [$experience, $ownErr] = $this->resolveOwnExperience((int) $request->id, $sp);
        if ($ownErr) return $ownErr;

        // A listing that has been live may already sit inside booked
        // itineraries, so it is deactivated rather than pulled out from under a
        // trip. One that never was - a draft, or a listing still waiting on
        // review - is in nobody's itinerary and is removed outright.
        //
        // Deactivating was the only path before, and an unapproved listing is
        // already inactive: the host pressed Delete, was told it worked, and
        // watched it stay on the list.
        if ($experience->approval_status === 'approved') {
            $experience->update(['is_active' => false]);

            return response()->json(['success' => true, 'hidden' => true]);
        }

        $experience->delete();

        return response()->json(['success' => true, 'deleted' => true]);
    }

    protected function getRegenerativeProjects(Request $request): JsonResponse
    {
        $query = RegenerativeProject::with("region");
        if ($request->filled("region_id")) {
            $query->where("region_id", $request->region_id);
        }
        if ($request->filled("status")) {
            $query->where("is_active", $request->boolean("status"));
        }
        if ($request->filled("search")) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where("name", "like", "%{$s}%")->orWhere("short_description", "like", "%{$s}%");
            });
        }
        $projects = $query->orderBy("name")->paginate(config('pagination.admin_per_page', 20));
        return response()->json([
            "data" => $projects->items(),
            "pagination" => [
                "current_page" => $projects->currentPage(),
                "last_page" => $projects->lastPage(),
                "total" => $projects->total(),
                "per_page" => $projects->perPage(),
            ],
        ]);
    }

    protected function saveRegenerativeProject(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "name" => "required|string|max:255",
            // A project belongs to no region; one saved with a region keeps it.
            "region_id" => "nullable|exists:regions,id",
            "action_type" => "required|string|max:255",
            "short_description" => "required|string",
            "impact_unit" => "required|string|max:255",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // Photos, judged on the file bag alone - see validateExperiencePhotos
        // for why `gallery` cannot be validated off Request::all().
        $photos = Validator::make([
            "main_image" => $request->file("main_image"),
            "gallery"    => $request->file("gallery"),
        ], [
            "main_image" => "nullable|image|mimes:jpg,jpeg,png,webp|max:10240",
            "gallery"    => "nullable|array|max:30",
            "gallery.*"  => "image|mimes:jpg,jpeg,png,webp|max:10240",
        ]);
        if ($photos->fails()) {
            return response()->json(["error" => $photos->errors()->first()], 422);
        }

        $data = $request->except(["_token", "save_regenerative_project", "id", "project_id", "gallery"]);

        if ($request->hasFile("main_image")) {
            $stored = \App\Services\ImageUploadService::storeUploadedImage($request->file("main_image"), "regenerative_projects", 1200);
            if ($stored) {
                $data["main_image"] = $stored;
            } else {
                return response()->json(["error" => "Failed to upload main image. Use JPG, PNG, or WebP."], 422);
            }
        } else {
            unset($data["main_image"]);
        }

        if (isset($data["fallback_for_regions"]) && is_string($data["fallback_for_regions"])) {
            $data["fallback_for_regions"] = json_decode($data["fallback_for_regions"], true);
        }

        // The form posts these as rows of two dates. A repeater always leaves
        // an empty row behind, and a row with neither date says nothing.
        foreach (["active_periods", "paused_periods"] as $periodField) {
            if (!array_key_exists($periodField, $data)) {
                continue;
            }
            $data[$periodField] = $this->normalisePeriods($data[$periodField]);
        }

        // Same reason as on the experience form: a box left alone arrives as
        // null, and a column built NOT NULL with a default refuses it. The
        // required ones are caught by the validator above; these are the
        // others, like measurement_frequency, that nobody is asked for.
        foreach ($data as $column => $value) {
            if ($value === null && $this->columnRefusesNull('regenerative_projects', $column)) {
                unset($data[$column]);
            }
        }

        $editId = $request->input("project_id", $request->input("id"));
        if ($editId) {
            $project = RegenerativeProject::findOrFail($editId);
            $project->update($data);
        } else {
            $project = RegenerativeProject::create($data);
        }

        // Append newly uploaded gallery images (same pattern as saveExperience).
        $existingGallery = $project->gallery ?? [];
        if (is_string($existingGallery)) {
            $existingGallery = json_decode($existingGallery, true) ?: [];
        }
        $newPaths = [];
        foreach ((array) $request->file("gallery", []) as $galleryFile) {
            if ($galleryFile) {
                $stored = \App\Services\ImageUploadService::storeUploadedImage($galleryFile, "regenerative_projects", 1200);
                if ($stored) $newPaths[] = $stored;
            }
        }
        if (!empty($newPaths)) {
            $project->update(["gallery" => array_values(array_merge($existingGallery, $newPaths))]);
        }

        return response()->json(["success" => true, "project" => $project]);
    }

    protected function disableRegenerativeProject(Request $request): JsonResponse
    {
        $id = $request->input("project_id", $request->input("id"));
        $project = RegenerativeProject::findOrFail($id);
        $project->update(["is_active" => !$project->is_active]);
        return response()->json(["success" => true, "is_active" => $project->is_active]);
    }

    // ===========================
    // BULK DELETE HANDLERS
    // ===========================

    /**
     * Normalise an "ids" payload (array or comma string) to an array of ints.
     */
    protected function bulkIds(Request $request): array
    {
        $ids = $request->input("ids", []);
        if (is_string($ids)) {
            $ids = array_filter(explode(",", $ids));
        }
        return array_values(array_unique(array_map("intval", (array) $ids)));
    }

    protected function bulkDeleteExperiences(Request $request): JsonResponse
    {
        $ids = $this->bulkIds($request);
        if (empty($ids)) {
            return response()->json(["error" => "No items selected"], 422);
        }
        // No soft-delete trait on Experience; mirror the single "disable" action.
        $count = Experience::whereIn("id", $ids)->update(["is_active" => false]);
        return response()->json(["success" => true, "message" => "{$count} experience(s) deactivated"]);
    }

    protected function bulkDeleteRegenerativeProjects(Request $request): JsonResponse
    {
        $ids = $this->bulkIds($request);
        if (empty($ids)) {
            return response()->json(["error" => "No items selected"], 422);
        }
        $count = RegenerativeProject::whereIn("id", $ids)->update(["is_active" => false]);
        return response()->json(["success" => true, "message" => "{$count} project(s) deactivated"]);
    }

    protected function bulkDeleteRegions(Request $request): JsonResponse
    {
        $ids = $this->bulkIds($request);
        if (empty($ids)) {
            return response()->json(["error" => "No items selected"], 422);
        }
        $deleted = 0;
        $skipped = [];
        foreach (Region::whereIn("id", $ids)->withCount("experiences")->get() as $region) {
            if ($region->experiences_count > 0) {
                $skipped[] = $region->name;
                continue;
            }
            $region->delete();
            $deleted++;
        }
        $msg = "{$deleted} region(s) deleted";
        if (!empty($skipped)) {
            $msg .= ". Skipped (have experiences): " . implode(", ", $skipped);
        }
        return response()->json(["success" => true, "message" => $msg]);
    }

    protected function bulkDeleteCurrencies(Request $request): JsonResponse
    {
        $ids = $this->bulkIds($request);
        if (empty($ids)) {
            return response()->json(["error" => "No items selected"], 422);
        }
        $deleted = 0;
        $skipped = [];
        foreach (Currency::whereIn("id", $ids)->get() as $currency) {
            if (in_array($currency->code, ["USD", "INR"], true)) {
                $skipped[] = $currency->code;
                continue;
            }
            $currency->delete();
            $deleted++;
        }
        $msg = "{$deleted} currency(ies) deleted";
        if (!empty($skipped)) {
            $msg .= ". Skipped (base currency): " . implode(", ", $skipped);
        }
        return response()->json(["success" => true, "message" => $msg]);
    }

    // ===========================
    // TRIP MANAGER
    // ===========================

    protected function getTripInfo(Request $request): JsonResponse
    {
        $trip = Trip::with([
            "user", "tripRegions.region", "tripRegions.hrp",
            "travellerPayments.recorder", "spPayments.serviceProvider",
            "lead.assignedHct",
        ])->findOrFail($request->trip_id);
        return response()->json(["trip" => $trip]);
    }

    /**
     * Show a trip to its traveller, or keep it from them while HCT builds it.
     * Not an edit of the trip (nothing it costs moves), so it is open on a
     * paid one too.
     */
    protected function setItineraryVisibility(Request $request): JsonResponse
    {
        $data = $request->validate([
            'trip_id' => 'required|exists:trips,id',
            'hidden' => 'required|boolean',
        ]);
        $trip = Trip::findOrFail($data['trip_id']);
        $trip->update(['itinerary_hidden' => (bool) $data['hidden']]);
        $this->logActivity($trip->itinerary_hidden ? 'trip_hidden' : 'trip_shown', 'Trip', $trip->id, []);

        return response()->json(['success' => true, 'hidden' => $trip->itinerary_hidden]);
    }

    /**
     * The providers a cancellation may owe, and what the traveller has paid:
     * what the Cancel dialog needs (answers, 2026-11-12, Q4).
     *
     * A provider is on the list if they have a bill on the trip, a line on one
     * of its days, or are booked for the whole trip.
     */
    private function cancellationParties(Trip $trip): array
    {
        $bills = SpPayment::where('trip_id', $trip->id)->get()->groupBy('service_provider_id');
        $lineProviders = TripDayService::whereIn('trip_day_id', $trip->tripDays()->select('id'))
            ->whereNotNull('service_provider_id')
            ->where(fn ($q) => $q->where('cost', '>', 0)->orWhere('is_included', false))
            ->pluck('service_provider_id');
        $ids = $bills->keys()
            ->merge($lineProviders)
            ->merge([$trip->accommodation_provider_id, $trip->vehicle_provider_id, $trip->guide_provider_id])
            ->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $names = ServiceProvider::whereIn('id', $ids)->pluck('name', 'id');

        $providers = $ids->map(fn ($id) => [
            'id' => $id,
            'name' => $names[$id] ?? 'Provider #' . $id,
            'paid' => round((float) ($bills[$id] ?? collect())->sum('amount_paid'), 2),
            'billed' => round((float) ($bills[$id] ?? collect())->sum('amount_due'), 2),
        ])->sortBy('name')->values()->all();

        return [
            'providers' => $providers,
            'traveller_paid' => round(app(\App\Services\LeadService::class)->amountPaid($trip), 2),
        ];
    }

    protected function getCancelInfo(Request $request): JsonResponse
    {
        $trip = Trip::findOrFail($request->trip_id);

        return response()->json($this->cancellationParties($trip) + [
            'status' => $trip->status,
            'can_cancel' => ! in_array($trip->status, ['cancelled', 'completed'], true),
        ]);
    }

    /**
     * Cancel a trip, by the team, with a short dialog (answers, 2026-11-12,
     * Q4): the reason; a cancellation charge per provider (0 unless typed),
     * which becomes that provider's Actual Cost and their payment; and what
     * happens to the traveller's money, refunded or kept as credit for a later
     * trip. "Postponed with credit" is the same, said as a postponement.
     *
     * The status is 'cancelled' either way (cancel_type tells them apart), so
     * nothing that reads the five statuses has to learn a sixth. A completed
     * trip cannot be cancelled. Rooms are released and the lead is lost
     * (applyTripStatus). The refund itself is paid by bank, outside HECO; what
     * is recorded here is how much.
     */
    protected function cancelTrip(Request $request): JsonResponse
    {
        $trip = Trip::findOrFail($request->trip_id);
        if ($trip->status === 'cancelled') {
            return response()->json(["error" => "This trip is already cancelled."], 422);
        }
        if ($trip->status === 'completed') {
            return response()->json(["error" => "This trip has already run, so it cannot be cancelled."], 422);
        }

        $validator = Validator::make($request->all(), [
            'cancel_type' => 'required|in:cancelled,postponed',
            'reason' => 'required|string|max:2000',
            'charges' => 'nullable|array',
            'charges.*' => 'nullable|numeric|min:0|max:99999999',
            'refund_amount' => 'nullable|numeric|min:0|max:99999999',
            'credit_amount' => 'nullable|numeric|min:0|max:99999999',
        ], [
            'reason.required' => 'Give the reason for cancelling.',
            'charges.*.min' => 'A cancellation charge cannot be below 0.',
            'refund_amount.min' => 'The refund cannot be below 0.',
            'credit_amount.min' => 'The credit cannot be below 0.',
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $parties = $this->cancellationParties($trip);
        $known = collect($parties['providers'])->keyBy('id');
        $charges = [];
        foreach ((array) $request->input('charges', []) as $providerId => $amount) {
            $providerId = (int) $providerId;
            if (! $known->has($providerId)) {
                return response()->json(["error" => "That provider is not on this trip."], 422);
            }
            $charges[$providerId] = round((float) ($amount ?: 0), 2);
        }
        // A provider not given a charge is charged 0 (answers, 2026-11-12, Q4).
        // One charged less than they were already paid owes the rest back,
        // which providers do by their cancellation policy (HECO, 2026-11-14):
        // it shows as owed back until the team records it returned.
        foreach ($known as $id => $p) {
            $charges[$id] = $charges[$id] ?? 0.0;
        }

        $refund = round((float) $request->input('refund_amount', 0), 2);
        $credit = round((float) $request->input('credit_amount', 0), 2);
        if ($refund + $credit > $parties['traveller_paid'] + 0.5) {
            return response()->json(["error" => "The refund and the credit together cannot be more than the traveller has paid (Rs "
                . number_format($parties['traveller_paid'], 2) . ")."], 422);
        }

        $error = DB::transaction(function () use ($trip, $request, $known, $charges, $refund, $credit) {
            [$error] = $this->applyTripStatus($trip, 'cancelled');
            if ($error) {
                return $error;
            }
            $trip->update([
                'cancel_type' => $request->cancel_type,
                'cancel_reason' => trim($request->reason),
                'cancelled_at' => now(),
                'refund_amount' => $refund,
                'credit_kept' => $credit,
                // Credit this trip was using goes back to the traveller.
                'credit_used' => 0,
            ]);
            foreach ($known as $id => $p) {
                $this->applyCancellationCharge($trip, $id, $charges[$id] ?? 0.0);
            }

            return null;
        });
        if ($error) {
            return response()->json(["error" => $error], 422);
        }
        $this->logActivity('trip_cancelled', 'Trip', $trip->id, [
            'type' => $request->cancel_type, 'charges' => $charges, 'refund' => $refund, 'credit' => $credit,
        ]);

        return response()->json(["success" => true, "status" => 'cancelled']);
    }

    /**
     * One provider's cancellation charge becomes what they are owed on the
     * trip: the Actual Cost of their lines (the charge on the first, nothing
     * on the rest) and their bills. The charge is laid over the bills up to
     * what each was paid, and anything over that goes on the first, so a bill
     * is either still to pay or paid over (owes back), never one of each.
     * With no bill yet and a charge to pay, a bill is raised for it.
     */
    private function applyCancellationCharge(Trip $trip, int $providerId, float $charge): void
    {
        $peopleFactor = $this->peopleFactorFor($trip);
        $lines = TripDayService::whereIn('trip_day_id', $trip->tripDays()->select('id'))
            ->where('service_provider_id', $providerId)
            ->where(fn ($q) => $q->where('cost', '>', 0)->orWhere('is_included', false))
            ->orderBy('id')->get();
        foreach ($lines as $i => $line) {
            $actual = 0.0;
            if ($i === 0 && $charge > 0) {
                $actual = $line->isPerPerson() && $peopleFactor > 0 ? round($charge / $peopleFactor, 2) : $charge;
            }
            $line->update(['actual_cost' => TripDayService::actualOrNull($actual, $line->cost)]);
        }

        $bills = SpPayment::where('trip_id', $trip->id)->where('service_provider_id', $providerId)->orderBy('id')->get();
        $note = 'Cancellation charge (trip ' . ($trip->cancel_type ?? 'cancelled') . ').';
        if ($bills->isEmpty()) {
            if ($charge > 0) {
                SpPayment::create([
                    'trip_id' => $trip->id,
                    'service_provider_id' => $providerId,
                    'service_type' => $lines->first()?->service_type ?? 'other',
                    'amount_due' => $charge,
                    'amount_paid' => 0,
                    'balance' => $charge,
                    'notes' => $note,
                ]);
            }
            return;
        }

        $left = $charge;
        $dues = [];
        foreach ($bills as $i => $bill) {
            $dues[$i] = min(max(0, (float) $bill->amount_paid), $left);
            $left = round($left - $dues[$i], 2);
        }
        $dues[0] = round($dues[0] + $left, 2);
        foreach ($bills as $i => $bill) {
            $due = $dues[$i];
            $bill->update([
                'amount_due' => $due,
                // Never below 0: paid over is owed back (SpPayment::owesBack).
                'balance' => max(0, round($due - (float) $bill->amount_paid, 2)),
                'notes' => trim(($bill->notes ? $bill->notes . ' ' : '') . $note),
            ]);
        }
    }

    /**
     * The travel table as the page sends it: a JSON list of rows. Rows with
     * nothing written in them are dropped.
     *
     * @return array{0: ?array, 1: ?string} the rows, or what is wrong with them
     */
    private function readTravelLegs($sent): array
    {
        $rows = is_string($sent) ? json_decode($sent ?: '[]', true) : $sent;
        if (! is_array($rows)) {
            return [null, 'The travel details could not be read. Please try again.'];
        }

        $legs = [];
        foreach (array_values($rows) as $row) {
            $text = fn (string $key) => is_scalar($row[$key] ?? null) ? trim((string) $row[$key]) : '';
            $leg = [
                'direction' => $text('direction') === 'outbound' ? 'outbound' : 'inbound',
                'mode' => array_key_exists($text('mode'), Trip::TRAVEL_MODES) ? $text('mode') : 'flight',
                'number' => $text('number'),
                'route' => $text('route'),
                'date' => $text('date'),
                'time' => $text('time'),
            ];
            if ($leg['number'] . $leg['route'] . $leg['date'] . $leg['time'] === '') {
                continue;
            }
            $line = 'Travel details, line ' . (count($legs) + 1) . ': ';
            if (mb_strlen($leg['number']) > 40 || mb_strlen($leg['route']) > 120) {
                return [null, $line . 'the number or the From - To is too long.'];
            }
            if ($leg['date'] !== '' && ! (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $leg['date'], $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                return [null, $line . 'that is not a date.'];
            }
            if ($leg['time'] !== '' && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $leg['time'])) {
                return [null, $line . 'that is not a time.'];
            }
            $legs[] = $leg;
        }
        if (count($legs) > 40) {
            return [null, 'A trip can hold up to 40 travel lines.'];
        }

        return [$legs ?: null, null];
    }

    /**
     * Save the travel table on its own.
     *
     * Not one of LOCK_EDIT_KEYS on purpose: tickets are mostly booked after
     * the traveller has paid, and the table changes neither the price nor the
     * itinerary. Only a closed trip refuses it.
     */
    protected function saveTravelLegs(Request $request): JsonResponse
    {
        $trip = Trip::findOrFail($request->trip_id);
        if ($trip->stage === 'closed') {
            return response()->json(['error' => 'This trip is closed and can no longer be edited.'], 423);
        }
        [$legs, $error] = $this->readTravelLegs($request->travel_legs);
        if ($error) {
            return response()->json(['error' => $error], 422);
        }
        $trip->update(['travel_legs' => $legs]);
        $this->logActivity('trip_updated', 'Trip', $trip->id, ['fields' => ['travel_legs']]);

        return response()->json(['success' => true, 'travel_legs' => $legs ?: []]);
    }

    protected function updateTripInfo(Request $request): JsonResponse
    {
        $trip = Trip::findOrFail($request->trip_id);
        // No status here. A payment confirms a trip and its dates move it on
        // (HECO's feedback, 2026-10-28); confirming from this form won the
        // lead and raised the bills with no money in. Cancelling has its own
        // door, cancel_trip.
        // No stage either: Closed follows from a trip having run and every
        // payment on it being settled. Set by hand, a trip closed early was
        // locked for good, with nothing on screen able to open it again.
        $data = $request->only([
            "trip_name", "traveller_origin", "adults", "children", "infants",
            "start_date", "end_date", "start_location", "end_location",
            "pickup_location", "pickup_time", "drop_location", "drop_time",
            "operations_notes", "accommodation_comfort", "vehicle_comfort",
            "guide_preference", "travel_pace", "budget_sensitivity", "other_preferences",
            "margin_rp_percent", "margin_hrp_percent", "commission_hct_percent",
            "general_notes", "regenerative_project_id",
        ]);
        if (! empty($data["regenerative_project_id"]) && ! RegenerativeProject::whereKey($data["regenerative_project_id"])->exists()) {
            return response()->json(["error" => "That regenerative project does not exist."], 422);
        }
        // A margin box left empty means no margin. It arrives as null, which
        // the column refuses, and the whole save failed with it.
        foreach (["margin_rp_percent", "margin_hrp_percent", "commission_hct_percent"] as $marginKey) {
            if (array_key_exists($marginKey, $data) && $data[$marginKey] === null) {
                $data[$marginKey] = 0;
            }
            // A margin below nothing would take money off the traveller's price.
            if (isset($data[$marginKey]) && (float) $data[$marginKey] < 0) {
                return response()->json(["error" => "A margin cannot be below 0%."], 422);
            }
        }
        // A time column takes 09:00 and nothing else. The box asked for
        // "e.g. 9:00 AM", and typing exactly that failed the whole save with a
        // 500, taking every other box on the form down with it. The clock face
        // is read either way now, and what cannot be read is said plainly.
        foreach (['pickup_time' => 'pickup', 'drop_time' => 'drop'] as $timeKey => $what) {
            if (! array_key_exists($timeKey, $data)) {
                continue;
            }
            $raw = trim((string) $data[$timeKey]);
            if ($raw === '') {
                $data[$timeKey] = null;
                continue;
            }
            if (! preg_match('/^(\d{1,2})(?:[:.](\d{2}))?(?::\d{2})?\s*([ap])?\.?\s*m?\.?$/i', $raw, $m)
                || ($hour = (int) $m[1]) > (empty($m[3]) ? 23 : 12)
                || (! empty($m[3]) && $hour === 0)
                || ($minute = (int) ($m[2] ?? 0)) > 59) {
                return response()->json(["error" => "Give the {$what} time like 09:00 or 9:00 AM."], 422);
            }
            if (! empty($m[3])) {
                $hour = $hour % 12 + (strtolower($m[3]) === 'p' ? 12 : 0);
            }
            $data[$timeKey] = sprintf('%02d:%02d:00', $hour, $minute);
        }

        if ($request->has('travel_legs')) {
            [$data['travel_legs'], $legError] = $this->readTravelLegs($request->travel_legs);
            if ($legError) {
                return response()->json(["error" => $legError], 422);
            }
        }

        // Convert empty date strings to null to avoid MySQL date format errors
        foreach (['start_date', 'end_date'] as $dateKey) {
            if (isset($data[$dateKey]) && $data[$dateKey] === '') {
                $data[$dateKey] = null;
            }
        }

        // The start date is not a field to be written down: it means a piece
        // of work. Moved here, every day of the itinerary used to stay where
        // it was.
        $newStart = array_key_exists('start_date', $data) ? $data['start_date'] : null;
        $moved = array_key_exists('start_date', $data)
            && substr((string) $trip->start_date, 0, 10) !== substr((string) $newStart, 0, 10);
        unset($data['start_date'], $data['end_date']);

        $trip->update($data);

        $unheld = [];
        $outOfSeason = [];
        if ($moved) {
            $unheld = $this->moveTripToDate($trip, $newStart);
            $outOfSeason = $this->seasonClashesFor($trip);
        }

        // A trip with nothing on it costs nothing, so it is priced like any
        // other: skipped, it kept the price of days since removed, and no
        // change of margin could move it (HECO, 2026-11-25). A cancelled trip
        // with no itinerary keeps its price as the record of what it was.
        if ($trip->status !== 'cancelled' || $trip->tripDays()->exists() || $trip->selectedExperiences()->exists()) {
            app(CostCalculatorService::class)->calculate($trip);
        }

        $this->logActivity('trip_updated', 'Trip', $trip->id, ['fields' => array_keys($data)]);

        return response()->json(array_filter([
            "success" => true,
            "rooms_warning" => $unheld
                ? 'Saved, but these nights could not be reserved: ' . implode('; ', $unheld)
                    . '. Settle them with the property.'
                : null,
            // The dates moved. What sits on the itinerary was checked against the
            // old ones, so say which of it does not run in the new window.
            "season_warning" => $outOfSeason
                ? 'Check the journey: ' . implode(' ', $outOfSeason)
                : null,
        ], fn ($v) => $v !== null));
    }

    protected function addTravellerPayment(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "trip_id" => "required|exists:trips,id",
            "amount" => "required|numeric|min:0.01",
            "payment_date" => "required|date",
            "mode" => "required|string",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $trip = Trip::findOrFail($request->trip_id);

        $payment = TravellerPayment::create([
            "trip_id" => $trip->id,
            "user_id" => $trip->user_id,
            "amount" => $request->amount,
            "payment_date" => $request->payment_date,
            "mode" => $request->mode,
            "notes" => $request->notes,
            "recorded_by" => Auth::id(),
            "payment_status" => "paid",
        ]);

        $unheld = $this->applyPaymentToTrip($trip);

        $this->logActivity('traveller_payment_added', 'TravellerPayment', $payment->id, [
            'trip_id' => $trip->id, 'amount' => (float) $request->amount, 'mode' => $request->mode,
        ]);
        return response()->json(array_filter([
            "success" => true,
            // The payment may have confirmed the trip. The Trip Manager is not
            // reloaded, so it is told, or its status box would still say
            // not_confirmed and the next Save would put that back.
            "trip_status" => $trip->fresh()->status,
            // A confirm can succeed while the hotel had nothing free. It needs
            // saying here for the same reason it does on the Trips page.
            "rooms_warning" => $unheld
                ? 'Paid and confirmed, but these nights could not be reserved: ' . implode('; ', $unheld)
                : null,
        ]));
    }

    protected function createRazorpayOrder(Request $request): JsonResponse
    {
        try {
            if (!Auth::check()) {
                return response()->json(["error" => "Please log in to make a payment."], 401);
            }

            $trip = $this->resolveTrip($request);
            if (!$trip) {
                return response()->json(["error" => "Trip not found."], 404);
            }
            if ($trip->hiddenFrom(Auth::user())) {
                return response()->json(["error" => "HECO is still preparing this itinerary. You can pay once it is ready."], 423);
            }

            // Payment amount is server-authoritative: always charge the full
            // outstanding balance, computed here from the canonical pricing -
            // never a client-supplied figure. This stops a tampered request
            // (e.g. amount=1 POSTed directly to /ajax) from "confirming" a trip
            // on a token payment. Any `amount` in the request is ignored.
            $pricing = app(CostCalculatorService::class)->calculate($trip);
            $totalPaid = (float) $trip->travellerPayments()
                ->where('payment_status', 'paid')
                ->sum('amount');
            $balanceDue = round(max(0, ((float) ($pricing['final_price'] ?? 0)) - $totalPaid), 2);

            if ($balanceDue <= 0) {
                return response()->json(["error" => "This trip is already paid in full."], 422);
            }

            $amountInRupees = $balanceDue;

            $amountInPaise = (int) round($amountInRupees * 100);
            \Log::info('Razorpay createOrder', [
                'trip_id' => $trip->id,
                'inr' => $amountInRupees,
                'paise' => $amountInPaise,
            ]);

            $razorpay = app(RazorpayService::class);
            $order = $razorpay->createOrder(
                $amountInPaise,
                'INR',
                'trip_' . $trip->id . '_' . time(),
                ['trip_id' => (string) $trip->id, 'user_id' => (string) Auth::id()]
            );

            TravellerPayment::create([
                'trip_id'            => $trip->id,
                'user_id'            => Auth::id(),
                'amount'             => $amountInRupees,
                'payment_date'       => now()->toDateString(),
                'mode'               => 'razorpay',
                'razorpay_order_id'  => $order['id'],
                'payment_status'     => 'pending',
                'recorded_by'        => Auth::id(),
            ]);

            return response()->json([
                'success'  => true,
                'order_id' => $order['id'],
                'amount'   => $amountInPaise,
                'currency' => 'INR',
                'key_id'   => config('services.razorpay.key_id'),
                'name'     => Auth::user()->full_name,
                'email'    => Auth::user()->email,
                'contact'  => Auth::user()->mobile ?: '',
            ]);
        } catch (\Exception $e) {
            \Log::error('Razorpay order creation failed: ' . $e->getMessage());
            return response()->json(["error" => "Payment order failed: " . $e->getMessage()], 500);
        }
    }

    protected function logRazorpayFailure(Request $request): JsonResponse
    {
        \Log::warning('Razorpay payment failed', [
            'user_id'      => Auth::id(),
            'order_id'     => $request->order_id,
            'amount_inr'   => $request->amount_inr,
            'code'         => $request->code,
            'reason'       => $request->reason,
            'description'  => $request->description,
            'source'       => $request->source,
            'step'         => $request->step,
        ]);

        // Mark the pending TravellerPayment record as failed so the trip's
        // balance_due isn't permanently inflated by abandoned attempts.
        if ($request->order_id) {
            TravellerPayment::where('razorpay_order_id', $request->order_id)
                ->where('payment_status', 'pending')
                ->update([
                    'payment_status' => 'failed',
                    'notes' => trim(($request->code ? '[' . $request->code . '] ' : '') . ($request->description ?: '')) ?: null,
                ]);
        }

        return response()->json(['success' => true]);
    }

    protected function verifyRazorpayPayment(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'razorpay_order_id'   => 'required|string',
            'razorpay_payment_id' => 'required|string',
            'razorpay_signature'  => 'required|string',
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $razorpay = app(RazorpayService::class);
        $verified = $razorpay->verifySignature(
            $request->razorpay_order_id,
            $request->razorpay_payment_id,
            $request->razorpay_signature
        );

        $payment = TravellerPayment::where('razorpay_order_id', $request->razorpay_order_id)->first();
        if (!$payment) {
            return response()->json(["error" => "Payment record not found."], 404);
        }

        if ($verified) {
            $payment->update([
                'razorpay_payment_id' => $request->razorpay_payment_id,
                'razorpay_signature'  => $request->razorpay_signature,
                'payment_status'      => 'paid',
            ]);

            $this->applyPaymentToTrip($payment->trip);

            $trip = $payment->trip()->with('user')->first();
            if ($trip && $trip->user && $trip->user->email) {
                $travellerName = $trip->user->full_name ?: 'Traveller';
                $tripData = [
                    'traveller_name' => $travellerName,
                    'trip_id' => $trip->trip_id,
                    'trip_name' => $trip->trip_name,
                    'start_date' => $trip->start_date ? \Carbon\Carbon::parse($trip->start_date)->format('d M Y') : 'TBD',
                    'end_date' => $trip->end_date ? \Carbon\Carbon::parse($trip->end_date)->format('d M Y') : 'TBD',
                    'adults' => $trip->adults,
                    'children' => $trip->children,
                    'total_cost' => $trip->final_price ?: $trip->total_cost,
                ];
                $paymentData = [
                    'traveller_name' => $travellerName,
                    'amount' => $payment->amount,
                    'payment_date' => $payment->payment_date ? \Carbon\Carbon::parse($payment->payment_date)->format('d M Y') : now()->format('d M Y'),
                    'trip_id' => $trip->trip_id,
                    'reference' => $payment->razorpay_payment_id,
                ];

                $this->sendMail($trip->user->email, new PaymentReceivedEmail($paymentData), 'payment:' . $payment->id);

                if ($trip->status === 'confirmed') {
                    $this->sendMail($trip->user->email, new BookingConfirmationEmail($tripData), 'booking:' . $trip->id);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment verified successfully!',
                // Return the payment's own (numeric) trip id so the client redirects to
                // the correct /trip/{id}/thank-you without relying on a stale window.tripId.
                'trip_id' => $payment->trip_id,
            ]);
        }

        $payment->update(['payment_status' => 'failed']);
        return response()->json(['error' => 'Payment verification failed.'], 400);
    }

    protected function getTravellerPaymentHistory(Request $request): JsonResponse
    {
        $trip = Trip::find($request->trip_id);

        // Ownership guard (IDOR): a traveller may only see their own trip's
        // payments; HCT staff may see any. Auth is already ensured by the gate.
        $user = auth()->user();
        if (!$trip || (!$user->isHct() && (int) $trip->user_id !== (int) $user->id)) {
            return response()->json(["error" => "Not found"], 404);
        }

        $payments = TravellerPayment::where("trip_id", $request->trip_id)
            ->with(["recorder", "trip:id,trip_id,trip_name,final_price"])
            ->orderBy("payment_date", "desc")
            ->get();

        $rows = $payments->map(function ($p) {
            return [
                "id" => $p->id,
                "amount" => $p->amount,
                "payment_date" => optional($p->payment_date)?->toDateString(),
                "mode" => $p->mode,
                "method" => $p->mode,
                // Keep payment_status (existing consumers) AND status (new shape).
                "payment_status" => $p->payment_status,
                "status" => $p->payment_status,
                "notes" => $p->notes,
                "reference" => $p->razorpay_payment_id,
                "recorder" => $p->recorder ? [
                    "id" => $p->recorder->id,
                    "full_name" => $p->recorder->full_name,
                    "email" => $p->recorder->email,
                ] : null,
                "trip" => $p->trip ? [
                    "id" => $p->trip->id,
                    "trip_id" => $p->trip->trip_id,
                    "trip_name" => $p->trip->trip_name,
                ] : null,
            ];
        });

        $totalPaid = $payments->where("payment_status", "paid")->sum("amount");
        // Still being built by HECO: the price is not the traveller's to see yet.
        $priceHidden = $trip && $trip->hiddenFrom($user);
        $finalPrice = $trip && ! $priceHidden ? (float) $trip->final_price : 0;

        return response()->json([
            "payments" => $rows,
            "total_paid" => $totalPaid,
            "total_due" => $priceHidden ? null : $finalPrice,
            "balance" => $priceHidden ? null : $finalPrice - $totalPaid,
            "trip" => $trip ? [
                "id" => $trip->id,
                "trip_id" => $trip->trip_id,
                "trip_name" => $trip->trip_name,
                "final_price" => $priceHidden ? null : $trip->final_price,
            ] : null,
        ]);
    }

    protected function editTravellerPayment(Request $request): JsonResponse
    {
        $payment = TravellerPayment::findOrFail($request->payment_id);
        $validator = Validator::make($request->all(), [
            "amount" => "sometimes|required|numeric|min:0.01|max:99999999",
            "payment_date" => "sometimes|required|date",
            "mode" => "sometimes|required|string|max:50",
        ], ["amount.min" => "A payment is more than nothing. To take one back, delete it."]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }
        $payment->update($request->only(["amount", "payment_date", "mode", "notes"]));
        $this->logActivity('traveller_payment_edited', 'TravellerPayment', $payment->id, [
            'trip_id' => $payment->trip_id, 'amount' => (float) $payment->amount,
        ]);
        return response()->json(["success" => true]);
    }

    protected function getTripItinerary(Request $request): JsonResponse
    {
        $trip = Trip::with([
            "tripDays.experiences.experience.region",
            "tripDays.experiences.experience.hlh",
            "tripDays.experiences.experience.days",
            "tripDays.services.serviceProvider",
            "selectedExperiences.experience",
        ])->findOrFail($request->trip_id);

        return response()->json(["trip" => $trip]);
    }

    protected function searchExperiencesForTrip(Request $request): JsonResponse
    {
        $query = Experience::live()->with(["region", "hlh"])
            ->withRoomRateFrom();

        if ($request->filled("search")) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where("name", "like", "%{$search}%")
                  ->orWhere("short_description", "like", "%{$search}%");
            });
        }
        if ($request->filled("region_id")) {
            $query->where("region_id", $request->region_id);
        }
        if ($request->filled("type")) {
            $query->where("type", $request->type);
        }

        $experiences = $query->orderBy("sort_order")->limit(20)->get();
        return response()->json(["experiences" => $experiences]);
    }

    protected function addExperienceToDay(Request $request): JsonResponse
    {
        $day = TripDay::findOrFail($request->day_id);
        $experience = Experience::findOrFail($request->experience_id);
        $trip = $day->trip;

        // Two mismatches the traveller's side has always refused, or should
        // have, and this side let through in silence. A Nepal trek went onto a
        // Himachal trip and a Spiti kitchen that runs May to October went onto
        // a trip travelling in November - both found by the AI review rather
        // than by the system, and both would have been found by the traveller
        // on the day.
        if ($trip && $experience->region_id) {
            $existing = $trip->experienceIds();
            $otherRegion = $existing->isEmpty() ? null : Experience::whereIn('id', $existing)
                ->whereNotNull('region_id')
                ->where('region_id', '!=', $experience->region_id)
                ->first();
            if ($otherRegion) {
                return response()->json([
                    'error' => 'This trip is already in ' . ($otherRegion->region?->name ?: 'another region')
                        . ', and ' . $experience->name . ' is in '
                        . ($experience->region?->name ?: 'a different one')
                        . '. A trip runs in one region at a time.',
                ], 422);
            }
        }

        if ($trip && ($clash = $experience->seasonClash($trip->start_date, $trip->end_date))) {
            return response()->json([
                'error' => $clash . ' Change the dates, pick something else, or ask the host to '
                    . 'update the months it runs.',
            ], 422);
        }

        // The TripDayExperience charges only the activity portion. Other components
        // (accommodation / transport / guide / other) become separate TripDayService
        // entries so the trip's pricing breakdown stays accurate and nothing is
        // double-counted under "activity_cost".
        $dayExp = app(ItineraryService::class)->addExperienceToDay($day, $experience, array_merge(
            $request->all(),
            ["cost_per_person" => (float) $experience->cost_activities]
        ));

        // Component placeholder rows (accommodation / transport / guide / other) are
        // created at cost=0 - the bundled cost is captured ONCE by the Experience
        // breakdown in CostCalculatorService (single source of truth). Storing the
        // component cost here as well would double-count it (calculator adds cost>0
        // day-services on top of the exp components). A pinned provider later sets
        // the real rate on the row, replacing the bundled estimate for that line.
        $componentMap = [
            "cost_accommodation" => ["accommodation", $experience->accommodation_category ?? "Accommodation"],
            "cost_logistics"     => ["transport",     "Logistics / Transport"],
            "cost_guide"         => ["guide",         "Guide service"],
            "cost_other"         => ["other",         "Other"],
        ];
        foreach ($componentMap as $field => [$serviceType, $description]) {
            // Only create a placeholder for components the experience actually
            // bundles, so the itinerary breakdown/pin targets stay meaningful.
            if ((float) $experience->{$field} <= 0) continue;
            TripDayService::create([
                "trip_day_id" => $day->id,
                "service_type" => $serviceType,
                "description" => $description,
                "cost" => 0,
                "is_included" => true,
            ]);
        }

        // The trip takes its region from what is on it. Without this the
        // regional partner cannot be found and their margin is charged to the
        // traveller but invoiced to nobody.
        $this->syncTripRegions($day->trip);

        // Persist a fresh total so the trip's price reflects the new experience
        // immediately (mutation endpoints otherwise leave a stale final_price).
        app(CostCalculatorService::class)->calculate($day->trip);

        return response()->json(["success" => true, "day_experience" => $dayExp]);
    }

    protected function removeExperienceFromDay(Request $request): JsonResponse
    {
        // Read the trip before the row goes, or there is nothing left to
        // resync the regions against.
        $dayExp = TripDayExperience::find($request->day_experience_id);
        $trip = $dayExp?->tripDay?->trip;

        TripDayExperience::destroy($request->day_experience_id);

        if ($trip) {
            $this->syncTripRegions($trip);
            app(CostCalculatorService::class)->calculate($trip);
        }

        return response()->json(["success" => true]);
    }

    protected function reorderTripDays(Request $request): JsonResponse
    {
        $order = array_values((array) $request->get("order", []));
        // The days of one trip, and all of them: a list mixing two trips
        // renumbered both as one.
        $tripIds = TripDay::whereIn('id', $order)->distinct()->pluck('trip_id');
        if ($order === [] || $tripIds->count() !== 1
            || TripDay::where('trip_id', $tripIds->first())->count() !== count(array_unique($order))) {
            return response()->json(["error" => "Send every day of one trip, in their new order."], 422);
        }
        foreach ($order as $index => $dayId) {
            TripDay::where("id", $dayId)->update(["sort_order" => $index, "day_number" => $index + 1]);
        }
        // A day moved to first place is the first day of the trip, and takes
        // its date: renumbered only, Day 1 kept the date of whatever day it
        // had been.
        if ($trip = TripDay::find($order[0] ?? null)?->trip) {
            $this->redateTripDays($trip);
            // The rooms held for a night follow the day to its new date.
            $this->rebookRoomsForTrip($trip->fresh());
        }
        return response()->json(["success" => true]);
    }

    /**
     * Add a day to a trip from the Trip Manager.
     *
     * It used to write three columns and leave two that matter:
     *
     *   date       left null, and a room can only be held against a night. A
     *              hotel pinned to a dateless day was charged to the traveller
     *              and invoiced to the property with not one room reserved and
     *              no warning - the confirm reported success.
     *   day_type   left to the column default, which is 'activity', charged at
     *              activity_day_cost_per_person. The traveller's own Add Day
     *              defaults to 'rest', at less than half. The same empty day
     *              cost one thing built on the site and another built here.
     *
     * Both are set now, the way the traveller's side has always set them.
     */
    /**
     * Heads a per-person service line is multiplied by on this trip:
     * adults in full, children and infants at their Settings percentage.
     */
    protected function peopleFactorFor(Trip $trip): float
    {
        return (float) app(CostCalculatorService::class)->partyBreakdown(
            (int) $trip->adults, (int) ($trip->children ?: 0), (int) ($trip->infants ?: 0),
        )['people_factor'];
    }

    protected function addTripDay(Request $request): JsonResponse
    {
        $trip = Trip::findOrFail($request->trip_id);
        $maxDay = $trip->tripDays()->max("day_number") ?? 0;

        $dayType = $request->input('day_type', 'rest');
        if (! in_array($dayType, TripDay::TYPES, true)) {
            $dayType = 'rest';
        }

        $day = TripDay::create([
            "trip_id" => $trip->id,
            "day_number" => $maxDay + 1,
            "sort_order" => $maxDay,
            "day_type" => $dayType,
            "title" => trim((string) $request->input('title')) ?: null,
            "added_by" => Auth::id() ? 'hct' : 'system',
        ]);

        $this->redateTripDays($trip);
        // An empty day is still a day the traveller is charged for.
        $this->repriceTrip($trip);

        return response()->json(["success" => true, "day" => $day->fresh()]);
    }

    /**
     * Put every day on its own date, and the trip's end on the last of them.
     *
     * A day with no date cannot hold a room, so this runs after anything that
     * adds or removes one.
     */
    private function redateTripDays(Trip $trip): void
    {
        if (! $trip->start_date) {
            return;
        }
        $days = $trip->tripDays()->reorder()->orderBy('day_number')->get();
        foreach ($days as $d) {
            $d->update(['date' => $trip->start_date->copy()->addDays($d->day_number - 1)]);
        }
        // The last day gone took the end with it. Left alone, the old end
        // stayed on a trip with no days, before its own start once the start
        // moved, and billing counts nights from it (HECO, 2026-11-21).
        $trip->update(['end_date' => $days->isNotEmpty()
            ? $trip->start_date->copy()->addDays($days->count() - 1)
            : null]);
    }

    /**
     * What kind of day this is: a rest day, or one with something on.
     *
     * There was no way to say. HCT could add days and never mark one an
     * arrival or a departure, so every empty day was charged at the dearer
     * rate whatever it was for.
     */
    protected function updateTripDay(Request $request): JsonResponse
    {
        $data = $request->validate([
            'day_id' => 'required|exists:trip_days,id',
            // Each is optional on its own, so the type picker and the
            // title editor can each send only what they changed.
            'day_type' => 'sometimes|required|in:' . implode(',', TripDay::TYPES),
            'destination' => 'sometimes|nullable|string|max:255',
            'title' => 'sometimes|nullable|string|max:255',
            'description' => 'sometimes|nullable|string|max:2000',
        ]);

        $day = TripDay::findOrFail($data['day_id']);
        unset($data['day_id']);

        // A day's type is part of its price. On a paid trip the price is the
        // one the traveller paid, so the type stays; its title and
        // description are only words and can still be corrected.
        if (array_key_exists('day_type', $data) && $data['day_type'] !== $day->day_type
            && $day->trip && $this->tripIsLocked($day->trip)) {
            return response()->json(['error' => 'This trip is paid or closed, so what a day costs cannot change.'], 423);
        }

        if (array_key_exists('destination', $data)) {
            $data['destination'] = trim((string) $data['destination']) ?: null;
        }
        if (array_key_exists('title', $data)) {
            $data['title'] = trim((string) $data['title']) ?: null;
        }
        if (array_key_exists('description', $data)) {
            $data['description'] = trim((string) $data['description']) ?: null;
        }

        if ($data) {
            $day->update($data);
        }

        if ($day->trip) {
            app(CostCalculatorService::class)->calculate($day->trip);
        }

        return response()->json(['success' => true, 'day' => $day->fresh()]);
    }

    /**
     * Take a day off a trip, and everything that hung off it with it.
     *
     * Deleting the row and renumbering was all this did. Everything the day
     * carried was left behind: the rooms it held stayed held on a night nobody
     * was coming, the regions it was the only reason for stayed on the trip,
     * the remaining days kept the dates of a longer itinerary, and the price
     * still counted a day that no longer exists. Adding a day already does all
     * four; removing one has to as well, or the two doors disagree.
     */
    protected function removeTripDay(Request $request): JsonResponse
    {
        $day = TripDay::findOrFail($request->day_id);
        $trip = $day->trip;
        $tripId = $day->trip_id;

        // A day that carries an experience is not this button's to delete.
        //
        // This is where a trip's cost could become nothing. The price is worked
        // out from the DAYS; the journey list beside it is read from the SELECTED
        // experiences. Deleting the days of an experience left the experience on
        // the journey with nothing to price it from, so the panel went on
        // offering "Everest Base Camp Trek at Rs 75,000 per person" while the
        // total read zero. The traveller's own Remove Day has refused this all
        // along; this door, the Trip Manager's, did not.
        //
        // Taking the experience off the journey is the way to drop its days, and
        // that path rebuilds and re-prices the trip afterwards.
        if ($day->experiences()->exists()) {
            $name = $day->experiences()->with('experience')->first()?->experience?->name;

            return response()->json([
                "error" => $name
                    ? "This day belongs to \"{$name}\". Remove that experience from the journey to drop its days."
                    : "This day belongs to an experience. Remove the experience from the journey to drop its days.",
            ], 422);
        }

        // Free the nights this day was holding before the row that names them
        // goes. Once the day is deleted there is nothing left to look them up by.
        $rooms = app(\App\Services\RoomAvailabilityService::class);
        foreach (TripDayService::where('trip_day_id', $day->id)->pluck('id') as $serviceId) {
            $rooms->releaseForTripDayService((int) $serviceId);
        }

        $day->delete();

        $days = TripDay::where("trip_id", $tripId)->orderBy("sort_order")->get();
        foreach ($days as $i => $d) {
            $d->update(["day_number" => $i + 1, "sort_order" => $i]);
        }

        if ($trip) {
            $trip->refresh();
            // The itinerary is a day shorter, so the dates and the end date move,
            // and the rooms held on them with them.
            $this->redateTripDays($trip);
            $this->rebookRoomsForTrip($trip->fresh());
            // A region is on a trip because something on the trip goes there.
            $this->syncTripRegions($trip);
            // And the total has to stop counting the day that is gone. Not
            // guarded the way repriceTrip() is: that guard keeps a trip that
            // never had days from being written to zero, but this one had a
            // day a moment ago. Taking the last one off left its price on the
            // bill, an Extra Day charged on a trip with no days (HECO,
            // 2026-11-21). Zero is the right answer here.
            app(CostCalculatorService::class)->calculate($trip->fresh());
        }

        return response()->json(["success" => true]);
    }

    protected function getDayServices(Request $request): JsonResponse
    {
        $services = TripDayService::where("trip_day_id", $request->day_id)
            ->with("serviceProvider")
            ->orderBy("sort_order")
            ->get();
        return response()->json(["services" => $services]);
    }

    protected function addDayService(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "day_id" => "required|integer|exists:trip_days,id",
            "service_type" => "required|in:accommodation,transport,guide,activity,meal,other",
            // Somebody has to be paid for every line (HECO's feedback,
            // 2026-10-28): it is what makes a trip's payables complete when it
            // is confirmed.
            // Extra (stored as 'other': flights, permits, oxygen, laundry) has
            // no provider to name (answers, 2026-11-12, Q2). Every other kind does.
            "service_provider_id" => "required_unless:service_type,other|nullable|integer|exists:service_providers,id",
            "sp_pricing_id" => "nullable|integer|exists:sp_pricing,id",
            "room_quantity" => "nullable|integer|min:1|max:500",
            "cost" => "nullable|numeric|min:0",
            "actual_cost" => "nullable|numeric|min:0|max:99999999",
            "price_basis" => "nullable|in:flat,per_person",
        ], [
            "service_provider_id.required_unless" => "Choose the service provider. If they are not in the list, add them with New provider.",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        // The rate has to belong to the provider being billed, and be for the
        // service being added.
        //
        // Only the ids were checked, so any rate could be hung on any provider:
        // a Spiti hotel's room went onto an Everest day, and the same room was
        // then billed to a different provider entirely. `createProviderInvoices`
        // pays whoever `service_provider_id` names, so that is somebody else's
        // money. `pinnedRatesValid` has done this check for trip-level pins all
        // along; it was simply never applied here.
        if (! $this->pinnedRatesValid([[
            $request->service_provider_id,
            $request->sp_pricing_id,
            $request->service_type,
        ]])) {
            return response()->json([
                "error" => "That rate does not belong to this provider, or is not a live rate for this kind of service.",
            ], 422);
        }

        // No region check on the provider: trips often span regions, and HECO
        // asked for any provider to be usable on any trip (answers,
        // 2026-11-12, Q2).

        // And the rooms have to exist on the night they are wanted.
        //
        // The booking call has always refused to overbook, but nothing read its
        // answer: the service row was written, the traveller billed, and HCT
        // told it worked, while no room was held and the host was never even
        // emailed. Three trips took the same two-suite property this way.
        if ($err = $this->roomsUnavailableError(
            (int) $request->sp_pricing_id,
            (string) $request->service_type,
            (int) $request->day_id,
            (int) ($request->room_quantity ?: 1),
        )) {
            return $err;
        }

        $service = TripDayService::create([
            "trip_day_id" => $request->day_id,
            "service_provider_id" => $request->service_provider_id,
            "sp_pricing_id" => $request->sp_pricing_id,
            "room_quantity" => $request->room_quantity,
            "service_type" => $request->service_type,
            "description" => $request->description,
            "from_location" => $request->from_location,
            "to_location" => $request->to_location,
            "cost" => $request->cost ?? 0,
            "price_basis" => $request->input('price_basis') ?: TripDayService::BASIS_FLAT,
            "is_included" => $request->boolean("is_included", false),
            "notes" => $request->notes,
            "actual_cost" => TripDayService::actualOrNull($request->input('actual_cost'), $request->cost ?? 0),
        ]);

        // If this accommodation service was tied to a specific room category,
        // allocate held rooms in sp_room_bookings for the day's date.
        $this->allocateRoomsForTripService($service);
        $this->repriceTrip($service->tripDay?->trip);

        return response()->json(array_filter([
            "success" => true,
            "service" => $service,
            // A hotel on a night the experience already covers is sometimes
            // right and sometimes a bed paid for twice. Only HCT can tell which,
            // so they are told rather than stopped.
            "stacking_warning" => $request->service_type === 'accommodation'
                ? $this->accommodationAlreadyIncluded(
                    TripDay::with('trip')->find($request->day_id)?->trip ?? new Trip(),
                    (int) $request->day_id,
                  )
                : null,
        ], fn ($v) => $v !== null));
    }

    /**
     * The lines on a trip's days that a provider is owed for: one with a
     * provider that the traveller is charged for. A placeholder an experience
     * brings costs nothing, because its host is billed for the experience;
     * an actual cost written on one would bill the host twice.
     */
    private function providerDayServices(Trip $trip)
    {
        return TripDayService::whereIn('trip_day_id', $trip->tripDays()->select('id'))
            ->whereNotNull('service_provider_id')
            ->whereRaw('COALESCE(actual_cost, cost) > 0')
            ->where(fn ($q) => $q->where('cost', '>', 0)->orWhere('is_included', false))
            ->get();
    }

    /**
     * Record what a service on a trip actually cost, once it is known.
     *
     * Its own door, apart from editing the service: a paid trip refuses every
     * edit (LOCK_EDIT_KEYS), because those move the traveller's price, and the
     * real figure is usually only known after the traveller has paid. This
     * touches nothing the traveller is charged, only what the provider is.
     *
     * On a trip that has been confirmed the provider's bill follows the new
     * figure at once, but never below what they have already been paid.
     */
    protected function setServiceActualCost(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service_id' => 'required|integer|exists:trip_day_services,id',
            'actual_cost' => 'nullable|numeric|min:0|max:99999999',
        ]);

        $service = TripDayService::with('tripDay.trip')->findOrFail($data['service_id']);
        $trip = $service->tripDay?->trip;
        // On a cancelled trip the actual costs are the cancellation charges the
        // team set when cancelling; changed here, a provider's bill would go
        // back to the old figure.
        if ($trip && $trip->status === 'cancelled') {
            return response()->json(['error' => 'This trip is cancelled. Its actual costs are the cancellation charges set when it was cancelled.'], 422);
        }
        // An experience's own placeholder line: its host is paid for the
        // experience, so an actual cost here would pay them twice.
        if ((float) $service->cost <= 0 && $service->is_included) {
            return response()->json(['error' => 'This line is part of an experience, and its host is paid for the experience.'], 422);
        }
        // A provider pinned on the whole trip is billed from their rate, not
        // line by line, so the figure would be kept and change nothing.
        $pinnedTripWide = $trip && $service->service_provider_id && (int) match ($service->service_type) {
            'accommodation' => $trip->accommodation_provider_id,
            'transport' => $trip->vehicle_provider_id,
            'guide' => $trip->guide_provider_id,
            default => null,
        } === (int) $service->service_provider_id;
        $actual = TripDayService::actualOrNull($data['actual_cost'] ?? null, $service->cost);

        // The line and its bill move together or not at all: a figure below
        // what the provider has already been paid is refused, and the line is
        // left as it was.
        try {
            $bill = DB::transaction(function () use ($service, $trip, $actual) {
                $service->update(['actual_cost' => $actual]);

                if (! $trip || ! $service->service_provider_id
                    || ! in_array($trip->status, ['confirmed', 'running', 'completed'], true)) {
                    return null;
                }
                $bill = $this->restateDayServiceBill($trip, (int) $service->service_provider_id, (string) $service->service_type);
                if (is_string($bill)) {
                    throw new \DomainException($bill);
                }

                return $bill;
            });
        } catch (\DomainException $refused) {
            return response()->json(['error' => $refused->getMessage()], 422);
        }

        return response()->json(array_filter([
            'success' => true,
            'actual_cost' => $service->fresh()->actual_cost,
            'bill_due' => $bill?->amount_due,
            'note' => $pinnedTripWide
                ? 'Saved. This provider is booked for the whole trip, so their bill comes from their rate, not from this line.'
                : null,
        ], fn ($v) => $v !== null));
    }

    /**
     * Bring a provider's bill for one kind of service on a trip into line with
     * the actual costs of their lines.
     *
     * Returns the bill, null when there is none to keep (a provider pinned on
     * the whole trip is billed from their rate instead), or a message when the
     * new total would fall below what they have already been paid.
     */
    private function restateDayServiceBill(Trip $trip, int $providerId, string $serviceType): SpPayment|string|null
    {
        $pinned = match ($serviceType) {
            'accommodation' => $trip->accommodation_provider_id,
            'transport' => $trip->vehicle_provider_id,
            'guide' => $trip->guide_provider_id,
            default => null,
        };
        if ((int) $pinned === $providerId) {
            return null;
        }

        $peopleFactor = $this->peopleFactorFor($trip);
        $due = (int) round($this->providerDayServices($trip)
            ->where('service_provider_id', $providerId)
            ->where('service_type', $serviceType)
            ->sum(fn ($s) => $s->actualGroupCost($peopleFactor)));

        $bill = SpPayment::where('trip_id', $trip->id)
            ->where('service_provider_id', $providerId)
            ->where('service_type', $serviceType)
            ->first();

        if (! $bill) {
            if ($due <= 0) {
                return null;
            }

            return SpPayment::create([
                'trip_id' => $trip->id,
                'service_provider_id' => $providerId,
                'service_type' => $serviceType,
                'amount_due' => $due,
                'amount_paid' => 0,
                'balance' => $due,
                'notes' => 'Auto-generated from the actual cost.',
            ]);
        }

        $paid = (float) $bill->amount_paid;
        if ($due < $paid) {
            return 'This provider has already been paid Rs ' . number_format($paid, 2) . ' for '
                . $serviceType . ' on this trip, so what they are owed cannot be set below that.';
        }
        $bill->update(['amount_due' => $due, 'balance' => round($due - $paid, 2)]);
        // Owing again on a trip that had closed: open it, or the debt is out
        // of sight (closed trips leave the Calendar, the Dashboard and the clock).
        if ($trip->stage === 'closed' && $trip->status !== 'cancelled' && (float) $bill->balance > 0.5) {
            $trip->update(['stage' => 'open']);
        }

        return $bill;
    }

    /**
     * The same vehicle or guide on several days at once.
     *
     * Written as one line on each day, so every day keeps its own cost and can
     * be changed or removed alone, and the providers' bills add up as they do
     * for lines put on by hand (HECO's feedback, 2026-12-23).
     */
    protected function addServiceToDays(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'trip_id' => 'required|integer|exists:trips,id',
            'service_type' => 'required|in:transport,guide',
            'service_provider_id' => 'required|integer|exists:service_providers,id',
            'description' => 'nullable|string|max:255',
            'cost' => 'required|numeric|min:0|max:99999999',
            'price_basis' => 'nullable|in:flat,per_person',
            'from_day' => 'required|integer|min:1',
            'to_day' => 'required|integer|gte:from_day',
        ], [
            'service_provider_id.required' => 'Choose the service provider.',
            'cost.required' => 'Give the cost per day.',
            'to_day.gte' => 'The last day cannot be before the first.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $trip = Trip::findOrFail($request->trip_id);
        $days = $trip->tripDays()->whereBetween('day_number', [(int) $request->from_day, (int) $request->to_day])->get();
        if ($days->isEmpty()) {
            return response()->json(['error' => 'This trip has no days yet. Add them in the Trip Itinerary tab first.'], 422);
        }

        // A day that already has this provider for this service is left alone,
        // so pressing the button twice does not charge it twice.
        $taken = TripDayService::whereIn('trip_day_id', $days->pluck('id'))
            ->where('service_type', $request->service_type)
            ->where('service_provider_id', $request->service_provider_id)
            ->pluck('trip_day_id')->all();
        $free = $days->reject(fn (TripDay $day) => in_array($day->id, $taken));

        DB::transaction(function () use ($free, $request, $trip) {
            foreach ($free as $day) {
                TripDayService::create([
                    'trip_day_id' => $day->id,
                    'service_provider_id' => $request->service_provider_id,
                    'service_type' => $request->service_type,
                    'description' => trim((string) $request->description) ?: null,
                    'cost' => $request->cost,
                    'price_basis' => $request->input('price_basis') ?: TripDayService::BASIS_FLAT,
                    'is_included' => false,
                ]);
            }
            $this->repriceTrip($trip);
        });

        return response()->json([
            'success' => true,
            'added' => $free->count(),
            'skipped' => $days->count() - $free->count(),
        ]);
    }

    protected function editDayService(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            "service_id" => "required|integer|exists:trip_day_services,id",
            "service_type" => "nullable|in:accommodation,transport,guide,activity,meal,other",
            "service_provider_id" => "sometimes|nullable|integer|exists:service_providers,id",
            "sp_pricing_id" => "nullable|integer|exists:sp_pricing,id",
            "room_quantity" => "nullable|integer|min:1|max:500",
            "cost" => "nullable|numeric|min:0",
            "price_basis" => "nullable|in:flat,per_person",
        ]);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $service = TripDayService::findOrFail($request->service_id);
        $oldPricingId = $service->sp_pricing_id;
        $oldQty = $service->room_quantity;

        // Only an Extra line may be without a provider, or a line that came with
        // an experience: that one is paid for through the experience, so it has
        // nobody to name until it is given a cost of its own. Refusing it meant
        // such a line could not even have its wording corrected (HECO,
        // 2026-12-23).
        $costAfter = (float) ($request->has('cost') ? $request->cost : $service->cost);
        $paidByExperience = $service->is_included && ! $service->service_provider_id && $costAfter <= 0;
        $typeAfter = $request->service_type ?: $service->service_type;
        $providerAfter = $request->has('service_provider_id') ? $request->service_provider_id : $service->service_provider_id;
        if ($typeAfter !== 'other' && ! $providerAfter && ! $paidByExperience) {
            return response()->json(["error" => "Choose the service provider. Only an Extra can be left without one."], 422);
        }

        // Asked before anything is written, so a change the property cannot
        // honour leaves the row exactly as it was. What this row already holds
        // is not counted against it - only what the change asks for on top.
        // A room cleared, or left behind with its provider, is not asked for.
        $providerChanges = $request->has('service_provider_id') && (int) $request->service_provider_id !== (int) $service->service_provider_id;
        $roomAfter = $request->has('sp_pricing_id') ? $request->sp_pricing_id : ($providerChanges ? null : $oldPricingId);
        if ($err = $this->roomsUnavailableError(
            (int) $roomAfter,
            (string) ($request->service_type ?: $service->service_type),
            (int) $service->trip_day_id,
            (int) ($request->room_quantity ?: $oldQty ?: 1),
            $service->id,
        )) {
            return $err;
        }

        // Provider, room and cost are one change, so they are saved together or
        // not at all. Sent as separate saves, the room was taken and then let go
        // by the provider change that followed it (2026-12-24).
        DB::beginTransaction();
        if ($providerChanges) {
            $service->update(['service_type' => $typeAfter]);
            $changed = $this->changeDayServiceProvider($request);
            if ($changed->getStatusCode() !== 200) {
                DB::rollBack();
                return $changed;
            }
            $service->refresh();
            $oldPricingId = $service->sp_pricing_id;
            $oldQty = $service->room_quantity;
            // With no cost typed, the room chosen names the price.
            if (! $request->filled('cost') && $request->filled('sp_pricing_id')) {
                $service->update(['cost' => SpPricing::whereKey($request->sp_pricing_id)->value('price') ?? $service->cost]);
            }
        }

        $service->update($request->only([
            "service_provider_id", "sp_pricing_id", "room_quantity",
            "service_type", "description",
            "from_location", "to_location", "cost", "price_basis", "is_included", "notes",
        ]));
        DB::commit();

        // Room booking sync: if the room category or quantity changed, release the
        // old allocation and create a new one. (Same pricing/qty = no-op.)
        $service->refresh();
        if ($oldPricingId !== $service->sp_pricing_id || $oldQty !== $service->room_quantity) {
            app(\App\Services\RoomAvailabilityService::class)->releaseForTripDayService($service->id);
            $this->allocateRoomsForTripService($service);
        }
        $this->repriceTrip($service->tripDay?->trip);

        return response()->json(["success" => true]);
    }

    protected function removeDayService(Request $request): JsonResponse
    {
        // Free up any held room bookings before deleting the service.
        app(\App\Services\RoomAvailabilityService::class)->releaseForTripDayService((int) $request->service_id);
        $trip = TripDayService::find($request->service_id)?->tripDay?->trip;
        TripDayService::destroy($request->service_id);
        $this->repriceTrip($trip);
        return response()->json(["success" => true]);
    }

    /**
     * If a TripDayService is an Accommodation tied to a specific sp_pricing
     * row (room category), create sp_room_bookings rows for the trip day's
     * date with the requested quantity. Held = trip not yet confirmed;
     * promoted to confirmed when trip status flips.
     */
    /**
     * Refuse a room pin the property cannot actually honour.
     *
     * Returns the response to send, or null when the night is fine. Only asks
     * about a pin tied to a real room category - everything else is a service
     * with no inventory behind it.
     *
     * $ignoreServiceId lets an edit ask "besides what this row already holds",
     * so changing a description on a fully-booked night is not refused by the
     * row's own booking.
     */
    protected function roomsUnavailableError(
        int $pricingId, string $serviceType, int $dayId, int $wanted, ?int $ignoreServiceId = null,
    ): ?JsonResponse {
        if ($serviceType !== 'accommodation' || ! $pricingId) {
            return null;
        }

        $day = TripDay::find($dayId);
        if (! $day || ! $day->date) {
            return null;   // no date to check against; the booking is made later
        }

        $svc = app(\App\Services\RoomAvailabilityService::class);
        $free = $svc->availableForCategory($pricingId, $day->date);

        if ($ignoreServiceId) {
            $free += (int) SpRoomBooking::where('sp_pricing_id', $pricingId)
                ->where('trip_day_service_id', $ignoreServiceId)
                ->whereDate('date', $day->date)
                ->active()
                ->sum('quantity');
        }

        if ($wanted <= $free) {
            return null;
        }

        $when = $day->date->format('j M Y');
        $category = SpPricing::whereKey($pricingId)->value('room_category') ?: 'That room';

        return response()->json([
            "error" => $free > 0
                ? "{$category} has only {$free} left on {$when}, and {$wanted} were asked for."
                : "{$category} is fully booked on {$when}. Pick another category or another night.",
        ], 422);
    }

    protected function allocateRoomsForTripService(TripDayService $service): void
    {
        if ($service->service_type !== 'accommodation' || !$service->sp_pricing_id) return;
        $qty = (int) ($service->room_quantity ?: 1);
        $day = TripDay::with('trip')->find($service->trip_day_id);
        if (!$day || !$day->date) return;
        $tripStatus = $day->trip?->status;
        // Running is confirmed too: the trip is paid and under way.
        $bookingStatus = in_array($tripStatus, ['confirmed', 'running'], true) ? 'confirmed' : 'held';
        app(\App\Services\RoomAvailabilityService::class)->book(
            spPricingId: $service->sp_pricing_id,
            tripId: $day->trip_id,
            tripDayServiceId: $service->id,
            date: $day->date,
            quantity: $qty,
            status: $bookingStatus,
            source: 'trip_manager'
        );
    }

    protected function changeDayServiceProvider(Request $request): JsonResponse
    {
        $service = TripDayService::with('tripDay.trip')->findOrFail($request->service_id);
        $newSpId = $request->service_provider_id;
        // A line keeps a provider: one can be swapped for another, never taken
        // off. Except an Extra, which needs none (answers, 2026-11-12, Q2).
        if (! $newSpId && $service->service_type !== 'other') {
            return response()->json(['error' => 'Choose the service provider. Only an Extra can be left without one.'], 422);
        }
        $date = $service->tripDay->date;
        $trip = $service->tripDay->trip;

        // Validate the target is a real, approved provider before assigning it -
        // otherwise a day service could be pinned to an unapproved/non-existent
        // provider with untracked cost (NEW-B).
        if ($newSpId) {
            $sp = ServiceProvider::find($newSpId);
            if (!$sp || $sp->status !== 'approved') {
                return response()->json(['error' => 'Selected provider is not available.'], 422);
            }
        }

        $availabilityService = new SpAvailabilityService();

        // Release any per-room bookings under the old SP for this service.
        app(\App\Services\RoomAvailabilityService::class)->releaseForTripDayService($service->id);

        // Release old booking if the service had an SP
        if ($service->service_provider_id) {
            $availabilityService->releaseBooking($service->id);
        }

        // Check availability and book new SP
        if ($newSpId && $date) {
            if (!$availabilityService->isAvailableOnDate($newSpId, $date)) {
                return response()->json(['error' => 'This service provider is not available on ' . $date->format('d M Y')], 422);
            }
            // A hotel that counts its rooms is booked by the room. Taking its
            // whole day here showed every other room as full.
            $countsRooms = $service->service_type === 'accommodation'
                && SpPricing::where('service_provider_id', $newSpId)->where('service_type', 'accommodation')
                    ->where('is_active', true)->where('approval_status', 'approved')->where('total_rooms', '>', 0)->exists();
            if (! $countsRooms) {
                $availabilityService->bookForTrip($newSpId, $trip->id, $service->id, $date);
            }
        }

        // Update pricing from SpPricing if available
        // The actual cost was what the LAST provider was paid; a new one is
        // paid the cost until their own figure is written.
        // The room belonged to the last provider too.
        $updateData = ['service_provider_id' => $newSpId, 'actual_cost' => null, 'sp_pricing_id' => null, 'room_quantity' => null];
        if ($newSpId) {
            $pricing = SpPricing::where('service_provider_id', $newSpId)
                ->where('service_type', $service->service_type)
                ->where('is_active', true)
                ->where('approval_status', 'approved')
                ->first();
            if ($pricing) {
                $updateData['cost'] = $pricing->price;
            }
        }

        $service->update($updateData);
        // Reflect the provider's cost in the trip total immediately (NEW-C) -
        // otherwise the day-level assign leaves a stale final_price.
        if ($trip) {
            app(CostCalculatorService::class)->calculate($trip);
        }
        return response()->json(["success" => true]);
    }

    protected function requestAiRecalculation(Request $request): JsonResponse
    {
        $trip = Trip::with(["tripDays.experiences.experience", "tripDays.services", "tripRegions.region", "user"])->findOrFail($request->trip_id);

        $promptBuilder = app(PromptBuilderService::class);
        $promptData = $promptBuilder->build("itinerary_optimization", [
            "trip_json" => $trip->toJson(),
            "instruction" => $request->get("instruction", "Optimize this itinerary for cost and experience balance"),
        ]);

        $messages = [];
        if ($promptData) {
            $messages[] = ["role" => "system", "content" => $promptData["system_prompt"]];
            $messages[] = ["role" => "user", "content" => $promptData["user_prompt"]];
        } else {
            $messages[] = ["role" => "system", "content" => "You are an itinerary optimization AI. Analyze the trip and suggest improvements."];
            $messages[] = ["role" => "user", "content" => "Optimize this trip: " . $trip->toJson()];
        }

        $aiResponse = $this->callAi($messages);
        $responseText = $aiResponse["content"] ?? "AI is currently unavailable.";

        $trip->update(["ai_raw_response" => $responseText]);

        return response()->json(["success" => true, "response" => $responseText]);
    }

    /**
     * Price a trip again after something its price is made of has changed.
     *
     * The Trip Manager used to leave this to a Recalculate button, so a line
     * added or taken off showed the old price until somebody remembered to
     * press it. A trip with no itinerary is left alone, because calculating it
     * writes every cost column to zero. Nothing here touches a paid trip: the
     * edits that call this are in LOCK_EDIT_KEYS and refused on one first.
     */
    private function repriceTrip(?Trip $trip): void
    {
        if ($trip && ($trip->tripDays()->exists() || $trip->selectedExperiences()->exists())) {
            app(CostCalculatorService::class)->calculate($trip->fresh());
        }
    }

    // ===========================
    // SP APPLICATION
    // ===========================


    protected function submitSpApplication(Request $request): JsonResponse
    {
        // The portal's /join wizard and the provider app both file the same
        // application, so both go through AuthService. Nothing here is
        // portal-specific except the session login below.
        $result = app(AuthService::class)->submitProviderApplication(
            $request->all(),
            array_values((array) $request->file('documents', [])),
        );

        // Only the web has a session - the mobile API is stateless and signs
        // in afterwards with the password the applicant just chose.
        if ($result['user'] && $request->hasSession()) {
            Auth::login($result['user']);
            $request->session()->regenerate();
        }

        return response()->json($result['body'], $result['status']);
    }



    /**
     * Normalise a multi-select application field to a clean list (or null).
     * The wizard posts these as `field[]`; a single value arrives as a scalar.
     */
    protected function applicationArray(Request $request, string $key): ?array
    {
        $val = $request->input($key);
        if ($val === null) return null;
        $val = array_values(array_filter((array) $val, fn($v) => $v !== null && $v !== ''));
        return $val ?: null;
    }




    /**
     * Send a mail without letting failures break the calling action.
     * Errors are logged with the supplied tag for traceability.
     */
    /**
     * Does this column refuse a null?
     *
     * Asked of the schema rather than kept as a list here, because a list here
     * would be right on the day it was written and wrong after the next
     * migration - and being wrong would mean either a 500 nobody expected or a
     * value quietly dropped. Cached for the request; the schema does not
     * change under a running one.
     */
    protected function columnRefusesNull(string $table, string $column): bool
    {
        static $known = [];

        if (! isset($known[$table])) {
            $known[$table] = [];
            foreach (DB::select("SHOW COLUMNS FROM `{$table}`") as $c) {
                $known[$table][$c->Field] = $c->Null === 'NO';
            }
        }

        return $known[$table][$column] ?? false;
    }

    protected function sendMail(string $to, $mailable, string $tag = ''): void
    {
        // Sent after the response, not before it.
        //
        // An SMTP round trip is seconds of wall clock, and on Windows PHP
        // charges that to max_execution_time. A signup that also had documents
        // to receive, store and resize was spending its whole 30s budget and
        // dying mid-request - leaving the uploaded files on disk with no
        // application to belong to.
        //
        // defer() and not queue(): the mail still goes out from this same
        // process, so nothing depends on a worker being up, but the caller has
        // already had its answer by the time we start talking to the mail
        // server. Laravel skips deferred work when the response failed, which
        // is what we want - no "application received" for one that wasn't.
        defer(function () use ($to, $mailable, $tag) {
            try {
                Mail::to($to)->send($mailable);
            } catch (\Throwable $e) {
                Log::error('Mail send failed [' . $tag . ']: ' . $e->getMessage(), [
                    'to' => $to,
                    'mailable' => get_class($mailable),
                ]);
            }
        });
    }

    // ===========================
    // SETTINGS & PDF
    // ===========================

    protected function getSettings(Request $request): JsonResponse
    {
        // Use ?: not the second arg of get() - `?group=` (empty string after
        // ConvertEmptyStringsToNull middleware) would otherwise filter to "" and
        // return [] instead of the default 'general' group.
        $group = $request->input("group") ?: "general";
        $settings = Setting::where("group", $group)->get();
        return response()->json(["settings" => $settings]);
    }

    protected function saveSettings(Request $request): JsonResponse
    {
        $settings = $request->get("settings", []);
        if (!is_array($settings)) {
            return response()->json(["error" => "Invalid settings payload"], 422);
        }
        // Whitelist: only keys that already exist as Setting rows may be updated,
        // so arbitrary/injection keys are rejected. Each key keeps its own group.
        // No hardcoded list - the DB is the single source of truth; a genuinely
        // new setting must be seeded first before it becomes editable here.
        $existing = Setting::whereIn("key", array_keys($settings))->get()->keyBy("key");
        $rejected = array_values(array_diff(array_keys($settings), $existing->keys()->all()));
        if (!empty($rejected)) {
            Log::warning("saveSettings rejected unknown setting keys", [
                "keys" => $rejected,
                "user_id" => auth()->id(),
            ]);
        }
        $applied = [];
        foreach ($settings as $key => $value) {
            if ($existing->has($key)) {
                Setting::setValue($key, $value, $existing[$key]->group);
                $applied[$key] = $value;
            }
        }
        $this->logActivity('settings_updated', 'Setting', null, ['keys' => array_keys($applied)]);
        return response()->json(["success" => true, "rejected" => $rejected]);
    }

    protected function getPdfTemplates(Request $request): JsonResponse
    {
        $templates = PdfTemplate::all();
        return response()->json(["templates" => $templates]);
    }

    protected function savePdfTemplate(Request $request): JsonResponse
    {
        $rules = [
            "name" => "required|string|max:255",
            "key" => [
                "required", "string", "max:100",
                \Illuminate\Validation\Rule::unique("pdf_templates", "key")->ignore($request->id),
            ],
            "paper_size" => "nullable|string|max:20",
            "orientation" => "nullable|in:portrait,landscape",
        ];
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(["error" => $validator->errors()->first()], 422);
        }

        $data = $request->only(["name", "key", "header_html", "footer_html", "css", "paper_size", "orientation"]);
        if ($request->filled("id")) {
            $template = PdfTemplate::findOrFail($request->id);
            $template->update($data);
        } else {
            $template = PdfTemplate::create($data);
        }
        return response()->json(["success" => true, "template" => $template]);
    }

    // ===========================
    // SP AVAILABILITY (Portal - logged-in SP)
    // ===========================

    /**
     * Resolve the currently logged-in SP and verify the application is approved.
     * Mirrors SpMiddleware's gate so AJAX handlers don't accept calls from
     * pending/rejected applicants who bypass the dashboard route.
     * Returns [ServiceProvider, null] on success or [null, JsonResponse] on failure.
     *
     * @return array{0: ?ServiceProvider, 1: ?JsonResponse}
     */
    protected function resolveApprovedSp(): array
    {
        $user = Auth::user();
        if (!$user || !$user->isServiceProvider()) {
            return [null, response()->json(['error' => 'Unauthorized'], 403)];
        }
        $sp = ServiceProvider::where('user_id', $user->id)->first();
        if (!$sp) {
            return [null, response()->json(['error' => 'No provider found'], 404)];
        }

        // canSignIn(), not status === 'approved'. Being hidden takes a member
        // out of what travellers are shown; it does not stop them keeping their
        // own rates and availability current, and SpMiddleware has always let
        // them through. Testing the literal here locked a hidden provider out
        // of every endpoint while the app was still told can_sign_in: true, so
        // they got a dashboard where nothing worked.
        if (!$sp->canSignIn()) {
            return [null, response()->json(['error' => $this->spStatusMessage($sp)], 403)];
        }
        return [$sp, null];
    }

    /**
     * Why a provider cannot work, in words they can act on.
     *
     * Banned and hidden read the same on purpose: which of the two it is, and
     * why, is HCT's business and the wording must not let them work it out.
     */
    protected function spStatusMessage(ServiceProvider $sp): string
    {
        return match (true) {
            $sp->isBanned() => 'This account is currently out of service. Please contact HCT.',
            $sp->status === 'rejected' => 'Your service provider application was not approved. Please contact HCT for details.',
            default => 'Your service provider application is under review. You will get an email once it is approved.',
        };
    }

    /**
     * The month a calendar request asks for.
     *
     * A cast alone let anything through: `year=abc` became 0 and `month=99` was
     * carried into the following year, so the calendar answered for a month
     * nobody asked about instead of saying the request was wrong.
     */
    protected function validateCalendarMonth(Request $request): ?JsonResponse
    {
        $validator = Validator::make($request->only(['year', 'month']), [
            'year'  => 'nullable|integer|min:2000|max:2100',
            'month' => 'nullable|integer|min:1|max:12',
        ]);

        return $validator->fails()
            ? response()->json(['error' => $validator->errors()->first()], 422)
            : null;
    }

    /**
     * The days a block/unblock request names.
     *
     * Each one is parsed downstream, so anything that is not a date reached
     * Carbon and came back as a 500 with no explanation.
     */
    protected function validateCalendarDates(Request $request): ?JsonResponse
    {
        $validator = Validator::make($request->only(['dates', 'notes']), [
            'dates'   => 'required|array|min:1|max:400',
            'dates.*' => 'required|date_format:Y-m-d',
            'notes'   => 'nullable|string|max:1000',
        ], [
            'dates.required'   => 'No dates provided',
            'dates.*.required' => 'Every date must be a day, written as YYYY-MM-DD.',
            'dates.*.date_format' => 'Every date must be a day, written as YYYY-MM-DD.',
        ]);

        return $validator->fails()
            ? response()->json(['error' => $validator->errors()->first()], 422)
            : null;
    }

    protected function getSpCalendar(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveApprovedSp();
        if ($err) return $err;
        if ($err = $this->validateCalendarMonth($request)) return $err;

        $year = (int) ($request->year ?: now()->year);
        $month = (int) ($request->month ?: now()->month);

        $service = new SpAvailabilityService();
        $calendar = $service->getMonthCalendar($sp->id, $year, $month);
        $rooms = $this->buildRoomCalendar($sp->id, $year, $month);

        return response()->json([
            'calendar' => $calendar,
            'rooms'    => $rooms,
            'ical_url' => $sp->ical_url,
            'ical_last_synced_at' => $sp->ical_last_synced_at?->format('d M Y H:i'),
        ]);
    }

    /**
     * Per-room-category availability for an SP across a date range.
     *
     * Used by:
     *   - Experience detail page (traveller-side "Stay options" widget)
     *   - Trip Manager edit-service modal (admin picking room category)
     *
     * Auth: HCT can query any SP; an SP can query their own; travellers
     * (logged in or guest) can query any approved SP (read-only - no
     * inventory write).
     *
     * Input:  service_provider_id, start_date (YYYY-MM-DD),
     *         end_date (optional - defaults to start_date)
     * Output: { sp_name, currency, dates: [...], categories: [
     *            { sp_pricing_id, room_category, total, available,
     *              rate, meal_plan, default_occupancy } ] }
     *
     * For multi-night ranges, the "available" count returned is the
     * MIN available across every night in the range (binding constraint).
     */
    protected function getRoomAvailability(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'service_provider_id' => 'required|integer|exists:service_providers,id',
            'start_date'          => 'nullable|date',
            'end_date'            => 'nullable|date|after_or_equal:start_date',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $sp = ServiceProvider::findOrFail($request->service_provider_id);

        // Approved-only - don't leak pending/rejected SP inventory.
        if ($sp->status !== 'approved') {
            return response()->json(['error' => 'Provider not approved'], 403);
        }

        $svc = app(\App\Services\RoomAvailabilityService::class);

        // Default: today + 1 night if no dates supplied. A stay is counted in
        // nights, so the two dates are arrival and departure - check in on the
        // 10th and out on the 12th and you have slept there twice, not three
        // times, and the room is free again on the 12th for somebody else.
        $start = $request->filled('start_date')
            ? \Carbon\Carbon::parse($request->start_date)->startOfDay()
            : now()->startOfDay();
        $end = $request->filled('end_date')
            ? \Carbon\Carbon::parse($request->end_date)->startOfDay()
            : $start->copy()->addDay();
        // Same day in both boxes is the admin asking about one day's rooms, not
        // a zero-night stay: read it as the one night beginning that day.
        if ($end->lte($start)) $end = $start->copy()->addDay();

        $nights = (int) $start->diffInDays($end);
        $lastNight = $end->copy()->subDay();

        // Pull each accommodation category. For multi-night, compute MIN
        // available across the range (the binding constraint).
        $rows = SpPricing::where('service_provider_id', $sp->id)
            ->where('service_type', 'accommodation')
            ->where('is_active', true)
            ->where('approval_status', 'approved')
            ->whereNotNull('total_rooms')
            ->orderBy('id')
            ->get();

        // Same rule as getCategoryProviders: a traveller is quoted the selling
        // price, never the provider's raw one. This endpoint is 'public' and
        // feeds the stay picker on the experience page, so shipping the raw rate
        // both undercut the quote the trip then charged and put the partner's
        // own pricing on the open web.
        // HCT is the exception: they are arranging the booking and need the
        // figure the partner is actually owed, so they get that one alongside.
        $markup = $sp->effectiveMarkupPercent();
        $forHct = Auth::check() && Auth::user()->isHct();

        $categories = $rows->map(function (SpPricing $row) use ($svc, $start, $lastNight, $markup, $forHct) {
            $minAvail = (int) $row->total_rooms;
            foreach (\Carbon\CarbonPeriod::create($start, $lastNight) as $d) {
                $minAvail = min($minAvail, $svc->availableForCategory($row->id, $d));
                if ($minAvail === 0) break;
            }
            return array_filter([
                'sp_pricing_id'     => $row->id,
                'room_category'    => $row->room_category ?: $row->category,
                'total'            => (int) $row->total_rooms,
                'available'        => $minAvail,
                'rate'             => round((float) $row->price * (1 + $markup / 100), 2),
                'rate_net'         => $forHct ? (float) $row->price : null,
                'meal_plan'        => $row->meal_plan,
                'default_occupancy' => $row->default_occupancy,
            ], fn ($v) => $v !== null);
        })->values();

        return response()->json([
            'sp_id'      => $sp->id,
            'sp_name'    => $sp->name,
            'start_date' => $start->format('Y-m-d'),
            'end_date'   => $end->format('Y-m-d'),
            'nights'     => $nights,
            'categories' => $categories,
        ]);
    }

    /**
     * Best-effort date extraction from a free-text user message. Used by
     * chatWithAi so first-turn "from 15-09 to 17-09" can ground stay
     * options without waiting for the AI to round-trip [TRIP_DETAILS].
     *
     * Returns [start_date, end_date] as YYYY-MM-DD strings (or nulls).
     */
    protected function extractDatesFromMessage(string $message): array
    {
        if ($message === '') return [null, null];
        $msg = ' ' . $message . ' ';
        // Match YYYY-MM-DD pairs first.
        if (preg_match_all('/(\d{4})-(\d{1,2})-(\d{1,2})/', $msg, $matches)) {
            $found = [];
            foreach ($matches[0] as $d) {
                try {
                    $found[] = \Carbon\Carbon::parse($d)->format('Y-m-d');
                } catch (\Throwable) {}
            }
            if (count($found) >= 1) {
                return [$found[0], $found[1] ?? null];
            }
        }
        // Fall back to "DD Month" / "Month DD" forms - best effort, single date.
        if (preg_match('/(\d{1,2})\s+(jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\s*(\d{2,4})?/i', $msg, $m)) {
            try {
                $year = $m[3] ?? null;
                $year = $year && strlen($year) <= 2 ? '20' . $year : $year;
                $parsed = \Carbon\Carbon::parse($m[1] . ' ' . $m[2] . ' ' . ($year ?: now()->year))->format('Y-m-d');
                return [$parsed, null];
            } catch (\Throwable) {}
        }
        return [null, null];
    }

    /**
     * Per-date per-room-category availability for a month. Used by SP and
     * admin calendars to show "Sgl 2/2 · Dbl 3/4" type breakdowns instead
     * of just the binary day-level status.
     *
     * @return array<string, array<int, array{room_category:string,total:int,available:int,booked:int}>>
     *   Keyed by YYYY-MM-DD.
     */
    protected function buildRoomCalendar(int $spId, int $year, int $month): array
    {
        $svc = app(\App\Services\RoomAvailabilityService::class);
        $start = \Carbon\Carbon::create($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth();
        $out = [];
        foreach (\Carbon\CarbonPeriod::create($start, $end) as $day) {
            $key = $day->format('Y-m-d');
            $cats = $svc->categoriesForDate($spId, $key)
                ->map(fn($c) => [
                    'room_category' => $c['room_category'],
                    'comfort_tier'  => $c['comfort_tier'] ?? null,
                    'total'         => $c['total'],
                    'available'     => $c['available'],
                    'booked'        => $c['booked'],
                ])
                ->values()
                ->all();
            if (!empty($cats)) $out[$key] = $cats;
        }
        return $out;
    }

    protected function spBlockDates(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveApprovedSp();
        if ($err) return $err;

        if ($err = $this->validateCalendarDates($request)) return $err;
        $dates = $request->input('dates', []);

        $service = new SpAvailabilityService();
        $result = $service->blockDates($sp->id, $dates, $request->notes);

        return response()->json([
            'success' => true,
            'blocked' => $result['blocked'],
            'conflicts' => $result['conflicts'],
        ]);
    }

    protected function spUnblockDates(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveApprovedSp();
        if ($err) return $err;
        if ($err = $this->validateCalendarDates($request)) return $err;

        $dates = $request->input('dates', []);

        $service = new SpAvailabilityService();
        $count = $service->unblockDates($sp->id, $dates);

        return response()->json(['success' => true, 'unblocked' => $count]);
    }

    protected function spSaveIcalUrl(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveApprovedSp();
        if ($err) return $err;

        $sp->update(['ical_url' => $request->ical_url ?: null]);

        return response()->json(['success' => true]);
    }

    protected function spSyncIcalNow(Request $request): JsonResponse
    {
        [$sp, $err] = $this->resolveApprovedSp();
        if ($err) return $err;
        if (!$sp->ical_url) return response()->json(['error' => 'No iCal URL configured'], 422);

        try {
            $syncService = new \App\Services\IcalSyncService();
            $result = $syncService->syncProvider($sp);
            return response()->json(['success' => true, 'synced' => $result]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Sync failed: ' . $e->getMessage()], 500);
        }
    }

    // ===========================
    // SP AVAILABILITY (Admin)
    // ===========================

    protected function adminGetSpCalendar(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user || !$user->isHct()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if ($err = $this->validateCalendarMonth($request)) return $err;

        $sp = ServiceProvider::findOrFail($request->service_provider_id);
        $year = (int) ($request->year ?: now()->year);
        $month = (int) ($request->month ?: now()->month);

        $service = new SpAvailabilityService();
        $calendar = $service->getMonthCalendar($sp->id, $year, $month);
        $rooms = $this->buildRoomCalendar($sp->id, $year, $month);

        return response()->json([
            'calendar' => $calendar,
            'rooms'    => $rooms,
            'provider_name' => $sp->name,
            'ical_url' => $sp->ical_url,
            'ical_last_synced_at' => $sp->ical_last_synced_at?->format('d M Y H:i'),
        ]);
    }

    protected function adminSpBlockDates(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user || !$user->isHct()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $sp = ServiceProvider::findOrFail($request->service_provider_id);
        $dates = $request->input('dates', []);
        if (empty($dates)) return response()->json(['error' => 'No dates provided'], 422);

        $service = new SpAvailabilityService();
        $result = $service->blockDates($sp->id, $dates, $request->notes);

        return response()->json([
            'success' => true,
            'blocked' => $result['blocked'],
            'conflicts' => $result['conflicts'],
        ]);
    }

    protected function adminSpUnblockDates(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user || !$user->isHct()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $sp = ServiceProvider::findOrFail($request->service_provider_id);
        $dates = $request->input('dates', []);
        if (empty($dates)) return response()->json(['error' => 'No dates provided'], 422);

        $service = new SpAvailabilityService();
        $count = $service->unblockDates($sp->id, $dates);

        return response()->json(['success' => true, 'unblocked' => $count]);
    }
}
