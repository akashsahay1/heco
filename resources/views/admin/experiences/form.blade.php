@extends('admin.layout')
@section('title', ($experience ?? null) ? 'Edit Experience - HCT' : 'Create Experience - HCT')
@section('content')

@php
    $e = $experience ?? null;
    $regions = $regions ?? \App\Models\Region::where('is_active', 1)->orderBy('name')->get();
    // The controller sends this as $hlhs; reading $providers meant its list was
    // ignored and the weaker fallback below rendered instead - which asked
    // provider_type = 'hlh' and so missed every host that also supplies
    // services. Active hosts only: an experience cannot be given to anyone else.
    $providers = $hlhs
        ?? \App\Models\ServiceProvider::ofType('hlh')->where('status', 'approved')->orderBy('name')->get();
    // Active projects, plus whichever one this experience is already linked to
    // even if it has since been retired. Dropping it made the box read "None",
    // and the next save of any other field wrote that "None" through.
    $regenerativeProjects = $regenerativeProjects ?? \App\Models\RegenerativeProject::where('is_active', 1)
        ->when($e && $e->regenerative_project_id, fn ($q) => $q->orWhere('id', $e->regenerative_project_id))
        ->orderBy('name')->get();

    // The Experience Types the Control Panel maintains, not a list written into
    // this form. The hardcoded one offered "Homestay", which is not a type, and
    // could not show "Spiritual" or "Photography", which are - so an
    // administrator editing one of those could not save without silently
    // changing its type. The experience's own value is kept on the list too,
    // for the same reason the project above is.
    $experienceTypes = collect($experienceTypes ?? \App\Models\SystemList::ofType('experience_type')->pluck('name'));
    if ($e && $e->type && ! $experienceTypes->contains(fn ($t) => strcasecmp($t, $e->type) === 0)) {
        $experienceTypes = $experienceTypes->push($e->type);
    }

    // Which of the three structural categories this is, from the same list the
    // partner form and the app choose from. Without the box an admin save sent
    // no category, so a stay was judged as an outing and refused for having no
    // per-person price. A stored value off the list stays on it, as above.
    $experienceCategories = collect($experienceCategories ?? \App\Models\SystemList::ofType('experience_category')->pluck('name'));
    if ($e && $e->category && ! $experienceCategories->contains($e->category)) {
        $experienceCategories = $experienceCategories->push($e->category);
    }
    // Which sections each category uses, the way the partner form gates them:
    // a stay has rooms instead of a duration, requirements, per-person costing,
    // an itinerary or operational notes, and a workshop has no add-ons.
    $catStay = \App\Models\Experience::CATEGORY_STAY;
    $catGuided = 'Guided Cultural & Outdoor Activities';
    $catWorkshop = 'Workshops, Handicrafts, Local Knowledge & Storytelling';
    $forScheduled = "$catGuided|$catWorkshop";
    $forAddons = "$catStay|$catGuided";

    // The comfort grades HCT keeps. The form used to offer six words of its
    // own (budget, premium, homestay...) that matched none of them, so opening
    // a listing filed as "Cat A - Premium/Luxury" showed "Select" and the next
    // save wiped it.
    $accommodationCategories = \App\Models\SystemList::ofType('accommodation_category')->pluck('name');
    if ($e && $e->accommodation_category && ! $accommodationCategories->contains($e->accommodation_category)) {
        $accommodationCategories = $accommodationCategories->push($e->accommodation_category);
    }

    // A stay's rooms and the extras on offer, with any room type or meal plan
    // since taken off its list kept selectable on the rows that use it.
    $roomRates = $e ? $e->roomRates : collect();
    $addons = $e ? $e->addons : collect();
    $roomCategories = \App\Models\SystemList::ofType('room_category')->pluck('name')
        ->merge($roomRates->pluck('occupancy'))->filter()->unique()->values();
    $mealPlans = \App\Models\SystemList::ofType('meal_plan')->pluck('name')
        ->merge($roomRates->pluck('meal_plan'))->filter()->unique()->values();

    $months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    $bestSeasons = $e && $e->best_seasons ? $e->best_seasons : [];
    $bestSeasonOptions = \App\Models\SystemList::ofType('best_season')->pluck('name')
        ->merge($bestSeasons)->unique()->values();
    $availableMonths = $e && $e->available_months ? $e->available_months : [];
    $restrictedMonths = $e && $e->restricted_months ? $e->restricted_months : [];
    $unavailableMonths = $e && $e->unavailable_months ? $e->unavailable_months : [];
@endphp

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0">
        <a href="{{ url('/experiences') }}" class="text-decoration-none text-muted me-2"><i class="bi bi-arrow-left"></i></a>
        <i class="bi bi-compass"></i> {{ $e ? 'Edit' : 'Create' }} Experience
    </h5>
    @if($e)
        {{-- What this badge is asked is "can a traveller see it", so it has to
             read both columns. It read is_active alone, and said "Active" at
             the top of a page whose own banner said the listing is not shown to
             travellers until it is approved. Both were true; together they were
             nonsense. --}}
        @if($e->approval_status !== 'approved')
            <span class="badge bg-warning text-dark">Not published - {{ $e->approval_status }}</span>
        @elseif($e->is_active)
            <span class="badge bg-success">Live</span>
        @else
            <span class="badge bg-secondary">Not live</span>
        @endif
    @endif
</div>

@if($e && ($e->approval_status === 'pending' || $e->pending_changes))
    {{-- Deciding on a listing belongs where the listing is: the reviewer reads
         what was filed and then rules on it. On the list these two buttons sat
         in a stack of five in a narrow column and read as clutter, with nothing
         of the experience visible to judge. --}}
    <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <i class="bi bi-hourglass-split me-1"></i>
            <strong>{{ $e->pending_changes ? 'An edit is waiting for review.' : 'This experience is waiting for review.' }}</strong>
            <span class="d-block small text-muted">
                {{ $e->pending_changes
                    ? 'The live version keeps selling until you decide.'
                    : 'It is not shown to travellers until it is approved.' }}
            </span>
        </div>
        <div class="text-nowrap">
            <button type="button" class="btn btn-success" id="btnApproveExp" data-id="{{ $e->id }}">
                <i class="bi bi-check-lg"></i> Approve
            </button>
            <button type="button" class="btn btn-outline-danger" id="btnRejectExp" data-id="{{ $e->id }}">
                <i class="bi bi-x-lg"></i> Reject
            </button>
        </div>
    </div>
@elseif($e && $e->approval_status === 'rejected')
    {{-- A rejection is a decision, not a dead end. This banner used to be the
         whole of it: no button, and the save path leaves the status alone, so
         a listing turned down once could never be approved however well the
         host fixed it. Approve is offered here. --}}
    <div class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <i class="bi bi-x-circle me-1"></i>
            <strong>This experience was rejected.</strong>
            @if($e->rejection_reason)
                <span class="d-block small mt-1">{{ $e->rejection_reason }}</span>
            @else
                <span class="d-block small text-muted mt-1">No reason was recorded.</span>
            @endif
        </div>
        <div class="text-nowrap">
            <button type="button" class="btn btn-success" id="btnApproveExp" data-id="{{ $e->id }}">
                <i class="bi bi-check-lg"></i> Approve
            </button>
        </div>
    </div>
@endif

{{-- Why the save was refused, in full and where it can be read while the boxes
     are being filled in. The toast this used to use escapes HTML, so a list
     came out as markup, and it cleared itself after four seconds. --}}
<div id="saveProblem" class="alert alert-danger d-none" role="alert">
    <div class="d-flex align-items-start gap-2">
        <i class="bi bi-exclamation-triangle-fill mt-1"></i>
        <div class="flex-grow-1">
            <strong id="saveProblemTitle"></strong>
            <ul id="saveProblemReasons" class="mb-0 mt-1 ps-3"></ul>
        </div>
        <button type="button" class="btn-close" id="saveProblemClose" aria-label="Dismiss"></button>
    </div>
</div>

