{{-- Trip Info tab content - included in trip-manager/layout.blade.php --}}
<div class="p-3">
    <form id="tripInfoForm">
        <div class="row">
            {{-- LEFT COLUMN --}}
            <div class="col-md-7">

                {{-- 1. Trip Identity --}}
                <div class="card mb-3">
                    <div class="card-header py-2">
                        <h6 class="mb-0"><i class="bi bi-tag"></i> Trip Identity</h6>
                    </div>
                    <div class="card-body">
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label class="form-label small fw-bold">Trip ID</label>
                                <input type="text" class="form-control form-control-sm bg-light" value="{{ $trip->trip_id }}" readonly>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label small fw-bold">Trip Name</label>
                                <input type="text" class="form-control form-control-sm" name="trip_name" value="{{ $trip->trip_name }}">
                            </div>
                            <div class="col-md-6">
                                {{-- Read, not chosen: a payment confirms the trip and its
                                     dates move it on. Only cancelling is somebody's call. --}}
                                <label class="form-label small fw-bold d-block">Status</label>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge bg-{{ ['confirmed' => 'success', 'running' => 'primary', 'completed' => 'secondary', 'cancelled' => 'danger'][$trip->status] ?? 'warning text-dark' }}">{{ \Illuminate\Support\Str::title(str_replace('_', ' ', $trip->status ?? '')) }}</span>
                                    @if(! in_array($trip->status, ['cancelled', 'completed'], true))
                                        <button type="button" class="btn btn-sm btn-outline-danger" id="btnCancelTrip"><i class="bi bi-x-circle"></i> Cancel trip</button>
                                    @endif
                                </div>
                                <small class="text-muted">Confirmed by a payment; Running and Completed follow the dates.</small>
                                {{-- What was said when it was cancelled (answers, 2026-11-12, Q4). --}}
                                @if($trip->status === 'cancelled' && $trip->cancelled_at)
                                    <div class="alert alert-secondary py-2 px-2 small mt-2 mb-0">
                                        <strong>{{ $trip->cancel_type === 'postponed' ? 'Postponed with credit' : 'Cancelled' }}</strong>
                                        on {{ $trip->cancelled_at->format('j M Y') }}.
                                        <div>Reason: {{ $trip->cancel_reason }}</div>
                                        <div>Refunded to the traveller: &#8377;{{ number_format((float) $trip->refund_amount, 2) }}
                                            &middot; Kept as credit: &#8377;{{ number_format((float) $trip->credit_kept, 2) }}</div>
                                    </div>
                                @endif
                            </div>
                            <div class="col-md-6">
                                {{-- Read, not chosen: a trip closes by itself once it has run
                                     and every payment on it is settled. --}}
                                <label class="form-label small fw-bold d-block">Stage</label>
                                <span class="badge bg-{{ $trip->stage === 'closed' ? 'secondary' : 'info text-dark' }}">{{ ucfirst($trip->stage ?? 'open') }}</span>
                                <small class="text-muted d-block">Closes by itself once the trip has run and every payment is settled.</small>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- 2. Group & Logistics --}}
                <div class="card mb-3">
                    <div class="card-header py-2">
                        <h6 class="mb-0"><i class="bi bi-people"></i> Group & Logistics</h6>
                    </div>
                    <div class="card-body">
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label class="form-label small fw-bold">Traveller Origin</label>
                                <select class="form-select form-select-sm custom-select" name="traveller_origin">
                                    <option value="">-- Select --</option>
                                    <option value="indian" {{ $trip->traveller_origin === 'indian' ? 'selected' : '' }}>Indian</option>
                                    <option value="foreigner" {{ $trip->traveller_origin === 'foreigner' ? 'selected' : '' }}>Foreigner</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-bold">Adults</label>
                                <input type="number" class="form-control form-control-sm" name="adults" value="{{ $trip->adults ?? 0 }}" min="0">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Children</label>
                                <input type="number" class="form-control form-control-sm" name="children" value="{{ $trip->children ?? 0 }}" min="0">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Infants</label>
                                <input type="number" class="form-control form-control-sm" name="infants" value="{{ $trip->infants ?? 0 }}" min="0">
                            </div>
                            {{-- The first day's date is the one typed; the end and the
                                 number of days are read off the itinerary (HECO's
                                 feedback, 2026-10-28). --}}
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Start Date <span class="text-muted fw-normal">(Day 1)</span></label>
                                <input type="text" class="form-control form-control-sm" id="startDateDisplay" readonly autocomplete="off" value="{{ $trip->start_date ? $trip->start_date->format('d-m-Y') : '' }}">
                                <input type="hidden" name="start_date" id="startDateInput" value="{{ $trip->start_date ? $trip->start_date->format('Y-m-d') : '' }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold">End Date <span class="text-muted fw-normal">(from the days)</span></label>
                                <input type="text" class="form-control form-control-sm" id="endDateDisplay" data-days="{{ $trip->tripDays()->max('day_number') ?: 0 }}" readonly disabled value="{{ $trip->end_date ? $trip->end_date->format('d-m-Y') : '' }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-bold">Days</label>
                                <input type="text" class="form-control form-control-sm" readonly disabled value="{{ $trip->tripDays()->count() }}">
                            </div>
                            {{-- Where the days come from was nowhere on this screen, so
                                 the end date read as broken (HECO, 2026-11-21). --}}
                            <div class="col-12 mt-1">
                                <div class="small text-muted"><i class="bi bi-info-circle"></i> Days and the end date come from the Trip Itinerary tab: add a day there and the end date moves with it.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Start Location</label>
                                <input type="text" class="form-control form-control-sm" name="start_location" value="{{ $trip->start_location }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">End Location</label>
                                <input type="text" class="form-control form-control-sm" name="end_location" value="{{ $trip->end_location }}">
                            </div>
                        </div>
                    </div>
                </div>

                {{-- 3. Pickup / Drop: every flight and train of the group, one line
                     each (HECO's feedback, 2026-12-24). The boxes carry no name;
                     travelLegs() in layout.blade.php reads them. --}}
                <div class="card mb-3">
                    <div class="card-header py-2">
                        <h6 class="mb-0"><i class="bi bi-geo-alt"></i> Pickup / Drop Details</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-2" id="travelTable" style="min-width: 640px;">
                                <thead>
                                    <tr class="small">
                                        <th class="px-1" style="width: 16%;">Direction</th>
                                        <th class="px-1" style="width: 13%;">Type</th>
                                        <th class="px-1" style="width: 15%;">Number</th>
                                        <th class="px-1">From - To</th>
                                        <th class="px-1" style="width: 16%;">Date</th>
                                        <th class="px-1" style="width: 15%;">Time</th>
                                        <th class="px-1" style="width: 34px;"></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" id="travelAdd"><i class="bi bi-plus-lg"></i> Add line</button>
                            <button type="button" class="btn btn-sm btn-success" id="travelSave">Save travel details</button>
                        </div>
                        @if(empty($trip->travel_legs) && ($trip->pickup_location || $trip->drop_location))
                            <p class="small text-muted mb-2">Written earlier -
                                Pickup: {{ $trip->pickup_location ?: '-' }}{{ $trip->pickup_time ? ' at ' . \Carbon\Carbon::parse($trip->pickup_time)->format('g:i A') : '' }},
                                Drop: {{ $trip->drop_location ?: '-' }}{{ $trip->drop_time ? ' at ' . \Carbon\Carbon::parse($trip->drop_time)->format('g:i A') : '' }}</p>
                        @endif
                        <div class="row g-2">
                            <div class="col-12">
                                <label class="form-label small fw-bold">Operations Notes</label>
                                <textarea class="form-control form-control-sm" name="operations_notes" rows="2">{{ $trip->operations_notes }}</textarea>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Transport and guide for several days at once, instead of adding
                     them day by day (HECO's feedback, 2026-12-23). The fields carry
                     no name, so Save Changes never sends them. --}}
                <div class="card mb-3">
                    <div class="card-header py-2">
                        <h6 class="mb-0"><i class="bi bi-car-front"></i> Transport / Guide for the Whole Trip</h6>
                    </div>
                    <div class="card-body">
                        @php $tsDays = $trip->tripDays->pluck('day_number')->sort()->values(); @endphp
                        @if($tsDays->isEmpty())
                            <div class="small text-muted">Add the days in the Trip Itinerary tab first. Then a vehicle or guide can be put on all of them here.</div>
                        @else
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold">Service</label>
                                    <select class="form-select form-select-sm custom-select" id="tsType">
                                        <option value="transport">Transport</option>
                                        <option value="guide">Guide</option>
                                    </select>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label small fw-bold">Service Provider</label>
                                    <select class="form-select form-select-sm custom-select" id="tsProvider">
                                        <option value="">Choose a provider</option>
                                        @foreach($providers as $p)
                                            <option value="{{ $p->id }}">{{ $p->name }} ({{ $p->provider_type }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small fw-bold">Description for customer</label>
                                    <input type="text" class="form-control form-control-sm" id="tsDesc" maxlength="255" placeholder="e.g. Innova with driver">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">From day</label>
                                    <select class="form-select form-select-sm custom-select" id="tsFromDay">
                                        @foreach($tsDays as $n)
                                            <option value="{{ $n }}">Day {{ $n }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">To day</label>
                                    <select class="form-select form-select-sm custom-select" id="tsToDay">
                                        @foreach($tsDays as $n)
                                            <option value="{{ $n }}" @selected($loop->last)>Day {{ $n }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Cost per day</label>
                                    <input type="number" class="form-control form-control-sm" id="tsCost" min="0" step="0.01">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Charged</label>
                                    <select class="form-select form-select-sm custom-select" id="tsBasis">
                                        <option value="flat">Whole group</option>
                                        <option value="per_person">Per person</option>
                                    </select>
                                </div>
                                <div class="col-12 d-flex align-items-center gap-2">
                                    <button type="button" class="btn btn-sm btn-success" id="tsAddBtn"><i class="bi bi-plus"></i> Add to these days</button>
                                    <span class="small text-muted" id="tsTotal"></span>
                                </div>
                                <div class="col-12 small text-muted">It goes on each day as its own line, so one day can still be changed or removed in the Trip Itinerary tab.</div>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- 4. Travel Preferences --}}
                <div class="card mb-3">
                    <div class="card-header py-2">
                        <h6 class="mb-0"><i class="bi bi-sliders"></i> Travel Preferences</h6>
                    </div>
                    <div class="card-body">
                        @php
                            // Option sets are sourced from the system_lists table (seeded by
                            // PreferenceListsSeeder) - the same source the traveller portal uses.
                            // accommodation_comfort / vehicle_comfort / guide_preference also drive
                            // provider filtering, so these must stay populated.
                            $prefOptions = \App\Models\SystemList::whereIn('list_type', [
                                    'accommodation_comfort', 'vehicle_comfort', 'guide_preference', 'travel_pace', 'budget_sensitivity',
                                ])
                                ->where('is_active', true)
                                ->orderBy('sort_order')
                                ->get()
                                ->groupBy('list_type')
                                ->map(fn ($rows) => $rows->pluck('name')->all())
                                ->all();

                            // Build the option list for a given field, preserving the trip's stored value
                            // even if it's a legacy/off-list string (so submitting the form doesn't wipe it).
                            $prefOptsFor = function (string $field) use ($prefOptions, $trip) {
                                $opts = $prefOptions[$field] ?? [];
                                $current = $trip->{$field};
                                if ($current !== null && $current !== '' && !in_array($current, $opts, true)) {
                                    array_unshift($opts, $current);
                                }
                                return $opts;
                            };
                        @endphp
                        <div class="row g-2">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Accommodation Comfort</label>
                                <select class="form-select form-select-sm custom-select" name="accommodation_comfort">
                                    <option value="">-- Select --</option>
                                    @foreach($prefOptsFor('accommodation_comfort') as $opt)
                                        <option value="{{ $opt }}" @selected($trip->accommodation_comfort === $opt)>{{ $opt }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Vehicle Comfort</label>
                                <select class="form-select form-select-sm custom-select" name="vehicle_comfort">
                                    <option value="">-- Select --</option>
                                    @foreach($prefOptsFor('vehicle_comfort') as $opt)
                                        <option value="{{ $opt }}" @selected($trip->vehicle_comfort === $opt)>{{ $opt }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Guide Preference</label>
                                <select class="form-select form-select-sm custom-select" name="guide_preference">
                                    <option value="">-- Select --</option>
                                    @foreach($prefOptsFor('guide_preference') as $opt)
                                        <option value="{{ $opt }}" @selected($trip->guide_preference === $opt)>{{ $opt }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Travel Pace</label>
                                <select class="form-select form-select-sm custom-select" name="travel_pace">
                                    <option value="">-- Select --</option>
                                    @foreach($prefOptsFor('travel_pace') as $opt)
                                        <option value="{{ $opt }}" @selected($trip->travel_pace === $opt)>{{ $opt }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Budget Sensitivity</label>
                                <select class="form-select form-select-sm custom-select" name="budget_sensitivity">
                                    <option value="">-- Select --</option>
                                    @foreach($prefOptsFor('budget_sensitivity') as $opt)
                                        <option value="{{ $opt }}" @selected($trip->budget_sensitivity === $opt)>{{ $opt }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Other Preferences</label>
                                <input type="text" class="form-control form-control-sm" name="other_preferences" placeholder="Comma separated" value="{{ is_array($trip->other_preferences) ? implode(', ', $trip->other_preferences) : $trip->other_preferences }}">
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Save Changes Button --}}
                <div class="mb-3">
                    <button type="submit" class="btn btn-success"><i class="bi bi-check-circle"></i> Save Changes</button>
                </div>

            </div>

            {{-- RIGHT COLUMN --}}
            <div class="col-md-5">

                {{-- 5. Who is on this trip.
                     Costs and a day-by-day plan were here from the start; the
                     one thing missing was who to ring when something goes wrong
                     on the ground. --}}
                <div class="card mb-3">
                    <div class="card-header py-2">
                        <h6 class="mb-0"><i class="bi bi-people-fill"></i> Who Is On This Trip</h6>
                    </div>
                    <div class="card-body py-2">
                        <div class="mb-2">
                            <div class="small fw-bold text-muted">Regions</div>
                            {{-- One HCT chose can be taken off here; one an experience
                                 brought goes when the experience does. --}}
                            @forelse($trip->tripRegions->filter(fn ($tr) => $tr->region)->unique('region_id') as $tr)
                                <span class="badge bg-light text-dark border">
                                    {{ $tr->region->name }}
                                    @if($tr->added_by === \App\Models\TripRegion::ADDED_BY_HCT)
                                        <i class="bi bi-x ms-1 tm-region-remove" role="button" title="Remove" data-region-id="{{ $tr->region_id }}"></i>
                                    @endif
                                </span>
                            @empty
                                <span class="small text-muted">No region yet - pick one below or add an experience.</span>
                            @endforelse
                            <div class="d-flex gap-1 mt-1">
                                <select class="form-select form-select-sm" id="tmRegionPick">
                                    <option value="">Add a region...</option>
                                    @foreach($regions as $r)
                                        <option value="{{ $r->id }}">{{ $r->name }}</option>
                                    @endforeach
                                </select>
                                <button type="button" class="btn btn-sm btn-outline-primary" id="tmRegionAdd">Add</button>
                            </div>
                        </div>

                        <div class="mb-2">
                            <div class="small fw-bold text-muted">Regional partners (HRP)</div>
                            @forelse($involved['hrps'] as $hrp)
                                <div class="small">
                                    <a href="{{ route('hct.providers.show', $hrp->id) }}" target="_blank">{{ $hrp->name }}</a>
                                    @if($hrp->phone_1)<span class="text-muted">&middot; {{ $hrp->phone_1 }}</span>@endif
                                </div>
                            @empty
                                <div class="small text-muted">No approved HRP in this trip's region.</div>
                            @endforelse
                        </div>

                        <div>
                            <div class="small fw-bold text-muted">Hosts and service partners</div>
                            @forelse($involved['others'] as $partner)
                                <div class="small">
                                    <a href="{{ route('hct.providers.show', $partner->id) }}" target="_blank">{{ $partner->name }}</a>
                                    <span class="text-muted">
                                        &middot; {{ strtoupper(implode('/', (array) $partner->provider_types)) }}
                                        @if($partner->phone_1) &middot; {{ $partner->phone_1 }} @endif
                                    </span>
                                </div>
                            @empty
                                <div class="small text-muted">Nobody is on this trip yet.</div>
                            @endforelse
                        </div>
                    </div>
                </div>

                {{-- 6. Financial Snapshot

                     Two questions were being answered in one running list, which
                     read as though the second was added to the first. It is not:
                     the three margins are shares OUT OF the total, not additions
                     TO it, and the calculator says so plainly - "What the
                     traveller actually pays: trip cost + GST. No margins on top."

                     So the block is two headed halves now. The old "Subtotal"
                     line went with the change: it was a word-for-word copy of
                     Total Cost sitting under the margins, which is exactly what
                     made the arithmetic look wrong.

                     Lines that are zero are left out. Five zeroes in a row said
                     nothing except "something is broken" to everybody who read
                     them, when the real answer is that nothing has been pinned to
                     a day yet - which is now written where the zeroes used to be. --}}
                @php
                    $pinned = [
                        'Transport'     => (float) ($trip->transport_cost ?? 0),
                        'Accommodation' => (float) ($trip->accommodation_cost ?? 0),
                        'Guide'         => (float) ($trip->guide_cost ?? 0),
                        'Activity'      => (float) ($trip->activity_cost ?? 0),
                        'Other'         => (float) ($trip->other_cost ?? 0),
                    ];
                    // Counted by what is pinned, not by what it costs. Summing
                    // the money missed a provider pinned at no charge and, worse,
                    // told HCT nothing was pinned when something was - so they
                    // pinned it twice.
                    $pinnedCount = \App\Models\TripDayService::whereIn(
                        'trip_day_id', \App\Models\TripDay::where('trip_id', $trip->id)->select('id')
                    )->whereNotNull('service_provider_id')->count();
                    $nothingPinned = $pinnedCount === 0;
                    $hctBuilt      = $trip->isHctBuilt();
                    // A custom-day trip carries an RP margin only with a project named.
                    $rpOff         = $hctBuilt && ! $trip->regenerative_project_id;
                    $margins       = (float) ($trip->margin_rp_amount ?? 0)
                                   + (float) ($trip->margin_hrp_amount ?? 0)
                                   + (float) ($trip->commission_hct_amount ?? 0);
                @endphp
                <div class="card mb-3">
                    <div class="card-header py-2 d-flex justify-content-between align-items-center">
                        <h6 class="mb-0"><i class="bi bi-currency-rupee"></i> Financial Snapshot</h6>
                    </div>
                    <div class="card-body p-0">

                        <div class="px-3 pt-2 pb-1">
                            <span class="badge bg-success bg-opacity-25 text-success-emphasis">WHAT THE TRAVELLER PAYS</span>
                        </div>
                        <table class="table table-sm table-borderless mb-0">
                            <tbody>
                                <tr><td class="ps-3 small text-muted">Experiences</td><td class="text-end pe-3 small">&#8377;{{ number_format($trip->experience_cost ?? 0, 2) }}</td></tr>
                                {{-- Not a column on the trip: the calculator works it out
                                     and puts it in the total without storing it, so the
                                     controller asks for it. --}}
                                @if (($singleSupplement ?? 0) > 0)
                                    <tr><td class="ps-3 small text-muted">Single Supplement
                                        <i class="bi bi-info-circle" title="Charged where an experience houses people and somebody has no room-mate."></i>
                                    </td><td class="text-end pe-3 small">&#8377;{{ number_format($singleSupplement, 2) }}</td></tr>
                                @endif
                                @foreach ($pinned as $label => $amount)
                                    @if ($amount > 0)
                                        <tr><td class="ps-3 small text-muted">{{ $label }}</td><td class="text-end pe-3 small">&#8377;{{ number_format($amount, 2) }}</td></tr>
                                    @endif
                                @endforeach
                                @if (($trip->extra_day_cost ?? 0) > 0)
                                    <tr>
                                        <td class="ps-3 small text-muted">Extra Days
                                            <i class="bi bi-info-circle" title="Days with nothing priced on them, charged at the rest or activity day rate from Settings. Set price on a day in Trip Itinerary to charge your own."></i>
                                        </td>
                                        <td class="text-end pe-3 small">&#8377;{{ number_format($trip->extra_day_cost, 2) }}</td>
                                    </tr>
                                @endif
                                <tr class="border-top"><td class="ps-3 small fw-bold">Total Cost</td><td class="text-end pe-3 small fw-bold">&#8377;{{ number_format($trip->total_cost ?? 0, 2) }}</td></tr>
                                <tr><td class="ps-3 small text-muted">Margins ({{ $rpOff ? '' : 'RP + ' }}HRP + HCT)</td><td class="text-end pe-3 small">&#8377;{{ number_format($margins, 2) }}</td></tr>
                                <tr><td class="ps-3 small text-muted">GST</td><td class="text-end pe-3 small">&#8377;{{ number_format($trip->gst_amount ?? 0, 2) }}</td></tr>
                                @if((float) $trip->credit_used > 0)
                                    <tr><td class="ps-3 small text-muted">Credit used</td><td class="text-end pe-3 small">- &#8377;{{ number_format((float) $trip->credit_used, 2) }}</td></tr>
                                @endif
                                <tr class="border-top bg-success bg-opacity-10">
                                    <td class="ps-3 fw-bold">Final Price</td>
                                    <td class="text-end pe-3 fw-bold text-success fs-6">&#8377;{{ number_format($trip->final_price ?? 0, 2) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        @if ($nothingPinned)
                            <p class="px-3 pt-1 mb-2 small text-muted">
                                <i class="bi bi-info-circle"></i>
                                No hotel, vehicle or guide is pinned to any day yet. Pin one on
                                the Trip Itinerary tab and it appears here as its own line.
                            </p>
                        @endif

                        <hr class="my-1">
                        <div class="px-3 pt-1 pb-1">
                            <span class="badge bg-secondary bg-opacity-25 text-body-secondary">MARGINS</span>
                            <div class="small text-muted mt-1">Added on top of the Total Cost. Set for this trip.</div>
                        </div>
                        @if ($hctBuilt)
                        <div class="px-3 pb-2">
                            <label class="form-label small text-muted mb-1" for="tmRpProject">Regenerative Project</label>
                            {{-- No name: saved on its own when picked, not with the form.
                                 autocomplete off: Firefox otherwise refills a pick the
                                 server refused, and it reads as saved after a refresh. --}}
                            <select class="form-select form-select-sm custom-select" id="tmRpProject" autocomplete="off">
                                <option value="">None (no RP margin)</option>
                                @foreach($rpProjects as $rp)
                                    <option value="{{ $rp->id }}" @selected($trip->regenerative_project_id == $rp->id)>{{ $rp->name }}</option>
                                @endforeach
                                <option value="new">+ Create new project</option>
                            </select>
                        </div>
                        @endif
                        <table class="table table-sm table-borderless mb-0">
                            <tbody>
                                @unless ($rpOff)
                                <tr>
                                    <td class="ps-3 small text-muted">RP Margin</td>
                                    <td class="text-end pe-3 small">
                                        <input type="number" class="form-control form-control-sm d-inline-block input-pct" name="margin_rp_percent" value="{{ $trip->margin_rp_percent ?? 0 }}" min="0" step="0.01"> %
                                    </td>
                                    <td class="text-end pe-3 small">&#8377;{{ number_format($trip->margin_rp_amount ?? 0, 2) }}</td>
                                </tr>
                                @endunless
                                <tr>
                                    <td class="ps-3 small text-muted">HRP Margin</td>
                                    <td class="text-end pe-3 small">
                                        <input type="number" class="form-control form-control-sm d-inline-block input-pct" name="margin_hrp_percent" value="{{ $trip->margin_hrp_percent ?? 0 }}" min="0" step="0.01"> %
                                    </td>
                                    <td class="text-end pe-3 small">&#8377;{{ number_format($trip->margin_hrp_amount ?? 0, 2) }}</td>
                                </tr>
                                <tr>
                                    <td class="ps-3 small text-muted">HCT Commission</td>
                                    <td class="text-end pe-3 small">
                                        <input type="number" class="form-control form-control-sm d-inline-block input-pct" name="commission_hct_percent" value="{{ $trip->commission_hct_percent ?? 0 }}" min="0" step="0.01"> %
                                    </td>
                                    <td class="text-end pe-3 small">&#8377;{{ number_format($trip->commission_hct_amount ?? 0, 2) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                {{-- 6. Payments from Traveller --}}
                <div class="card mb-3">
                    <div class="card-header py-2 d-flex justify-content-between align-items-center">
                        <h6 class="mb-0"><i class="bi bi-wallet2"></i> Payments from Traveller</h6>
                        <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="collapse" data-bs-target="#addPaymentCollapse"><i class="bi bi-plus"></i> Add Payment</button>
                    </div>
                    <div class="card-body p-0">
                        {{-- Add Payment Inline Form --}}
                        <div class="collapse" id="addPaymentCollapse">
                            <div class="p-3 bg-light border-bottom">
                                {{-- A div, not a form: this sits inside #tripInfoForm, and a
                                     form inside a form is dropped by the browser, so Record
                                     used to submit the trip info instead of the payment.
                                     No `required` on these fields either: they are part of
                                     #tripInfoForm, and an empty required box in a closed
                                     panel silently stopped Save Changes. The server checks. --}}
                                <div id="addPaymentForm">
                                    <div class="row g-2">
                                        <div class="col-md-4">
                                            <input type="number" class="form-control form-control-sm" name="amount" placeholder="Amount" step="0.01">
                                        </div>
                                        <div class="col-md-4">
                                            <input type="text" class="form-control form-control-sm" id="addPaymentDateDisplay" readonly autocomplete="off" value="{{ date('d-m-Y') }}">
                                            <input type="hidden" name="payment_date" id="addPaymentDateInput" value="{{ date('Y-m-d') }}">
                                        </div>
                                        <div class="col-md-4">
                                            <select class="form-select form-select-sm custom-select" name="mode">
                                                <option value="">-- Mode --</option>
                                                {{-- HECO's own list (Control Panel > System Lists), the same the Dashboard offers. --}}
                                                @foreach(\App\Models\SystemList::ofType('payment_mode')->where('is_active', true)->get() as $m)
                                                    <option value="{{ \Illuminate\Support\Str::snake(strtolower($m->name)) }}">{{ $m->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-8">
                                            <input type="text" class="form-control form-control-sm" name="notes" placeholder="Notes (optional)">
                                        </div>
                                        <div class="col-md-4">
                                            <button type="button" class="btn btn-sm btn-success w-100" id="addPaymentBtn"><i class="bi bi-check"></i> Record</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Payment History Table --}}
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th class="small">Date</th>
                                        <th class="small text-end">Amount</th>
                                        <th class="small">Mode</th>
                                        <th class="small">Status</th>
                                        <th class="small">Recorded By</th>
                                    </tr>
                                </thead>
                                <tbody id="paymentHistory">
                                    <tr><td colspan="5" class="text-muted text-center">Loading...</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="px-3 py-2 bg-light border-top d-flex justify-content-between">
                            <div>
                                <span class="small text-muted">Total Paid:</span>
                                <strong class="ms-1" id="totalPaidDisplay">--</strong>
                            </div>
                            <div>
                                <span class="small text-muted">Final Price:</span>
                                <strong class="ms-1">&#8377;{{ number_format($trip->final_price ?? 0, 2) }}</strong>
                            </div>
                            <div>
                                <span class="small text-muted">Balance Due:</span>
                                <strong class="ms-1" id="balanceDueDisplay">--</strong>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- 7. Payments to SPs --}}
                <div class="card mb-3">
                    <div class="card-header py-2 d-flex justify-content-between align-items-center">
                        <h6 class="mb-0"><i class="bi bi-building"></i> Payments to Service Providers</h6>
                        <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="collapse" data-bs-target="#addSpPaymentCollapse"><i class="bi bi-plus"></i> Add SP Payment</button>
                    </div>
                    <div class="card-body p-0">
                        {{-- Add SP Payment Inline Form --}}
                        <div class="collapse" id="addSpPaymentCollapse">
                            <div class="p-3 bg-light border-bottom">
                                {{-- A div for the same reason as #addPaymentForm. --}}
                                <div id="addSpPaymentForm">
                                    <div class="row g-2">
                                        <div class="col-md-12">
                                            <label class="form-label small fw-bold mb-1">Service Provider</label>
                                            <select class="form-select form-select-sm custom-select" name="service_provider_id">
                                                <option value="">-- Select provider --</option>
                                                @foreach($providers as $sp)
                                                    <option value="{{ $sp->id }}">{{ $sp->name }} ({{ strtoupper($sp->provider_type) }}{{ $sp->region ? ' - ' . $sp->region->name : '' }})</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold mb-1">Service Type</label>
                                            <select class="form-select form-select-sm custom-select" name="service_type">
                                                <option value="">-- Select --</option>
                                                <option value="accommodation">Accommodation</option>
                                                <option value="transport">Transport</option>
                                                <option value="guide">Guide</option>
                                                <option value="activity">Activity</option>
                                                <option value="meal">Meal</option>
                                                <option value="other">Extra</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold mb-1">Amount Due (₹)</label>
                                            <input type="number" class="form-control form-control-sm" name="amount_due" step="0.01" min="0">
                                        </div>
                                        <div class="col-md-8">
                                            <label class="form-label small fw-bold mb-1">Notes</label>
                                            <input type="text" class="form-control form-control-sm" name="notes" placeholder="Notes (optional)">
                                        </div>
                                        <div class="col-md-4 d-flex align-items-end">
                                            <button type="button" class="btn btn-sm btn-success w-100" id="addSpPaymentBtn"><i class="bi bi-check"></i> Create</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- The status sits at the top of this page, but somebody
                             scrolling straight down to pay a partner never passes it. --}}
                        @if($trip->status === 'cancelled' && $trip->spPayments && $trip->spPayments->count())
                            <div class="alert alert-warning py-2 small mb-2">
                                <i class="bi bi-exclamation-triangle"></i>
                                This trip was cancelled. Its rooms were released; these bills were left
                                standing because a cancellation often still owes somebody something.
                                Pay them only as a cancellation charge.
                            </div>
                        @endif

                        @if($trip->spPayments && $trip->spPayments->count())
                            <div class="list-group list-group-flush">
                                @foreach($trip->spPayments as $spPayment)
                                    <div class="list-group-item p-2">
                                        <div class="d-flex justify-content-between align-items-center" data-bs-toggle="collapse" data-bs-target="#spPaymentDetail{{ $spPayment->id }}" role="button">
                                            <div>
                                                <strong class="small">{{ $spPayment->serviceProvider->name ?? 'Unknown SP' }}</strong>
                                                <span class="badge bg-secondary ms-1">{{ $spPayment->service_type ?? 'service' }}</span>
                                            </div>
                                            <div class="text-end small">
                                                <span class="text-muted">Due: &#8377;{{ number_format($spPayment->amount_due ?? 0, 2) }}</span>
                                                <span class="mx-1">|</span>
                                                <span class="text-success">Paid: &#8377;{{ number_format($spPayment->amount_paid ?? 0, 2) }}</span>
                                                <span class="mx-1">|</span>
                                                <span class="{{ ($spPayment->balance ?? 0) > 0 ? 'text-danger' : 'text-success' }}">Bal: &#8377;{{ number_format($spPayment->balance ?? 0, 2) }}</span>
                                                @if($spPayment->owesBack() > 0)
                                                    {{-- Paid more than the cancellation charge (HECO, 2026-11-14). --}}
                                                    <span class="mx-1">|</span>
                                                    <span class="text-warning fw-bold">Owes back: &#8377;{{ number_format($spPayment->owesBack(), 2) }}</span>
                                                @endif
                                                <i class="bi bi-chevron-down ms-2"></i>
                                            </div>
                                        </div>
                                        <div class="collapse mt-2" id="spPaymentDetail{{ $spPayment->id }}">
                                            @if($spPayment->entries && $spPayment->entries->count())
                                                <table class="table table-sm table-bordered mb-0 small">
                                                    <thead class="table-light">
                                                        <tr><th>Date</th><th>Amount</th><th>Type</th><th>Mode</th><th>Notes</th></tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach($spPayment->entries as $entry)
                                                            <tr>
                                                                <td>{{ $entry->payment_date ? $entry->payment_date->format('d M Y') : '-' }}</td>
                                                                @if($entry->direction === 'returned')
                                                                    <td class="text-warning">-&#8377;{{ number_format($entry->amount ?? 0, 2) }}</td>
                                                                    <td><span class="badge bg-warning text-dark">Returned</span></td>
                                                                @else
                                                                    <td class="text-success">&#8377;{{ number_format($entry->amount ?? 0, 2) }}</td>
                                                                    <td>Paid</td>
                                                                @endif
                                                                <td>{{ $entry->mode ?? '-' }}</td>
                                                                <td>{{ $entry->notes ?? '' }}</td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            @else
                                                <p class="text-muted small mb-0 ps-2">No payment entries recorded.</p>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="p-3 text-muted text-center small">No service provider payments recorded.</div>
                        @endif
                    </div>
                </div>

                {{-- 8. General Notes --}}
                <div class="card mb-3">
                    <div class="card-header py-2 d-flex justify-content-between align-items-center">
                        <h6 class="mb-0"><i class="bi bi-journal-text"></i> General Notes</h6>
                        <button type="button" class="btn btn-sm btn-outline-success" id="btnSaveNotes"><i class="bi bi-check"></i> Save Notes</button>
                    </div>
                    <div class="card-body">
                        <textarea class="form-control form-control-sm" id="generalNotes" placeholder="Free-text notes about this trip..." rows="5">{{ $trip->general_notes }}</textarea>
                    </div>
                </div>

            </div>
        </div>
    </form>
</div>
