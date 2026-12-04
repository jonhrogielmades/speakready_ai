<div class="container py-4" style="max-width:980px">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h1 class="h3 mb-1">Communication study</h1>
            <p class="text-muted mb-0">Complete a pre-test and a later post-test using the same interview setup.</p>
        </div>
        <a class="btn btn-outline-primary" href="{{ route('interview.setup') }}">Start mock interview</a>
    </div>

    @if (session('success')) <div class="alert alert-success" role="status">{{ session('success') }}</div> @endif
    @if ($errors->any())
        <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach</ul></div>
    @endif

    @forelse ($enrollments as $enrollment)
        @php
            $cohort = $enrollment->cohort;
            $pre = $enrollment->assessments->firstWhere('phase', 'pre');
            $post = $enrollment->assessments->firstWhere('phase', 'post');
            $nextPhase = $pre ? 'post' : 'pre';
        @endphp
        <section class="card mb-3" aria-labelledby="cohort-heading-{{ $cohort->id }}">
            <div class="card-body">
                <h2 class="h5" id="cohort-heading-{{ $cohort->id }}">{{ $cohort->name }} · graduating {{ $cohort->graduation_year }}</h2>
                <p class="mb-2">Protocol: <strong>{{ $cohort->target_position }}</strong>, {{ ucfirst($cohort->difficulty) }}, {{ $cohort->question_count }} questions, {{ implode(', ', $cohort->question_types) }}, {{ $cohort->response_mode }} response.</p>
                <p class="mb-3">Pre-test: {{ $pre ? 'submitted' : 'pending' }} · Post-test: {{ $post ? 'submitted' : 'pending' }}</p>

                @if ($pre && $post)
                    <p class="mb-0">Both assessments are saved. Your results are practice measures and do not predict employment.</p>
                @else
                    <form action="{{ route('cohort.assessments.store', $cohort) }}" method="post">
                        @csrf
                        <input type="hidden" name="phase" value="{{ $nextPhase }}">
                        <h3 class="h6">Submit {{ $nextPhase === 'pre' ? 'pre-test' : 'post-test' }}</h3>
                        <p class="small text-muted">Choose a completed interview started after enrollment. All questions need measured voice answers. The post-test must use the same setup and scoring version, and come after the pre-test.</p>
                        <div class="row g-3 align-items-end">
                            <div class="col-md-6">
                                <label class="form-label" for="study-session-{{ $cohort->id }}">Completed interview</label>
                                <select class="form-select" id="study-session-{{ $cohort->id }}" name="session_id" required>
                                    <option value="">Select an interview</option>
                                    @foreach ($sessions as $interview)
                                        <option value="{{ $interview->id }}" @selected(old('session_id') == $interview->id)>
                                            #{{ $interview->id }} · {{ $interview->created_at?->format('M j, Y') }} · {{ $interview->target_position }} · {{ $interview->score ? 'scored' : 'score pending' }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="study-confidence-{{ $cohort->id }}">How confident do you feel about your interview communication? (0–100)</label>
                                <input class="form-control" id="study-confidence-{{ $cohort->id }}" name="self_reported_confidence" type="number" min="0" max="100" value="{{ old('self_reported_confidence') }}" required>
                                <small class="text-muted">0 = not confident; 100 = very confident. Report your own feeling now.</small>
                            </div>
                            <div class="col-md-2"><button class="btn btn-primary w-100" type="submit">Save</button></div>
                        </div>
                    </form>
                @endif
            </div>
        </section>
    @empty
        <div class="card"><div class="card-body">You have not been enrolled in a graduating student cohort. Ask the study administrator for enrollment.</div></div>
    @endforelse
</div>
