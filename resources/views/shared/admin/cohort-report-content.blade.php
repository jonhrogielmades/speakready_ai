<div class="container py-4" style="max-width:1150px">
    <a href="{{ route('admin.cohorts.index') }}">← All cohorts</a>
    <h1 class="h3 mt-2">{{ $cohort->name }} · graduating {{ $cohort->graduation_year }}</h1>
    <p>{{ $cohort->target_position }} · {{ ucfirst($cohort->difficulty) }} · {{ $cohort->question_count }} questions · {{ implode(', ', $cohort->question_types) }} · {{ $cohort->response_mode }}</p>
    <p class="text-muted">These are descriptive practice measures from paired assessments. No employment outcome or population-wide effect is inferred.</p>
    @if (session('success')) <div class="alert alert-success" role="status">{{ session('success') }}</div> @endif
    @if ($errors->any()) <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $error) <li>{{ $error }}</li> @endforeach</ul></div> @endif

    <section class="card mb-3"><div class="card-body">
        <h2 class="h5">Enroll student</h2>
        <form method="post" action="{{ route('admin.cohorts.enroll', $cohort) }}" class="d-flex flex-wrap gap-2">
            @csrf
            <label class="visually-hidden" for="study-email">Student email</label><input class="form-control" id="study-email" style="max-width:380px" name="email" type="email" placeholder="Student account email" required>
            <button class="btn btn-primary" type="submit">Enroll</button>
        </form>
    </div></section>

    <section class="card mb-3"><div class="card-body">
        <h2 class="h5">Paired summary</h2>
        <p>{{ $report['enrolled_count'] }} enrolled · {{ $report['baseline_count'] }} pre-tests · {{ $report['post_count'] }} post-tests · <strong>{{ $report['paired_count'] }} complete pairs</strong></p>
        @if ($report['paired_count'])
            <div class="row g-2">
                <div class="col-md-4">Mean confidence change: <strong>{{ $report['mean_confidence_delta'] }} points</strong></div>
                <div class="col-md-4">Mean clarity change: <strong>{{ $report['mean_clarity_delta'] }} points</strong></div>
                <div class="col-md-4">Mean speaking-rate change: <strong>{{ $report['mean_wpm_delta'] }} WPM</strong></div>
                <div class="col-md-6">Mean filler-rate change: <strong>{{ $report['mean_filler_rate_delta'] }} per 100 words</strong></div>
                <div class="col-md-6">Mean pause-rate change: <strong>{{ $report['mean_pause_rate_delta'] }} per minute</strong></div>
            </div>
        @else
            <p class="mb-0">No paired outcome yet. Submit both phases before interpreting changes.</p>
        @endif
    </div></section>

    <section class="card"><div class="card-body">
        <h2 class="h5">Participants</h2>
        <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Student</th><th>Pre-test</th><th>Post-test</th><th>Confidence change</th><th>Clarity change</th><th>WPM change</th></tr></thead><tbody>
            @foreach ($enrollments as $enrollment)
                @php
                    $pre = $enrollment->assessments->firstWhere('phase', 'pre');
                    $post = $enrollment->assessments->firstWhere('phase', 'post');
                    $pair = collect($report['pairs'])->firstWhere('user_id', $enrollment->user_id);
                @endphp
                <tr><td>{{ $enrollment->user?->email ?? 'Deleted account' }}</td><td>{{ $pre ? '#'.$pre->interview_session_id : 'Pending' }}</td><td>{{ $post ? '#'.$post->interview_session_id : 'Pending' }}</td><td>{{ $pair['confidence_delta'] ?? '—' }}</td><td>{{ $pair['clarity_delta'] ?? '—' }}</td><td>{{ $pair['wpm_delta'] ?? '—' }}</td></tr>
            @endforeach
        </tbody></table></div>
    </div></section>
</div>
