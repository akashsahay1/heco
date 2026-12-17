@extends('portal.layout')
@section('title', ($trip->trip_name ?: 'Trip Details') . ' - HECO Portal')

@section('content')
<div class="container py-4">
    {{-- Back link --}}
    <a href="/my-itineraries" class="text-muted text-decoration-none mb-3 d-inline-block td-small-text">
        <i class="bi bi-arrow-left"></i> Back to Itineraries
    </a>

    {{-- Header --}}
    <div class="td-header">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div>
                <h3>{{ $trip->trip_name ?: 'My Trip' }}</h3>
                <div class="td-meta">
                    <span><i class="bi bi-hash"></i>{{ $trip->trip_id }}</span>
                    @if($trip->start_date)
                        <span><i class="bi bi-calendar3"></i>{{ $trip->start_date->format('d M Y') }}@if($trip->end_date) - {{ $trip->end_date->format('d M Y') }}@endif</span>
                    @endif
                    <span><i class="bi bi-people"></i>{{ $trip->adults }} {{ \Illuminate\Support\Str::plural('Adult', (int) $trip->adults) }}{{ $trip->children ? ', ' . $trip->children . ' ' . \Illuminate\Support\Str::plural('Child', (int) $trip->children) : '' }}{{ $trip->infants ? ', ' . $trip->infants . ' ' . \Illuminate\Support\Str::plural('Infant', (int) $trip->infants) : '' }}</span>
                </div>
                @if($trip->tripRegions && $trip->tripRegions->count())
                    <div class="mt-2 d-flex flex-wrap gap-1">
                        @foreach($trip->tripRegions as $tr)
                            @if($tr->region)
                                <span class="td-region-badge">{{ $tr->region->name }}</span>
                            @endif
                        @endforeach
                    </div>
                @endif
            </div>
            <div class="text-end">
                @php
                    $statusMap = ['not_confirmed' => ['Open', 'open'], 'confirmed' => ['Confirmed', 'confirmed'], 'running' => ['Running', 'running'], 'completed' => ['Completed', 'completed']];
                    $s = $statusMap[$trip->status] ?? ['Unknown', 'open'];
                    $tripHasItinerary = ($trip->tripDays()->exists() || $trip->selectedExperiences->count() > 0);
                    // Planned by HECO from custom days.
                    $hctBuilt = $trip->isHctBuilt();
                @endphp
                {{-- No Confirm button: a trip is confirmed by the traveller's
                     payment and nothing else (HECO's feedback, 2026-10-28). --}}
                <span class="td-badge td-badge-{{ $s[1] }}">{{ $s[0] }}</span>
                @if($tripHasItinerary && ! $trip->hiddenFrom(auth()->user()))
                    <div class="mt-2">
                        <a href="{{ route('portal.pdf.trip', $trip->id) }}" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-download"></i> Download PDF
                        </a>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Grid: Timeline (left) + Sidebar (right) --}}
    <div class="td-grid">
        {{-- Timeline --}}
        <div>
            <div class="td-card">
                <div class="td-card-title"><i class="bi bi-calendar3"></i> Trip Timeline</div>
                <div class="td-timeline" id="timelineContainer">
                    <div class="text-center py-4 text-muted">Loading timeline...</div>
                </div>
            </div>
        </div>

        {{-- Sidebar --}}
        <div>
            {{-- Pricing --}}
            <div class="td-card">
                <div class="td-card-title"><i class="bi bi-receipt"></i> Pricing Summary</div>
                <div id="pricingContainer">
                    <div class="text-center py-3 text-muted td-small-text">Loading...</div>
                </div>
            </div>

            {{-- Payment History --}}
            <div class="td-card">
                <div class="td-card-title"><i class="bi bi-credit-card"></i> Payment History</div>
                <div id="paymentsContainer">
                    <div class="text-center py-3 text-muted td-small-text">Loading...</div>
                </div>
            </div>

            {{-- Experiences --}}
            <div class="td-card">
                <div class="td-card-title"><i class="bi bi-list-check"></i> Experiences</div>
                <div>
                    @forelse($trip->selectedExperiences as $se)
                        <div class="d-flex align-items-center gap-2 mb-2 td-small-text">
                            @if($se->experience && $se->experience->card_image)
                                <img src="{{ $se->experience->card_image }}" alt="" class="img-trip-exp-thumb">
                            @endif
                            <div>
                                <strong>{{ $se->experience->name ?? 'Experience #'.$se->experience_id }}</strong>
                                <span class="text-muted td-tiny-text">ID: #{{ $se->experience_id }}</span>
                            </div>
                        </div>
                    @empty
                        @if ($hctBuilt)
                            {{-- The trip itself, under its own name, as on the homepage. --}}
                            <div class="td-small-text">
                                <strong>{{ $trip->trip_name }}</strong>
                                <span class="text-muted td-tiny-text">Planned by HECO &middot; {{ $trip->tripDays()->count() }} {{ \Illuminate\Support\Str::plural('Day', $trip->tripDays()->count()) }}</span>
                            </div>
                        @else
                            <p class="text-muted td-small-text">No experiences added.</p>
                        @endif
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('js')
<script>
jQuery(function() {
    var tripId = {{ $trip->id }};
    var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

    // Load timeline
    ajaxPost({ get_trip_timeline: 1, trip_id: tripId }, function(resp) {
        renderTimeline(resp);
    });

    // Load pricing
    ajaxPost({ get_trip_pricing: 1, trip_id: tripId }, function(resp) {
        if (resp.hidden) {
            jQuery('#pricingContainer').html('<p class="text-muted td-small-text mb-0">The price is shown with your itinerary.</p>');
            return;
        }
        renderPricing(resp.pricing || resp);
    });

    // Load payments
    ajaxPost({ get_traveller_payment_history: 1, trip_id: tripId }, function(resp) {
        renderPayments(resp.payments || []);
    });

    // HECO is still building it: said once, plainly, in place of the days.
    var preparingNote = '<p class="text-center text-muted td-small-text">HECO is preparing your itinerary. It will appear here as soon as it is ready.</p>';

    function renderTimeline(resp) {
        if (resp.hidden) {
            jQuery('#timelineContainer').html(preparingNote);
            return;
        }
        var days = resp.days || [];
        if (!days.length) {
            jQuery('#timelineContainer').html('<p class="text-center text-muted td-small-text">No itinerary generated yet.</p>');
            return;
        }

        var tripStartDate = resp.start_date ? new Date(resp.start_date) : null;
        var shownGroups = {};
        var html = '';

        days.forEach(function(day, index) {
            // Date
            var dateObj = null;
            if (day.date) {
                dateObj = new Date(day.date);
            } else if (tripStartDate) {
                dateObj = new Date(tripStartDate);
                dateObj.setDate(dateObj.getDate() + index);
            }
            var formattedDate = dateObj ? dateObj.getDate() + ' ' + months[dateObj.getMonth()] + ' ' + dateObj.getFullYear() : '';

            // Experience group header
            if (day.experiences && day.experiences.length) {
                var firstExp = day.experiences[0].experience;
                var expName = firstExp ? firstExp.name : '';
                if (expName && !shownGroups[expName]) {
                    shownGroups[expName] = true;
                    var expFrom = expPriceFrom({ price_from: firstExp.trip_price });
                    var expPrice = expFrom ? expFrom.text + '/' + expFrom.unit.replace('per ', '') : '';
                    html += '<div class="td-group-header">';
                    html += '<div></div><div class="td-day-line"></div>';
                    html += '<div class="td-group-title"><span>' + expName + ' <span class="td-exp-id-tag">#' + firstExp.id + '</span></span>';
                    if (expPrice) html += '<span class="td-group-price">' + expPrice + '</span>';
                    html += '</div></div>';
                }
            }

            // Day title
            var dayTitle = '';
            if (day.experiences && day.experiences.length) {
                var firstDe = day.experiences[0];
                var fe = firstDe.experience;
                if (fe && fe.days && fe.days.length) {
                    var edNum = firstDe._expDayNum || 1;
                    var matched = fe.days.length === 1 ? fe.days[0] : fe.days.find(function(d) { return d.day_number === edNum; }) || fe.days[0];
                    if (matched && matched.title) dayTitle = matched.title;
                }
            }

            // Time
            var dayTime = '';
            if (day.experiences && day.experiences.length) {
                var de0 = day.experiences[0];
                if (de0.start_time) dayTime = de0.start_time.slice(0, 5) + (de0.end_time ? ' - ' + de0.end_time.slice(0, 5) : '');
            }

            html += '<div class="td-day">';
            // Left
            html += '<div class="td-day-label"><span class="td-day-num">Day ' + (index + 1) + '</span><span class="td-day-date">' + formattedDate + '</span></div>';
            // Center
            html += '<div class="td-day-line"><div class="td-day-dot"></div></div>';
            // Right
            html += '<div class="td-day-content">';

            if (dayTitle || dayTime) {
                html += '<div class="td-day-title">' + dayTitle;
                if (dayTime) html += ' <span class="td-day-time"><i class="bi bi-clock"></i> ' + dayTime + '</span>';
                html += '</div>';
            }

            if (day.experiences && day.experiences.length) {
                day.experiences.forEach(function(de) {
                    var exp = de.experience;
                    var desc = '';
                    if (exp && exp.days && exp.days.length) {
                        var edn = de._expDayNum || 1;
                        var ed = exp.days.length === 1 ? exp.days[0] : exp.days.find(function(d) { return d.day_number === edn; }) || exp.days[0];
                        if (ed && ed.short_description) desc = ed.short_description;
                    } else if (de.notes) {
                        desc = de.notes;
                    }
                    html += '<div class="td-exp-item">';
                    if (desc) html += desc;
                    html += '</div>';
                });
            } else {
                // Empty day (arrival, departure, rest etc.)
                var dayTypeMap = {
                    arrival: { icon: 'bi-airplane', label: 'Arrival & Acclimatization' },
                    departure: { icon: 'bi-airplane', label: 'Departure Day' },
                    rest: { icon: 'bi-moon', label: 'Rest & Relax' },
                    travel: { icon: 'bi-signpost-split', label: 'Travel Day' },
                    free: { icon: 'bi-compass', label: 'Free Day' },
                    activity: { icon: 'bi-lightning', label: 'Activity Day' },
                    custom: { icon: 'bi-pencil-square', label: 'Planned Day' }
                };
                var dt = dayTypeMap[day.day_type] || dayTypeMap['travel'];
                var label = day.title || dt.label;
                var desc = day.description || day.notes || '';
                html += '<div class="td-empty-day"><i class="bi ' + dt.icon + '"></i> ' + label + '</div>';
                if (desc) html += '<div class="td-empty-desc">' + desc + '</div>';

                // What HCT put on the day by hand - a custom day's activities
                // live here, not in the experience catalogue. Names only:
                // the price panel carries the money.
                var planned = (day.services || []).filter(function(s) { return s.description; });
                if (planned.length) {
                    planned.forEach(function(s) {
                        html += '<div class="td-exp-item">' + s.description;
                        if (s.from_location || s.to_location) {
                            html += ' <span class="text-muted">(' + (s.from_location || '') + (s.to_location ? ' &rarr; ' + s.to_location : '') + ')</span>';
                        }
                        html += '</div>';
                    });
                }
            }

            html += '</div></div>';
        });

        jQuery('#timelineContainer').html(html);
    }

    function renderPricing(p) {
        var html = '';
        // Trip Cost, GST and Final Price, as on the trip page and the PDF:
        // Trip Cost is the price before GST, margins included, so the three
        // add up (HECO's feedback, 2026-10-28).
        var credit = Number(p.credit_used) || 0;
        html += '<div class="td-pr-row"><span>Trip Cost</span><span>' + fmtCurrency((Number(p.final_price) || 0) + credit - (Number(p.gst_amount) || 0)) + '</span></div>';
        html += '<div class="td-pr-row"><span>GST</span><span>' + fmtCurrency(p.gst_amount) + '</span></div>';
        if (credit > 0) html += '<div class="td-pr-row"><span>Credit used</span><span>- ' + fmtCurrency(credit) + '</span></div>';
        html += '<div class="td-pr-row total"><span>Final Price</span><span>' + fmtCurrency(p.final_price) + '</span></div>';
        if (p.total_paid > 0) {
            html += '<div class="td-pr-row paid"><span>Total Paid</span><span>' + fmtCurrency(p.total_paid) + '</span></div>';
        }
        if (p.balance_due > 0) {
            html += '<div class="td-pr-row balance"><span>Balance Due</span><span>' + fmtCurrency(p.balance_due) + '</span></div>';
            // Each trip is paid on its own (answers, 2026-11-12, Q7).
            html += '<a href="/home?trip_id={{ $trip->id }}#paymentCard" class="btn btn-success btn-sm w-100 mt-2"><i class="bi bi-shield-lock"></i> Pay Now</a>';
        }
        jQuery('#pricingContainer').html(html);
    }

    function renderPayments(payments) {
        if (!payments.length) {
            jQuery('#paymentsContainer').html('<p class="text-center text-muted td-small-text">No payments yet.</p>');
            return;
        }
        var html = '';
        payments.forEach(function(pay) {
            var d = pay.payment_date ? new Date(pay.payment_date) : null;
            var dateStr = d ? d.getDate() + ' ' + months[d.getMonth()] + ' ' + d.getFullYear() : '';
            var status = pay.payment_status || 'pending';
            html += '<div class="td-pay-item">';
            html += '<div><strong>' + fmtCurrency(pay.amount) + '</strong><br><span class="td-pay-meta">' + dateStr + ' &middot; ' + (pay.mode || '') + '</span>';
            // Show the payment gateway transaction ID when present (Razorpay payments).
            if (pay.reference) {
                html += '<br><span class="td-pay-meta">Txn: <span class="font-monospace">' + pay.reference + '</span></span>';
            }
            html += '</div>';
            html += '<span class="td-pay-status ' + status + '">' + status.charAt(0).toUpperCase() + status.slice(1) + '</span>';
            html += '</div>';
        });
        jQuery('#paymentsContainer').html(html);
    }
});
</script>
@endsection