<form id="experienceForm" enctype="multipart/form-data" novalidate>
    @if($e)
        <input type="hidden" name="id" value="{{ $e->id }}">
    @endif

    <div class="accordion" id="experienceAccordion">

        {{-- Section 1: Basic Info --}}
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#sectionBasic">
                    <i class="bi bi-info-circle me-2"></i> Basic Information
                </button>
            </h2>
            <div id="sectionBasic" class="accordion-collapse collapse show" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        {{-- Chosen first, as on the partner form: it decides
                             which sections below apply. Optional, because
                             listings filed before categories existed have none
                             and must still be savable. --}}
                        <div class="col-md-12">
                            <label class="form-label">Category</label>
                            <select class="form-select custom-select" name="category" id="expCategory">
                                <option value="">Not set</option>
                                @foreach($experienceCategories as $c)
                                    <option value="{{ $c }}" {{ $e && $e->category === $c ? 'selected' : '' }}>{{ $c }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="name" id="expName" value="{{ $e->name ?? '' }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Slug</label>
                            <input type="text" class="form-control" name="slug" placeholder="Auto-generated from name" id="expSlug" value="{{ $e->slug ?? '' }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Type <span class="text-danger">*</span></label>
                            <select class="form-select custom-select" name="type" required>
                                <option value="">Select Type</option>
                                @foreach($experienceTypes as $t)
                                    <option value="{{ $t }}" {{ $e && strcasecmp($e->type, $t) === 0 ? 'selected' : '' }}>{{ $t }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">HLH Provider <span class="text-danger">*</span></label>
                            <select class="form-select custom-select" name="hlh_id" required>
                                <option value="">Select Provider</option>
                                @foreach($providers as $prov)
                                    <option value="{{ $prov->id }}" {{ $e && $e->hlh_id == $prov->id ? 'selected' : '' }}>{{ $prov->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Region <span class="text-danger">*</span></label>
                            <select class="form-select custom-select" name="region_id" required>
                                <option value="">Select Region</option>
                                @foreach($regions as $r)
                                    <option value="{{ $r->id }}" {{ $e && $e->region_id == $r->id ? 'selected' : '' }}>{{ $r->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Regenerative Project</label>
                            <select class="form-select custom-select" name="regenerative_project_id">
                                <option value="">None</option>
                                @foreach($regenerativeProjects as $rp)
                                    <option value="{{ $rp->id }}" {{ $e && $e->regenerative_project_id == $rp->id ? 'selected' : '' }}>{{ $rp->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Short Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" name="short_description" rows="2" maxlength="500" required>{{ $e->short_description ?? '' }}</textarea>
                            <small class="text-muted"><span id="shortDescCount">{{ strlen($e->short_description ?? '') }}</span>/500 characters</small>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Long Description</label>
                            <textarea class="form-control" name="long_description" rows="5">{{ $e->long_description ?? '' }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Unique Description</label>
                            <textarea class="form-control" name="unique_description" rows="3">{{ $e->unique_description ?? '' }}</textarea>
                            <small class="text-muted">What makes this experience unique</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Cultural Context</label>
                            <textarea class="form-control" name="cultural_context" rows="3">{{ $e->cultural_context ?? '' }}</textarea>
                            <small class="text-muted">Cultural significance and background</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 2: Duration & Schedule --}}
        <div class="accordion-item" data-exp-categories="{{ $forScheduled }}">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionDuration">
                    <i class="bi bi-clock me-2"></i> Duration & Schedule
                </button>
            </h2>
            <div id="sectionDuration" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label">Duration Type <span class="text-danger">*</span></label>
                            <div class="d-flex gap-3">
                                <div class="form-check">
                                    <input class="form-check-input duration-type-radio" type="radio" name="duration_type" id="dtLessThanDay" value="less_than_day" {{ $e && $e->duration_type === 'less_than_day' ? 'checked' : (!$e ? 'checked' : '') }}>
                                    <label class="form-check-label" for="dtLessThanDay">Less Than a Day</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input duration-type-radio" type="radio" name="duration_type" id="dtSingleDay" value="single_day" {{ $e && $e->duration_type === 'single_day' ? 'checked' : '' }}>
                                    <label class="form-check-label" for="dtSingleDay">Single Day</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input duration-type-radio" type="radio" name="duration_type" id="dtMultiDay" value="multi_day" {{ $e && $e->duration_type === 'multi_day' ? 'checked' : '' }}>
                                    <label class="form-check-label" for="dtMultiDay">Multi-Day</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3" id="durationHoursGroup">
                            <label class="form-label">Duration Hours</label>
                            <input type="number" class="form-control" name="duration_hours" value="{{ $e->duration_hours ?? '' }}" step="0.5" min="0.5" max="24">
                        </div>
                        <div class="col-md-3 multi-day-field" id="durationDaysGroup">
                            <label class="form-label">Duration Days</label>
                            <input type="number" class="form-control" name="duration_days" value="{{ $e->duration_days ?? '' }}" min="1">
                        </div>
                        <div class="col-md-3 multi-day-field" id="durationNightsGroup">
                            <label class="form-label">Duration Nights</label>
                            <input type="number" class="form-control" name="duration_nights" value="{{ $e->duration_nights ?? '' }}" min="0">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Start Time</label>
                            <input type="time" class="form-control" name="start_time" value="{{ $e->start_time ?? '' }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">End Time</label>
                            <input type="time" class="form-control" name="end_time" value="{{ $e->end_time ?? '' }}">
                        </div>
                        {{-- Day-wise details --}}
                        <div class="col-12" id="dayWiseBlock">
                            <hr class="my-2">
                            <label class="form-label"><i class="bi bi-calendar3"></i> Day-wise Details</label>
                            <div id="experienceDaysContainer"></div>
                            <button type="button" class="btn btn-outline-success btn-sm mt-1 d-none" id="btnAddDay">
                                <i class="bi bi-plus-lg"></i> Add Day
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 3: Inclusions --}}
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionInclusions">
                    <i class="bi bi-check2-square me-2"></i> Inclusions
                </button>
            </h2>
            <div id="sectionInclusions" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" name="includes_accommodation" id="includesAccommodation" value="1" {{ $e && $e->includes_accommodation ? 'checked' : '' }}>
                                <label class="form-check-label" for="includesAccommodation"><i class="bi bi-house"></i> Includes Accommodation</label>
                            </div>
                        </div>
                        <div class="col-md-4 {{ $e && $e->includes_accommodation ? '' : 'd-none' }}" id="accommodationCategoryGroup">
                            <label class="form-label">Accommodation Category</label>
                            <select class="form-select custom-select" name="accommodation_category">
                                <option value="">Select</option>
                                @foreach($accommodationCategories as $ac)
                                    <option value="{{ $ac }}" {{ $e && $e->accommodation_category === $ac ? 'selected' : '' }}>{{ $ac }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label d-block">Meals Included</label>
                            <div class="d-flex gap-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="includes_meals_breakfast" id="mealsBreakfast" value="1" {{ $e && $e->includes_meals_breakfast ? 'checked' : '' }}>
                                    <label class="form-check-label" for="mealsBreakfast"><i class="bi bi-cup-hot"></i> Breakfast</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="includes_meals_lunch" id="mealsLunch" value="1" {{ $e && $e->includes_meals_lunch ? 'checked' : '' }}>
                                    <label class="form-check-label" for="mealsLunch"><i class="bi bi-egg-fried"></i> Lunch</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="includes_meals_dinner" id="mealsDinner" value="1" {{ $e && $e->includes_meals_dinner ? 'checked' : '' }}>
                                    <label class="form-check-label" for="mealsDinner"><i class="bi bi-moon-stars"></i> Dinner</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label d-block">Other Inclusions</label>
                            <div class="d-flex gap-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="includes_guide" id="includesGuide" value="1" {{ $e && $e->includes_guide ? 'checked' : '' }}>
                                    <label class="form-check-label" for="includesGuide"><i class="bi bi-person-badge"></i> Guide</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="includes_transport" id="includesTransport" value="1" {{ $e && $e->includes_transport ? 'checked' : '' }}>
                                    <label class="form-check-label" for="includesTransport"><i class="bi bi-truck"></i> Transport</label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 4: Location & Geography --}}
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionLocation">
                    <i class="bi bi-geo-alt me-2"></i> Location & Geography
                </button>
            </h2>
            <div id="sectionLocation" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label">Start Latitude</label>
                            <input type="number" class="form-control" name="start_latitude" placeholder="e.g. 31.1048" value="{{ $e->start_latitude ?? '' }}" step="any">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Start Longitude</label>
                            <input type="number" class="form-control" name="start_longitude" placeholder="e.g. 77.1734" value="{{ $e->start_longitude ?? '' }}" step="any">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">End Latitude</label>
                            <input type="number" class="form-control" name="end_latitude" value="{{ $e->end_latitude ?? '' }}" step="any">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">End Longitude</label>
                            <input type="number" class="form-control" name="end_longitude" value="{{ $e->end_longitude ?? '' }}" step="any">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Area</label>
                            <input type="text" class="form-control" name="area" placeholder="e.g. Tirthan Valley" value="{{ $e->area ?? '' }}">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Altitude Min (m)</label>
                            <input type="number" class="form-control" name="altitude_min" value="{{ $e->altitude_min ?? '' }}" min="0">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Altitude Max (m)</label>
                            <input type="number" class="form-control" name="altitude_max" value="{{ $e->altitude_max ?? '' }}" min="0">
                        </div>
                        <div class="col-md-2">
                            <div class="form-check form-switch mt-4">
                                <input class="form-check-input" type="checkbox" name="trekking_required" id="trekkingRequired" value="1" {{ $e && $e->trekking_required ? 'checked' : '' }}>
                                <label class="form-check-label" for="trekkingRequired">Trekking Required</label>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="form-check form-switch mt-4">
                                <input class="form-check-input" type="checkbox" name="road_seasonal_closure" id="roadClosure" value="1" {{ $e && $e->road_seasonal_closure ? 'checked' : '' }}>
                                <label class="form-check-label" for="roadClosure">Road Seasonal Closure</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 5: Requirements & Constraints --}}
        <div class="accordion-item" data-exp-categories="{{ $forScheduled }}">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionRequirements">
                    <i class="bi bi-shield-check me-2"></i> Requirements & Constraints
                </button>
            </h2>
            <div id="sectionRequirements" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-3">
                            {{-- Marked required here but nullable on the server,
                                 so the form refused a save the server would have
                                 taken. It stays optional: a stay has no
                                 difficulty, and listings filed before this
                                 field existed have none either. --}}
                            <label class="form-label">Difficulty Level</label>
                            <select class="form-select custom-select" name="difficulty_level">
                                <option value="">Select</option>
                                <option value="easy" {{ $e && $e->difficulty_level === 'easy' ? 'selected' : '' }}>Easy</option>
                                <option value="moderate" {{ $e && $e->difficulty_level === 'moderate' ? 'selected' : '' }}>Moderate</option>
                                <option value="challenging" {{ $e && $e->difficulty_level === 'challenging' ? 'selected' : '' }}>Challenging</option>
                                <option value="extreme" {{ $e && $e->difficulty_level === 'extreme' ? 'selected' : '' }}>Extreme</option>
                            </select>
                        </div>
                        <div class="col-md-9">
                            <label class="form-label">Fitness Requirements</label>
                            <textarea class="form-control" name="fitness_requirements" rows="2">{{ $e->fitness_requirements ?? '' }}</textarea>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Minimum Age</label>
                            <input type="number" class="form-control" name="age_min" value="{{ $e->age_min ?? '' }}" min="0" max="100">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Maximum Age</label>
                            <input type="number" class="form-control" name="age_max" value="{{ $e->age_max ?? '' }}" min="0" max="100">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Group Size Min</label>
                            <input type="number" class="form-control" name="group_size_min" value="{{ $e->group_size_min ?? '' }}" min="1">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Group Size Max</label>
                            <input type="number" class="form-control" name="group_size_max" value="{{ $e->group_size_max ?? '' }}" min="1">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Weather Dependency</label>
                            <textarea class="form-control" name="weather_dependency" rows="2">{{ $e->weather_dependency ?? '' }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Cultural Sensitivities</label>
                            <textarea class="form-control" name="cultural_sensitivities" rows="2">{{ $e->cultural_sensitivities ?? '' }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Environmental Constraints</label>
                            <textarea class="form-control" name="environmental_constraints" rows="2">{{ $e->environmental_constraints ?? '' }}</textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 6: Seasonality --}}
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionSeasonality">
                    <i class="bi bi-calendar-event me-2"></i> Seasonality
                </button>
            </h2>
            <div id="sectionSeasonality" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Best Seasons</label>
                            <div class="d-flex flex-wrap gap-2">
                                @foreach($bestSeasonOptions as $season)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="best_seasons[]" value="{{ $season }}" id="season_{{ $season }}"
                                            {{ in_array($season, $bestSeasons) ? 'checked' : '' }}>
                                        <label class="form-check-label small" for="season_{{ $season }}">{{ ucfirst($season) }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Seasonality Notes</label>
                            <textarea class="form-control" name="seasonality_notes" rows="2">{{ $e->seasonality_notes ?? '' }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Available Months</label>
                            <div class="border rounded p-2 scroll-panel-sm">
                                @foreach($months as $idx => $month)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="available_months[]" value="{{ $idx + 1 }}" id="avail_{{ $idx }}"
                                            {{ in_array($idx + 1, $availableMonths) ? 'checked' : '' }}>
                                        <label class="form-check-label small" for="avail_{{ $idx }}">{{ $month }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Restricted Months</label>
                            <div class="border rounded p-2 scroll-panel-sm">
                                @foreach($months as $idx => $month)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="restricted_months[]" value="{{ $idx + 1 }}" id="restr_{{ $idx }}"
                                            {{ in_array($idx + 1, $restrictedMonths) ? 'checked' : '' }}>
                                        <label class="form-check-label small" for="restr_{{ $idx }}">{{ $month }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Unavailable Months</label>
                            <div class="border rounded p-2 scroll-panel-sm">
                                @foreach($months as $idx => $month)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="unavailable_months[]" value="{{ $idx + 1 }}" id="unavail_{{ $idx }}"
                                            {{ in_array($idx + 1, $unavailableMonths) ? 'checked' : '' }}>
                                        <label class="form-check-label small" for="unavail_{{ $idx }}">{{ $month }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 7: Costing --}}
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionCosting">
                    <i class="bi bi-currency-exchange me-2"></i> Costing
                </button>
            </h2>
            <div id="sectionCosting" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label">Price Currency <span class="text-danger">*</span></label>
                            <select class="form-select custom-select" name="price_currency" id="priceCurrency">
                                @foreach(\App\Models\Currency::where('is_active', true)->orderBy('sort_order')->get() as $cur)
                                    <option value="{{ $cur->code }}" data-symbol="{{ $cur->symbol }}" {{ (isset($e) && $e->price_currency === $cur->code) || (!isset($e) && $cur->code === 'INR') ? 'selected' : '' }}>
                                        {{ $cur->symbol }} {{ $cur->code }} - {{ $cur->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">CostAccommodation</label>
                            <div class="input-group">
                                <span class="input-group-text cost-symbol">₹</span>
                                <input type="number" class="form-control cost-component" name="cost_accommodation" value="{{ $e->cost_accommodation ?? '' }}" step="0.01" min="0">
                            </div>
                        </div>
                        <div class="col-md-3" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">CostLogistics</label>
                            <div class="input-group">
                                <span class="input-group-text cost-symbol">₹</span>
                                <input type="number" class="form-control cost-component" name="cost_logistics" value="{{ $e->cost_logistics ?? '' }}" step="0.01" min="0">
                            </div>
                        </div>
                        <div class="col-md-3" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">CostGuide</label>
                            <div class="input-group">
                                <span class="input-group-text cost-symbol">₹</span>
                                <input type="number" class="form-control cost-component" name="cost_guide" value="{{ $e->cost_guide ?? '' }}" step="0.01" min="0">
                            </div>
                        </div>
                        <div class="col-md-3" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">CostActivities</label>
                            <div class="input-group">
                                <span class="input-group-text cost-symbol">₹</span>
                                <input type="number" class="form-control cost-component" name="cost_activities" value="{{ $e->cost_activities ?? '' }}" step="0.01" min="0">
                            </div>
                        </div>
                        <div class="col-md-3" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">CostOther</label>
                            <div class="input-group">
                                <span class="input-group-text cost-symbol">₹</span>
                                <input type="number" class="form-control cost-component" name="cost_other" value="{{ $e->cost_other ?? '' }}" step="0.01" min="0">
                            </div>
                        </div>
                        {{-- Everything per person in this section is for the
                             two scheduled categories. A stay is priced by the
                             room below, and keeps only the currency and the
                             markup, which apply to its room prices too. --}}
                        <div class="col-md-6" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">Total Cost Per Person <span class="text-muted small">(auto)</span></label>
                            <div class="input-group">
                                <span class="input-group-text cost-symbol">{{ isset($e) && $e->price_currency ? \App\Models\Currency::where('code', $e->price_currency)->value('symbol') ?? '₹' : '₹' }}</span>
                                <input type="number" class="form-control bg-light" id="baseCostPreview" name="base_cost_per_person" value="{{ $e->base_cost_per_person ?? '0.00' }}" step="0.01" min="0" readonly tabindex="-1">
                            </div>
                            <small class="text-muted">The host's own price: the cheapest group-size slab below, or the sum of the components if no slabs are set. This is what the host is paid — it is not what the traveller is quoted.</small>
                        </div>
                        <div class="col-md-6">
                            {{-- What HECO adds on top before a traveller is
                                 quoted. Left empty, the host's price is the
                                 price. A provider never sets this and never
                                 sees it: saveExperience strips it from anything
                                 they post, the way it strips approval. --}}
                            <label class="form-label">Admin Markup %</label>
                            <div class="input-group">
                                <input type="number" class="form-control" name="markup_percent" min="0" max="100" step="0.01"
                                       value="{{ $e->markup_percent ?? '' }}" placeholder="0">
                                <span class="input-group-text">%</span>
                            </div>
                            <small class="text-muted">Added to the price above before the traveller sees it. Leave empty to quote the host's price as it stands. The host is always paid the raw amount.</small>
                        </div>

                        {{-- The three numbers on this screen used to disagree: the box
                             above summed the components while the slabs priced the
                             trip, and the markup appeared in neither — so setting one
                             changed nothing an admin could see, and it read as a
                             margin that never applied. This says, in the same terms
                             the traveller is quoted in, exactly what the save will
                             produce. Computed the way the server computes it. --}}
                        <div class="col-md-12" data-exp-categories="{{ $forScheduled }}">
                            <div class="border rounded p-2 bg-light" id="travellerPricePanel">
                                <div class="d-flex justify-content-between align-items-baseline flex-wrap gap-2">
                                    <strong class="small mb-0">What the traveller pays</strong>
                                    <span class="small text-muted" id="travellerPriceNote"></span>
                                </div>
                                <div class="small mt-1" id="travellerPriceRows"></div>
                            </div>
                        </div>
                        {{-- Rows the admin adds, as on the partner form. This was
                             a fixed grid of 1 to 6, and the save replaces every
                             tier with what the grid sent - so a host's tier for
                             8 or 10 people was deleted by any admin save. --}}
                        <div class="col-md-12" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label mb-1">Per-Person Price by Group Size</label>
                            <p class="text-muted small mb-2">The experience is priced per person, varying with the number of travellers (fewer travellers usually cost more each). Each row applies from that many travellers up to the next row; the last applies to that many or more. Traveller pays this price × number of travellers.</p>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle exp-slab-table">
                                    <thead><tr><th class="exp-slab-col">From travellers</th><th>Price / person</th><th style="width:48px;"></th></tr></thead>
                                    <tbody id="slabRows" data-next="{{ $e ? $e->priceSlabs->count() : 0 }}">
                                        @foreach (($e ? $e->priceSlabs : collect()) as $slab)
                                        <tr class="repeater-row">
                                            <td><input type="number" class="form-control" name="price_slabs[{{ $loop->index }}][min_persons]" value="{{ $slab->min_persons }}" min="1"></td>
                                            <td>
                                                <div class="input-group">
                                                    <span class="input-group-text cost-symbol">₹</span>
                                                    <input type="number" class="form-control" name="price_slabs[{{ $loop->index }}][price_per_person]" value="{{ (float) $slab->price_per_person }}" step="0.01" min="0">
                                                </div>
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-outline-danger repeater-remove" title="Remove"><i class="bi bi-x-lg"></i></button>
                                            </td>
                                        </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-success repeater-add" data-list="#slabRows" data-tpl="#slabRowTpl">
                                <i class="bi bi-plus-lg me-1"></i> Add tier
                            </button>
                            <template id="slabRowTpl">
                                <tr class="repeater-row">
                                    <td><input type="number" class="form-control" name="price_slabs[__IDX__][min_persons]" min="1" placeholder="e.g. 4"></td>
                                    <td>
                                        <div class="input-group">
                                            <span class="input-group-text cost-symbol">₹</span>
                                            <input type="number" class="form-control" name="price_slabs[__IDX__][price_per_person]" step="0.01" min="0">
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-danger repeater-remove" title="Remove"><i class="bi bi-x-lg"></i></button>
                                    </td>
                                </tr>
                            </template>
                        </div>
                        <div class="col-md-3" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">Single Supplement</label>
                            <div class="input-group">
                                <span class="input-group-text cost-symbol">₹</span>
                                <input type="number" class="form-control" name="single_supplement" value="{{ $e->single_supplement ?? '' }}" step="0.01" min="0">
                            </div>
                            <small class="text-muted">Charged once, for the whole experience, to a traveller left without a room-mate. Only applies where the experience houses people.</small>
                        </div>
                        <div class="col-md-12" data-exp-categories="{{ $forScheduled }}">
                            <label class="form-label">Seasonal Price Variation</label>
                            <p class="text-muted small mb-2">
                                Charge more (or less) in certain seasons. Name the period and set how much the
                                per-person price changes - use a minus for a discount. Leave empty if the price is
                                the same all year.
                            </p>
                            @php
                                // Normalise whatever is stored into {label, adjustment_percent} rows.
                                $seasonRows = collect($e->seasonal_price_variation ?? [])
                                    ->map(fn ($r) => is_array($r) ? [
                                        'label' => $r['label'] ?? ($r['season'] ?? ''),
                                        'adjustment_percent' => $r['adjustment_percent'] ?? ($r['adjustment'] ?? ''),
                                    ] : ['label' => (string) $r, 'adjustment_percent' => ''])
                                    ->filter(fn ($r) => $r['label'] !== '')
                                    ->values();
                            @endphp
                            <div class="table-responsive">
                                <table class="table table-sm align-middle" id="seasonalTable">
                                    <thead>
                                        <tr>
                                            <th style="min-width:220px;">Season / period</th>
                                            <th style="width:200px;">Price change</th>
                                            <th style="width:48px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="seasonalRows">
                                        @forelse ($seasonRows as $i => $row)
                                            <tr class="seasonal-row">
                                                <td>
                                                    <input type="text" class="form-control form-control-sm season-label"
                                                        name="seasonal_price_variation[{{ $i }}][label]"
                                                        value="{{ $row['label'] }}" placeholder="e.g. Peak - Oct to Nov">
                                                </td>
                                                <td>
                                                    <div class="input-group input-group-sm">
                                                        <input type="number" class="form-control season-adjust"
                                                            name="seasonal_price_variation[{{ $i }}][adjustment_percent]"
                                                            value="{{ $row['adjustment_percent'] }}" step="1" placeholder="e.g. 20 or -15">
                                                        <span class="input-group-text">%</span>
                                                    </div>
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-sm btn-outline-danger season-remove" title="Remove">
                                                        <i class="bi bi-x-lg"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                        @empty
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-success" id="seasonalAddRow">
                                <i class="bi bi-plus-lg me-1"></i> Add season
                            </button>
                            {{-- Row template (index filled in by JS on add). --}}
                            <template id="seasonalRowTpl">
                                <tr class="seasonal-row">
                                    <td>
                                        <input type="text" class="form-control form-control-sm season-label"
                                            name="seasonal_price_variation[__IDX__][label]" placeholder="e.g. Peak - Oct to Nov">
                                    </td>
                                    <td>
                                        <div class="input-group input-group-sm">
                                            <input type="number" class="form-control season-adjust"
                                                name="seasonal_price_variation[__IDX__][adjustment_percent]" step="1" placeholder="e.g. 20 or -15">
                                            <span class="input-group-text">%</span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-danger season-remove" title="Remove">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </td>
                                </tr>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Rooms & Pricing: a stay only. It charges by room and board rather
             than per head, and the save refuses a stay with no room priced -
             a refusal this form had no way to answer until these rows were
             here. Same fields and save keys as the partner form. --}}
        <div class="accordion-item" data-exp-categories="{{ $catStay }}">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionRooms">
                    <i class="bi bi-door-open me-2"></i> Rooms & Pricing
                </button>
            </h2>
            <div id="sectionRooms" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-3">
                            <label class="form-label">Number of Rooms</label>
                            <input type="number" class="form-control" name="total_rooms" value="{{ $e->total_rooms ?? '' }}" min="1">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Guests It Sleeps</label>
                            <input type="number" class="form-control" name="total_guests" value="{{ $e->total_guests ?? '' }}" min="1">
                        </div>
                    </div>
                    <label class="form-label mb-1">Room Prices</label>
                    <p class="text-muted small mb-2">One row for each price: the room type, the meal plan, and what it costs a night.</p>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead><tr><th>Room type</th><th>Meal plan</th><th style="width:200px;">Price / night</th><th style="width:48px;"></th></tr></thead>
                            <tbody id="roomRateRows" data-next="{{ $roomRates->count() }}">
                                @foreach ($roomRates as $rate)
                                <tr class="repeater-row">
                                    <td>
                                        <select class="form-select custom-select" name="room_rates[{{ $loop->index }}][occupancy]">
                                            <option value="">Room type...</option>
                                            @foreach ($roomCategories as $rc)
                                                <option value="{{ $rc }}" {{ $rate->occupancy === $rc ? 'selected' : '' }}>{{ $rc }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td>
                                        <select class="form-select custom-select" name="room_rates[{{ $loop->index }}][meal_plan]">
                                            <option value="">Meal plan...</option>
                                            @foreach ($mealPlans as $mp)
                                                <option value="{{ $mp }}" {{ $rate->meal_plan === $mp ? 'selected' : '' }}>{{ $mp }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td><input type="number" class="form-control" name="room_rates[{{ $loop->index }}][price]" value="{{ (float) $rate->price }}" step="0.01" min="0"></td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-danger repeater-remove" title="Remove"><i class="bi bi-x-lg"></i></button>
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-success repeater-add" data-list="#roomRateRows" data-tpl="#roomRateTpl">
                        <i class="bi bi-plus-lg me-1"></i> Add a price
                    </button>
                    <template id="roomRateTpl">
                        <tr class="repeater-row">
                            <td>
                                <select class="form-select custom-select" name="room_rates[__IDX__][occupancy]">
                                    <option value="">Room type...</option>
                                    @foreach ($roomCategories as $rc)
                                        <option value="{{ $rc }}">{{ $rc }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td>
                                <select class="form-select custom-select" name="room_rates[__IDX__][meal_plan]">
                                    <option value="">Meal plan...</option>
                                    @foreach ($mealPlans as $mp)
                                        <option value="{{ $mp }}">{{ $mp }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td><input type="number" class="form-control" name="room_rates[__IDX__][price]" step="0.01" min="0"></td>
                            <td class="text-center">
                                <button type="button" class="btn btn-sm btn-outline-danger repeater-remove" title="Remove"><i class="bi bi-x-lg"></i></button>
                            </td>
                        </tr>
                    </template>
                </div>
            </div>
        </div>

        {{-- Add-ons: optional extras hung off the listing. Offered on a stay and
             a guided activity, never a workshop, as on the partner form. --}}
        <div class="accordion-item" data-exp-categories="{{ $forAddons }}">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionAddons">
                    <i class="bi bi-plus-square me-2"></i> Add-ons
                </button>
            </h2>
            <div id="sectionAddons" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <p class="text-muted small mb-2">Extras a traveller can add, such as a village walk or a cooking class. Leave the price blank if it is included.</p>
                    <div id="addonRows" data-next="{{ $addons->count() }}">
                        @foreach ($addons as $addon)
                        <div class="border rounded p-2 mb-2 repeater-row">
                            <div class="row g-2">
                                <div class="col-md-5"><input type="text" class="form-control" name="addons[{{ $loop->index }}][name]" value="{{ $addon->name }}" placeholder="Name"></div>
                                <div class="col-md-3"><input type="number" class="form-control" name="addons[{{ $loop->index }}][price]" value="{{ $addon->price === null ? '' : (float) $addon->price }}" step="0.01" min="0" placeholder="Price (optional)"></div>
                                <div class="col-md-3"><input type="text" class="form-control" name="addons[{{ $loop->index }}][price_unit]" value="{{ $addon->price_unit }}" placeholder="per person"></div>
                                <div class="col-md-1"><button type="button" class="btn btn-sm btn-outline-danger w-100 repeater-remove" title="Remove"><i class="bi bi-x-lg"></i></button></div>
                                <div class="col-12"><textarea class="form-control" name="addons[{{ $loop->index }}][description]" rows="2" placeholder="What it involves (optional)">{{ $addon->description }}</textarea></div>
                            </div>
                        </div>
                        @endforeach
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-success repeater-add" data-list="#addonRows" data-tpl="#addonTpl">
                        <i class="bi bi-plus-lg me-1"></i> Add an extra
                    </button>
                    <template id="addonTpl">
                        <div class="border rounded p-2 mb-2 repeater-row">
                            <div class="row g-2">
                                <div class="col-md-5"><input type="text" class="form-control" name="addons[__IDX__][name]" placeholder="Name"></div>
                                <div class="col-md-3"><input type="number" class="form-control" name="addons[__IDX__][price]" step="0.01" min="0" placeholder="Price (optional)"></div>
                                <div class="col-md-3"><input type="text" class="form-control" name="addons[__IDX__][price_unit]" placeholder="per person"></div>
                                <div class="col-md-1"><button type="button" class="btn btn-sm btn-outline-danger w-100 repeater-remove" title="Remove"><i class="bi bi-x-lg"></i></button></div>
                                <div class="col-12"><textarea class="form-control" name="addons[__IDX__][description]" rows="2" placeholder="What it involves (optional)"></textarea></div>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        {{-- Section 8: OSP & Practical Info --}}
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionPractical">
                    <i class="bi bi-journal-text me-2"></i> OSP & Practical Info
                </button>
            </h2>
            <div id="sectionPractical" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" name="osps_involved" id="ospsInvolved" value="1" {{ $e && $e->osps_involved ? 'checked' : '' }}>
                                <label class="form-check-label" for="ospsInvolved"><i class="bi bi-people"></i> OSPs Involved</label>
                            </div>
                        </div>
                        {{-- Was a textarea asking for a hand-written JSON array.
                             Nobody running this dashboard should have to know
                             JSON, and one stray comma silently emptied the
                             field. Same options the app offers, from the same
                             system list. --}}
                        <div class="col-md-12">
                            <label class="form-label">OSP Services</label>
                            @php
                                $selectedOspServices = $e && is_array($e->osp_services) ? $e->osp_services : [];
                            @endphp
                            <div class="d-flex flex-wrap gap-3">
                                @foreach($serviceTypes as $serviceType)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox"
                                               name="osp_services[]"
                                               value="{{ $serviceType }}"
                                               id="ospService{{ $loop->index }}"
                                               {{ in_array($serviceType, $selectedOspServices, true) ? 'checked' : '' }}>
                                        <label class="form-check-label" for="ospService{{ $loop->index }}">{{ $serviceType }}</label>
                                    </div>
                                @endforeach
                            </div>
                            <small class="text-muted">Which kinds of provider this experience needs.</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Traveller Bring List</label>
                            <textarea class="form-control" name="traveller_bring_list" placeholder="List of things travellers should bring..." rows="3">{{ $e->traveller_bring_list ?? '' }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Clothing Recommendations</label>
                            <textarea class="form-control" name="clothing_recommendations" placeholder="Recommended clothing and gear..." rows="3">{{ $e->clothing_recommendations ?? '' }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Health Notes</label>
                            <textarea class="form-control" name="health_notes" placeholder="Health advisories, vaccinations, altitude sickness..." rows="3">{{ $e->health_notes ?? '' }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Connectivity Notes</label>
                            <textarea class="form-control" name="connectivity_notes" placeholder="Mobile/internet connectivity info..." rows="3">{{ $e->connectivity_notes ?? '' }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Cultural Etiquette</label>
                            <textarea class="form-control" name="cultural_etiquette" placeholder="Do's and don'ts, local customs..." rows="3">{{ $e->cultural_etiquette ?? '' }}</textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 9: Operational (HCT Internal) --}}
        <div class="accordion-item" data-exp-categories="{{ $forScheduled }}">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionOperational">
                    <i class="bi bi-lock me-2"></i> Operational (HCT Internal)
                </button>
            </h2>
            <div id="sectionOperational" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="alert alert-light border small mb-3">
                        <i class="bi bi-info-circle"></i> This section is for internal HCT use only and is not visible to travellers or providers.
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Operational Risks</label>
                            <textarea class="form-control" name="operational_risks" placeholder="Known risks and mitigation strategies..." rows="3">{{ $e->operational_risks ?? '' }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Past Issues</label>
                            <textarea class="form-control" name="past_issues" placeholder="Historical issues, complaints, incidents..." rows="3">{{ $e->past_issues ?? '' }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Backup Options</label>
                            <textarea class="form-control" name="backup_options" placeholder="Alternative plans if experience cannot run..." rows="3">{{ $e->backup_options ?? '' }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Emergency Notes</label>
                            <textarea class="form-control" name="emergency_notes" placeholder="Emergency contacts, nearest hospital, evacuation routes..." rows="3">{{ $e->emergency_notes ?? '' }}</textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 10: Media & Settings --}}
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sectionMedia">
                    <i class="bi bi-image me-2"></i> Media & Settings
                </button>
            </h2>
            <div id="sectionMedia" class="accordion-collapse collapse" data-bs-parent="#experienceAccordion">
                <div class="accordion-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Card Image</label>
                            @if($e && $e->card_image)
                                {{-- Marked for removal here, actually removed on Save: the
                                     cross is not a delete button, so nothing goes by accident. --}}
                                <div class="mb-2 photo-tile" id="currentCardImage">
                                    <img src="{{ $e->card_image }}" class="rounded img-preview-md" alt="Card image">
                                    <button type="button" class="photo-drop" data-drop-card
                                            title="Remove this image" aria-label="Remove this image">&times;</button>
                                </div>
                                <div class="mb-2 small text-muted d-none" id="cardImageDropped">
                                    Card image will be removed when you save.
                                    <button type="button" class="btn btn-link btn-sm p-0 align-baseline" id="cardImageKeep">Keep it</button>
                                </div>
                            @endif
                            <input type="file" class="form-control" name="card_image" accept="image/*" id="cardImageInput">
                            <small class="text-muted">Recommended: 800x600px, JPG or PNG</small>
                            <div id="cardImagePreview" class="mt-2"></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Gallery Images</label>
                            @if($e && $e->gallery && count($e->gallery))
                                <div class="mb-2 d-flex gap-1 flex-wrap" id="currentGallery">
                                    @foreach($e->gallery as $gidx => $img)
                                        <div class="photo-tile" data-path="{{ $img }}">
                                            <img src="{{ $img }}" class="rounded img-thumb-gallery" alt="Gallery">
                                            <button type="button" class="photo-drop" data-drop-gallery
                                                    title="Remove this image" aria-label="Remove this image">&times;</button>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="mb-2 small text-muted d-none" id="galleryDropped"></div>
                            @endif
                            <input type="file" class="form-control" name="gallery[]" accept="image/*" multiple>
                            <small class="text-muted">Select multiple images for the gallery</small>
                        </div>
                        <div class="col-md-3">
                            {{-- Approving is what puts these two on sale, so the
                                 switch waits for it. --}}
                            @php $awaitsApproval = $e && in_array($e->approval_status, ['pending', 'rejected'], true); @endphp
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" name="is_active" id="isActive" value="1" @checked(!$awaitsApproval && (!$e || $e->is_active)) @disabled($awaitsApproval)>
                                <label class="form-check-label" for="isActive">Active</label>
                            </div>
                            @if($awaitsApproval)
                                <small class="text-muted">Press Approve at the top of this page to switch it on.</small>
                            @endif
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Sort Order</label>
                            <input type="number" class="form-control" name="sort_order" value="{{ $e->sort_order ?? 0 }}" min="0">
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <div class="d-flex justify-content-between mt-4 mb-3">
        <a href="{{ url('/experiences') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left"></i> Cancel
        </a>
        <div class="d-flex gap-2">
            {{-- A half-finished listing can be parked instead of lost. Offered
                 on a new experience and on one already a draft - never on a
                 published one, where it would quietly take it off sale. --}}
            @if(!$e || $e->approval_status === 'draft')
            <button type="submit" class="btn btn-outline-secondary btn-lg" id="btnSaveDraft">
                <i class="bi bi-file-earmark"></i> Save as Draft
            </button>
            @endif
            <button type="submit" class="btn btn-success btn-lg" id="btnSave">
                <i class="bi bi-check-lg"></i> Save Experience
            </button>
        </div>
    </div>
</form>

@if($e && ($e->approval_status === 'pending' || $e->pending_changes))
    {{-- Why it was turned down is written on the row and shown to the provider,
         so it is asked for. Optional: some rejections need no explaining. --}}
    <div class="modal fade" id="rejectExpModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Reject this experience</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label" for="rejectExpReason">Why? The provider will see this.</label>
                    <textarea class="form-control" id="rejectExpReason" rows="3" maxlength="500"
                              placeholder="What needs to change before this can go live"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmRejectExp">Reject</button>
                </div>
            </div>
        </div>
    </div>
@endif

@endsection

@section('js')
<script>
// ---- Approve / reject ----
// The server work has been here since the pending page existed; what it lost
// on 2026-07-30, when that page became a redirect to the list, was any button.
$(document).on('click', '#btnApproveExp', function() {
    var btn = $(this).prop('disabled', true);
    ajaxPost({ approve_experience: 1, id: btn.data('id') }, function() {
        showAlert('Approved - it is live now.', 'success');
        setTimeout(function() { window.location.reload(); }, 600);
    }, function(xhr) {
        // Approving a parked edit replays it through the normal save, so this
        // fails the way any save fails, and the reason is the useful part.
        btn.prop('disabled', false);
        showAlert((xhr.responseJSON && xhr.responseJSON.error) || 'Could not approve this experience.', 'danger');
    });
});

$(document).on('click', '#btnRejectExp', function() {
    $('#rejectExpReason').val('');
    new bootstrap.Modal($('#rejectExpModal')[0]).show();
});

$(document).on('click', '#confirmRejectExp', function() {
    var btn = $(this).prop('disabled', true);
    ajaxPost({
        reject_experience: 1,
        id: $('#btnRejectExp').data('id'),
        reason: $('#rejectExpReason').val()
    }, function() {
        btn.prop('disabled', false);
        bootstrap.Modal.getInstance($('#rejectExpModal')[0]).hide();
        showAlert('Rejected - the provider can revise it and send it again.', 'success');
        setTimeout(function() { window.location.reload(); }, 600);
    }, function(xhr) {
        btn.prop('disabled', false);
        showAlert((xhr.responseJSON && xhr.responseJSON.error) || 'Could not reject this experience.', 'danger');
    });
});

// Pre-loaded experience days data for edit mode
var existingDays = @json($e && $e->days ? $e->days : []);
var inclusionOptions = ['breakfast', 'lunch', 'dinner', 'snacks', 'accommodation', 'guide', 'transport'];
var dayCounter = 0;

jQuery(function() {
    toggleDurationFields();
    toggleAccommodationCategory();
    // After the day cards are built, so a stay's hidden itinerary is disabled
    // along with the rest of its section.
    applyCategory();
    jQuery('#expCategory').on('change', applyCategory);

    // ── Repeaters: price tiers, room prices and add-ons ──
    // Each list numbers its own rows; a new one takes the next free index so
    // it never shares a name with a row already on the page.
    jQuery(document).on('click', '.repeater-add', function() {
        var list = jQuery(jQuery(this).data('list'));
        var idx = parseInt(list.attr('data-next'), 10) || 0;
        list.attr('data-next', idx + 1);
        var row = jQuery(jQuery(jQuery(this).data('tpl')).html().replace(/__IDX__/g, idx));
        row.find('.cost-symbol').text(jQuery('#priceCurrency').find(':selected').data('symbol') || '₹');
        list.append(row);
        row.find('select.custom-select').each(function() { window.buildCustomDropdown(this); });
    });
    jQuery(document).on('click', '.repeater-remove', function() {
        jQuery(this).closest('.repeater-row').remove();
        recomputeBaseCost();
    });

    // ── Seasonal price variation: friendly add/remove rows (no JSON typing) ──
    var seasonalIdx = jQuery('#seasonalRows .seasonal-row').length;
    jQuery('#seasonalAddRow').on('click', function() {
        var html = jQuery('#seasonalRowTpl').html().replace(/__IDX__/g, seasonalIdx++);
        jQuery('#seasonalRows').append(html);
    });
    // Delegated so it also catches rows added after load.
    jQuery('#seasonalRows').on('click', '.season-remove', function() {
        jQuery(this).closest('tr.seasonal-row').remove();
    });

    // Update currency symbols when currency dropdown changes
    jQuery('#priceCurrency').on('change', function() {
        var selected = jQuery(this).find(':selected');
        var symbol = selected.data('symbol') || '₹';
        jQuery('#sectionCosting .cost-symbol').text(symbol);
    });

    /**
     * The same two sums the server makes on save, shown while they are typed.
     *
     * The host's price is the cheapest slab when slabs are filled and the sum
     * of the components when they are not — saveExperience stores exactly
     * that. The traveller's price is each of those with the markup on top. The
     * box used to sum the components whichever was in use, so a listing priced
     * by slabs showed a figure nothing charged.
     */
    function slabRows() {
        var rows = [];
        jQuery('[name^="price_slabs"][name$="[price_per_person]"]').each(function() {
            var price = parseFloat(jQuery(this).val());
            if (!(price > 0)) return;
            var persons = parseInt(jQuery(this).closest('tr').find('[name$="[min_persons]"]').val(), 10);
            if (persons >= 1) rows.push({ persons: persons, price: price });
        });
        return rows.sort(function(a, b) { return a.persons - b.persons; });
    }

    function componentSum() {
        var sum = 0;
        jQuery('.cost-component').each(function() { sum += parseFloat(jQuery(this).val()) || 0; });
        return sum;
    }

    function recomputeBaseCost() {
        var slabs = slabRows();
        var symbol = jQuery('#sectionCosting .cost-symbol').first().text() || '₹';
        var markup = parseFloat(jQuery('[name="markup_percent"]').val()) || 0;
        var withMarkup = function(n) { return n * (1 + markup / 100); };
        var money = function(n) {
            return symbol + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
        };

        var cheapest = slabs.length
            ? Math.min.apply(null, slabs.map(function(r) { return r.price; }))
            : componentSum();
        jQuery('#baseCostPreview').val(cheapest.toFixed(2));

        if (!(cheapest > 0)) {
            jQuery('#travellerPriceNote').text('No price set yet.');
            jQuery('#travellerPriceRows').empty();
            return;
        }

        jQuery('#travellerPriceNote').text(markup > 0
            ? 'Host’s price plus ' + markup + '% markup.'
            : 'No markup set — the host’s price is the price.');

        var html = '<div>Shown on cards as <strong>from ' + money(withMarkup(cheapest)) + '</strong> per person.</div>';
        if (slabs.length) {
            html += '<div class="mt-1">';
            slabs.forEach(function(r, i) {
                var upto = slabs[i + 1] ? (slabs[i + 1].persons - 1) : null;
                var who = upto === null
                    ? r.persons + '+ travellers'
                    : (upto > r.persons ? r.persons + '–' + upto + ' travellers'
                                        : r.persons + (r.persons === 1 ? ' traveller' : ' travellers'));
                html += '<div>' + who + ': <strong>' + money(withMarkup(r.price)) + '</strong> each'
                     + (markup > 0 ? ' <span class="text-muted">(host keeps ' + money(r.price) + ')</span>' : '')
                     + '</div>';
            });
            html += '</div>';
        } else if (markup > 0) {
            html += '<div class="mt-1 text-muted">Host keeps ' + money(cheapest) + ' per person.</div>';
        }
        jQuery('#travellerPriceRows').html(html);
    }

    jQuery(document).on('input change',
        '.cost-component, [name="markup_percent"], [name^="price_slabs"]', recomputeBaseCost);
    jQuery('#priceCurrency').on('change', recomputeBaseCost);
    recomputeBaseCost();

    // Add day button (multi-day only)
    jQuery('#btnAddDay').on('click', function() {
        addDayCard(null, true);
    });

    // Remove day (delegated)
    jQuery('#experienceDaysContainer').on('click', '.btn-remove-day', function() {
        jQuery(this).closest('.day-card-item').remove();
        reindexDayCards();
    });
});

// Auto-slug generation from name
jQuery('#expName').on('keyup blur', function() {
    var slug = jQuery(this).val()
        .toLowerCase()
        .replace(/[^a-z0-9\s-]/g, '')
        .replace(/\s+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '');
    jQuery('#expSlug').val(slug);
});

// Short description character count
jQuery('textarea[name="short_description"]').on('input', function() {
    jQuery('#shortDescCount').text(jQuery(this).val().length);
});

// Duration type toggle
jQuery('.duration-type-radio').on('change', function() {
    toggleDurationFields();
});

function toggleDurationFields() {
    var durationType = jQuery('input[name="duration_type"]:checked').val();
    if (durationType === 'less_than_day') {
        jQuery('#durationHoursGroup').show();
        jQuery('.multi-day-field').hide();
    } else if (durationType === 'multi_day') {
        jQuery('#durationHoursGroup').hide();
        jQuery('.multi-day-field').show();
    } else {
        jQuery('#durationHoursGroup').hide();
        jQuery('.multi-day-field').hide();
    }

    // Day-wise: show for all types; repeater add/remove only for multi_day
    //
    // toggleClass, not toggle(): the button is markup-hidden with d-none, and
    // Bootstrap writes that as display:none !important, which beats the inline
    // style jQuery's toggle() sets. So picking Multi-Day tried to show the
    // button and CSS kept it hidden - there was no way to add a second day at
    // all, on any experience.
    var isMulti = durationType === 'multi_day';
    jQuery('#btnAddDay').toggleClass('d-none', !isMulti);

    // Rebuild day cards when type changes
    var container = jQuery('#experienceDaysContainer');
    container.empty();
    dayCounter = 0;

    if (isMulti) {
        // Multi-day: load existing or show 1 default card
        if (existingDays.length > 0) {
            existingDays.forEach(function(d) { addDayCard(d, true); });
        } else {
            addDayCard(null, true);
        }
    } else {
        // Single/less-than-day: exactly 1 card, no remove
        var existing = existingDays.length > 0 ? existingDays[0] : null;
        addDayCard(existing, false);
    }
}

function addDayCard(data, removable) {
    var i = dayCounter++;
    var container = jQuery('#experienceDaysContainer');
    var dayNum = container.children().length + 1;
    var title = data ? (data.title || '') : '';
    var desc = data ? (data.short_description || '') : '';
    var inclusions = data && data.inclusions ? data.inclusions : [];

    var card = '<div class="card mb-2 day-card-item day-card-shell">';
    card += '<div class="card-header py-2 d-flex align-items-center gap-2 day-card-header">';
    card += '<span class="badge day-number-badge day-card-badge">Day ' + dayNum + '</span>';
    card += '<input type="hidden" class="day-number-input" name="experience_days[' + i + '][day_number]" value="' + dayNum + '">';
    card += '<input type="text" class="form-control form-control-sm flex-grow-1" name="experience_days[' + i + '][title]" placeholder="Title (e.g. Acclimatization Day)" value="' + escAttr(title) + '">';
    if (removable) {
        card += '<button type="button" class="btn btn-outline-danger btn-sm btn-remove-day" title="Remove"><i class="bi bi-x-lg"></i></button>';
    }
    card += '</div>';
    card += '<div class="card-body py-2">';
    card += '<div class="row g-2">';

    // Short description
    card += '<div class="col-12">';
    card += '<textarea class="form-control form-control-sm day-card-textarea" name="experience_days[' + i + '][short_description]" placeholder="What happens on this day..." rows="2">' + escHtml(desc) + '</textarea>';
    card += '</div>';

    // Inclusion checkboxes
    card += '<div class="col-12">';
    card += '<label class="form-label small mb-1 fw-semibold">Inclusions</label>';
    card += '<div class="d-flex flex-wrap gap-2">';
    inclusionOptions.forEach(function(opt) {
        var checked = inclusions.indexOf(opt) !== -1 ? ' checked' : '';
        var iconMap = { breakfast: 'bi-cup-hot', lunch: 'bi-egg-fried', dinner: 'bi-moon-stars', snacks: 'bi-basket', accommodation: 'bi-house', guide: 'bi-person-badge', transport: 'bi-truck' };
        var icon = iconMap[opt] || 'bi-check';
        card += '<div class="form-check form-check-inline mb-0">';
        card += '<input class="form-check-input" type="checkbox" name="experience_days[' + i + '][inclusions][]" value="' + opt + '" id="dayInc_' + i + '_' + opt + '"' + checked + '>';
        card += '<label class="form-check-label small" for="dayInc_' + i + '_' + opt + '"><i class="bi ' + icon + '"></i> ' + opt.charAt(0).toUpperCase() + opt.slice(1) + '</label>';
        card += '</div>';
    });
    card += '</div>';
    card += '</div>';

    card += '</div></div></div>';
    container.append(card);
    reindexDayCards();
}

function reindexDayCards() {
    var cards = jQuery('#experienceDaysContainer .day-card-item');
    cards.each(function(idx) {
        var dayNum = idx + 1;
        jQuery(this).find('.day-number-badge').text('Day ' + dayNum);
        jQuery(this).find('.day-number-input').val(dayNum);
    });

    // The last day cannot be removed. An experience with no days at all is not
    // a thing anybody means to make, and until the Add Day button was fixed
    // there was no way back from it short of reloading the page.
    var only = cards.length < 2;
    cards.find('.btn-remove-day')
        .prop('disabled', only)
        .attr('title', only ? 'An experience needs at least one day' : 'Remove');
}

function escAttr(str) {
    return String(str).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

function escHtml(str) {
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

// Accommodation category toggle
jQuery('#includesAccommodation').on('change', function() {
    toggleAccommodationCategory();
});

// toggleClass, not show(): the group starts hidden with d-none, which is
// display:none !important and beats the inline style show() writes, so
// ticking Accommodation on a listing that had none never showed the grade.
function toggleAccommodationCategory() {
    jQuery('#accommodationCategoryGroup').toggleClass('d-none', !jQuery('#includesAccommodation').is(':checked'));
}

/**
 * The category decides which sections apply, as on the partner form.
 *
 * Hidden, never removed, so switching back loses nothing typed. Their fields
 * are disabled while hidden, and a disabled field is not posted - the server
 * only replaces what it is sent, so a stay saved here leaves an itinerary or
 * a price grid it has no place for exactly as it was, and posts no blank day
 * card. With no category chosen every section shows, for listings filed
 * before there were categories.
 */
function applyCategory() {
    var chosen = jQuery('#expCategory').val();
    jQuery('#experienceForm [data-exp-categories]').each(function() {
        var el = jQuery(this);
        var applies = !chosen || String(el.data('exp-categories')).split('|').indexOf(chosen) !== -1;
        el.toggleClass('d-none', !applies);
        el.find('input, select, textarea').prop('disabled', !applies);
        if (!applies) el.find('.accordion-collapse').removeClass('show');
    });
}

// Card image preview
jQuery('#cardImageInput').on('change', function() {
    var file = this.files[0];
    if (file) {
        var reader = new FileReader();
        reader.onload = function(ev) {
            jQuery('#cardImagePreview').html('<img src="' + ev.target.result + '" class="rounded img-preview-sm" alt="Preview">');
        };
        reader.readAsDataURL(file);
    } else {
        jQuery('#cardImagePreview').empty();
    }
});

// ── Taking a photo down.
//
// The cross marks it; Save removes it. Nothing is deleted on the click, so a
// mis-aimed cross costs a second click on "Keep it" and nothing else - and
// leaving the page without saving leaves every photo where it was.
var cardImageDropped = false;

jQuery(document).on('click', '[data-drop-card]', function() {
    cardImageDropped = true;
    jQuery('#currentCardImage').addClass('d-none');
    jQuery('#cardImageDropped').removeClass('d-none');
});

jQuery(document).on('click', '#cardImageKeep', function() {
    cardImageDropped = false;
    jQuery('#currentCardImage').removeClass('d-none');
    jQuery('#cardImageDropped').addClass('d-none');
});

jQuery(document).on('click', '[data-drop-gallery]', function() {
    jQuery(this).closest('.photo-tile').remove();
    var left = jQuery('#currentGallery .photo-tile').length;
    jQuery('#galleryDropped')
        .toggleClass('d-none', left === jQuery('#currentGallery').data('started'))
        .text(left
            ? 'Removed photos go when you save. ' + left + ' will be kept.'
            : 'All current photos will be removed when you save.');
});
jQuery('#currentGallery').data('started', jQuery('#currentGallery .photo-tile').length);

/**
 * Tell the save which photos survive.
 *
 * The card image needs a word of its own: a blank field cannot mean "take it
 * down", because the field is blank on every save that does not touch photos.
 * The gallery is the other way round - the server keeps whatever list it is
 * sent, so the list is what is still on screen. Sending one empty entry is how
 * "keep none" is said; the server drops anything that is not a stored path.
 */
function appendPhotoChoices(formData) {
    if (cardImageDropped) {
        formData.set('remove_card_image', '1');
    }

    var $gallery = jQuery('#currentGallery');
    if (! $gallery.length) return;

    var kept = $gallery.find('.photo-tile').map(function() {
        return jQuery(this).data('path');
    }).get();

    if (kept.length === $gallery.data('started')) return;   // nothing was dropped
    if (! kept.length) { formData.append('gallery[]', ''); return; }
    kept.forEach(function(path) { formData.append('gallery[]', path); });
}

// Which button was pressed. A draft is parked half-finished on purpose, so it
// is held to the name alone - everything else can be filled in later.
var savingAsDraft = false;
// True for a new listing and for one still a draft - the only two states the
// draft button is offered in, and the only two where pressing Save Experience
// should change where the listing stands. On anything else the status is left
// exactly as it is: an edit to a rejected listing must not quietly approve it.
var draftOrNew = {{ (!$e || $e->approval_status === 'draft') ? 'true' : 'false' }};
jQuery('#btnSaveDraft').on('click', function() { savingAsDraft = true; });
jQuery('#btnSave').on('click', function() { savingAsDraft = false; });

// Enter in a text box submits the form without either button being pressed, so
// the flag above would still hold whatever was last clicked - a failed draft
// followed by Enter would have saved another draft. The browser names the
// button that actually submitted; the flag is only the fallback for browsers
// that do not.
function submittedAsDraft(ev) {
    var by = ev.originalEvent && ev.originalEvent.submitter;
    return by ? by.id === 'btnSaveDraft' : savingAsDraft;
}

// What the form calls a field, for saying which one is missing. The label sits
// beside the input in the same column; the asterisk that marks it required is
// not part of the name.
function fieldLabel(el) {
    var $el = jQuery(el);
    var text = $el.closest('.col-md-2, .col-md-3, .col-md-4, .col-md-6, .col-md-12, .col-12')
        .find('label').first().text();
    return jQuery.trim((text || $el.attr('name') || 'A required field').replace('*', ''));
}

// Form submission
jQuery('#experienceForm').on('submit', function(ev) {
    ev.preventDefault();
    jQuery('#saveProblem').addClass('d-none');
    savingAsDraft = submittedAsDraft(ev);

    // Check required fields (no need to expand accordions first)
    var firstInvalid = null;
    var missing = [];
    jQuery(this).find('[required]').each(function() {
        // A draft insists only on the name - without it nobody can find the
        // draft again, and that is the whole of what a draft promises.
        if (savingAsDraft && jQuery(this).attr('name') !== 'name') {
            jQuery(this).removeClass('is-invalid');
            return;
        }
        if (!jQuery(this).val()) {
            jQuery(this).addClass('is-invalid');
            missing.push(fieldLabel(this));
            if (!firstInvalid) firstInvalid = jQuery(this);
        } else {
            jQuery(this).removeClass('is-invalid');
        }
    });
    if (firstInvalid) {
        // Expand the accordion section containing the invalid field
        var accordionBody = firstInvalid.closest('.accordion-collapse');
        if (accordionBody.length && !accordionBody.hasClass('show')) {
            new bootstrap.Collapse(accordionBody[0], { toggle: true });
        }
        setTimeout(function() {
            firstInvalid.focus();
            firstInvalid[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
        }, 400);
        // Name them. "Please fill in all required fields" sent the admin back
        // to hunt through nine collapsed sections for the one box at fault.
        showSaveProblem(
            savingAsDraft ? 'This draft cannot be saved yet.' : 'This experience cannot be published yet.',
            missing.map(function(f) { return f + ' is required.'; })
        );
        return;
    }

    var form = this;
    var formData = new FormData(form);
    formData.append('save_experience', 1);
    appendPhotoChoices(formData);
    if (savingAsDraft) {
        formData.set('approval_status', 'draft');
    } else if (draftOrNew) {
        // Publishing. Without this a draft stayed a draft however complete it
        // became, because the form sends no status of its own and the row
        // already held one.
        formData.set('approval_status', 'approved');
    }

    // Handle unchecked checkboxes - send 0 for boolean fields
    var booleanFields = [
        'includes_accommodation', 'includes_meals_breakfast', 'includes_meals_lunch',
        'includes_meals_dinner', 'includes_guide', 'includes_transport',
        'trekking_required', 'road_seasonal_closure', 'osps_involved', 'is_active'
    ];
    booleanFields.forEach(function(field) {
        if (!formData.get(field)) {
            formData.set(field, '0');
        }
    });

    // A set of boxes with none ticked posts nothing, which the server reads
    // as "not sent" and so kept the old ticks. One blank entry says "none";
    // the server drops blanks before it checks the rest.
    ['best_seasons', 'available_months', 'restricted_months', 'unavailable_months', 'osp_services'].forEach(function(key) {
        var boxes = jQuery(form).find('[name="' + key + '[]"]:enabled');
        if (boxes.length && !boxes.filter(':checked').length) formData.append(key + '[]', '');
    });
    // The same for a list whose last row was removed. A list in a section
    // this category hides is disabled and says nothing, so it is left alone.
    [['price_slabs', '#slabRows'], ['room_rates', '#roomRateRows'], ['addons', '#addonRows']].forEach(function(list) {
        var rows = jQuery(list[1]);
        if (!rows.closest('[data-exp-categories].d-none').length && !rows.find('.repeater-row').length) {
            formData.append(list[0] + '[0]', '');
        }
    });

    var asDraft = savingAsDraft;
    var btn = jQuery(asDraft ? '#btnSaveDraft' : '#btnSave');
    var btnLabel = btn.html();
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Saving...');

    jQuery.ajax({
        url: '{{ route("admin.ajax") }}',
        method: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        // This page shows the reasons itself, in a box that stays. Without
        // this the global handler also fires a toast for the same failure.
        skipGlobalError: true,
        success: function(resp) {
            showAlert(asDraft ? 'Saved as a draft. It stays off sale until you publish it.' : 'Experience saved successfully!', 'success');
            setTimeout(function() {
                window.location.href = "{{ url('/experiences') }}" + (asDraft ? '?status=draft' : '');
            }, 1000);
        },
        error: function(xhr) {
            btn.prop('disabled', false).html(btnLabel);

            var r = xhr.responseJSON || {};
            var title = r.error_title
                || (asDraft ? 'This draft could not be saved.' : 'This experience cannot be published yet.');
            var reasons = r.reasons || [];

            if (!reasons.length && r.errors) {
                // Laravel's own shape, if anything upstream still returns it.
                for (var field in r.errors) {
                    reasons = reasons.concat(r.errors[field]);
                }
            }
            if (!reasons.length) {
                // No list to show - a server fault rather than a form fault.
                // Its own message already says what to do, reference and all.
                title = r.error || r.message || 'Failed to save experience (HTTP ' + xhr.status + ')';
            }

            showSaveProblem(title, reasons);
        }
    });
});

// Says what is wrong, and every reason at once. An admin who has left four
// boxes empty should not have to save four times to be told four things.
function showSaveProblem(title, reasons) {
    jQuery('#saveProblemTitle').text(title);

    var list = jQuery('#saveProblemReasons').empty();
    (reasons || []).forEach(function(reason) {
        list.append(jQuery('<li>').text(reason));
    });
    list.toggleClass('d-none', !(reasons && reasons.length));

    jQuery('#saveProblem').removeClass('d-none');
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

jQuery('#saveProblemClose').on('click', function() {
    jQuery('#saveProblem').addClass('d-none');
});
</script>
@endsection
