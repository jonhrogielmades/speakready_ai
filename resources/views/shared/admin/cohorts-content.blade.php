<div class="container py-4" style="max-width:1100px">
    <h1 class="h3">Communication study cohorts</h1>
    <p class="text-muted">Set one interview protocol for graduating students, enroll them before their first assessment, and compare paired pre/post results.</p>
    @if (session('success')) <div class="alert alert-success" role="status">{{ session('success') }}</div> @endif
    @if ($errors->any()) <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach</ul></div> @endif

    <section class="card mb-4"><div class="card-body">
        <h2 class="h5">Create cohort</h2>
        <form method="post" action="{{ route('admin.cohorts.store') }}" class="row g-3">
            @csrf
            <div class="col-md-8"><label class="form-label" for="study-name">Cohort name</label><input class="form-control" id="study-name" name="name" maxlength="150" value="{{ old('name') }}" required></div>
            <div class="col-md-4"><label class="form-label" for="study-year">Graduation year</label><input class="form-control" id="study-year" name="graduation_year" type="number" min="2000" max="{{ now()->year + 10 }}" value="{{ old('graduation_year', now()->year) }}" required></div>
            <div class="col-md-6"><label class="form-label" for="study-role">Target position</label><input class="form-control" id="study-role" name="target_position" value="{{ old('target_position') }}" required></div>
            <div class="col-md-2"><label class="form-label" for="study-difficulty">Difficulty</label><select class="form-select" id="study-difficulty" name="difficulty"><option value="easy">Easy</option><option value="medium" selected>Medium</option><option value="hard">Hard</option></select></div>
            <div class="col-md-2"><label class="form-label" for="study-count">Questions</label><select class="form-select" id="study-count" name="question_count">@foreach ([1,3,5,10,15,20,25,30] as $count)<option value="{{ $count }}" @selected(old('question_count', 5) == $count)>{{ $count }}</option>@endforeach</select></div>
            <div class="col-md-2"><label class="form-label" for="study-mode">Response mode</label><select class="form-select" id="study-mode" name="response_mode"><option value="voice">Voice</option><option value="hybrid">Hybrid</option></select></div>
            <fieldset class="col-12"><legend class="form-label fs-6">Question types</legend>@foreach (['Behavioral','Situational','Technical','Personal'] as $type)<label class="me-3"><input type="checkbox" name="question_types[]" value="{{ $type }}" @checked(in_array($type, old('question_types', ['Behavioral'])))> {{ $type }}</label>@endforeach</fieldset>
            <div class="col-12"><button class="btn btn-primary" type="submit">Create cohort</button></div>
        </form>
    </div></section>

    <section class="card"><div class="card-body">
        <h2 class="h5">Existing cohorts</h2>
        @forelse ($cohorts as $cohort)
            <div class="d-flex flex-wrap justify-content-between align-items-center border-top py-2 gap-2"><div><strong>{{ $cohort->name }}</strong> · {{ $cohort->graduation_year }} · {{ $cohort->enrollments_count }} enrolled</div><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.cohorts.show', $cohort) }}">View report</a></div>
        @empty
            <p class="text-muted">No cohorts yet.</p>
        @endforelse
        {{ $cohorts->links() }}
    </div></section>
</div>
