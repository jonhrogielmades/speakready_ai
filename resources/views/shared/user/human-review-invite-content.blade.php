<div class="container py-4" style="max-width:1000px;color:var(--tx);">
    <a href="{{ route('interview.human-review.inbox') }}" class="btn btn-link px-0">Back to invitations</a>
    <h1 class="h3 fw-bold mb-2">Review {{ $invite->session?->user?->name ?? 'interview' }}'s answers</h1>
    <p style="color:var(--tx2);">Watch each video, grade the answer, and attach comments to playback times. Your review is visible to the interview owner.</p>
    <p class="small" style="color:var(--tx3);">Grade clarity of expression, relevance to the question, and workplace professionalism from 0 to 100. For an experience-based answer, STAR covers Situation, Task, Action, and Result; leave it blank when the question does not call for that structure.</p>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @forelse($videos as $video)
        @php($feedback = $video->feedback->first())
        <section class="card mb-4" style="background:var(--sf);color:var(--tx);border-color:var(--bd);"><div class="card-body">
            <h2 class="h5 fw-bold">{{ $video->answer?->question?->question_text ?? 'Interview question' }}</h2>
            <p class="small" style="color:var(--tx2);">Video uploaded {{ $video->created_at?->format('M j, Y g:i A') }}@if($video->recorded_at) · Device-reported recording time {{ $video->recorded_at->format('M j, Y g:i A') }}@endif</p>
            @php($reviewTranscript = trim((string) ($video->answer?->delivery_transcript ?: $video->answer?->answer_text)))
            <div class="row g-3 align-items-start mb-3">
                <div class="col-lg-7">
                    <video id="reviewVideo{{ $video->id }}" controls preload="metadata" class="w-100 rounded" style="max-height:420px;background:#000;" aria-label="Recording for {{ $video->answer?->question?->question_text ?? 'interview answer' }}"><source src="{{ route('interview.human-review.video', $video) }}" type="{{ $video->mime_type }}"></video>
                </div>
                <div class="col-lg-5">
                    <section class="rounded p-3 h-100" aria-label="Saved answer transcript" style="border:1px solid var(--bd);background:var(--sf);">
                        <h3 class="h6 fw-bold mb-2">{{ trim((string) $video->answer?->delivery_transcript) !== '' ? 'Answer transcript' : 'Saved answer text' }}</h3>
                        <div style="max-height:380px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;">{{ $reviewTranscript !== '' ? $reviewTranscript : 'No transcript is available for this answer.' }}</div>
                    </section>
                </div>
            </div>
            <form method="POST" action="{{ route('interview.human-review.feedback', [$invite, $video]) }}" data-review-form data-video-id="{{ $video->id }}">
                @csrf
                <div class="row g-2">
                    @foreach(['clarity_score' => 'Clarity', 'relevance_score' => 'Relevance', 'professionalism_score' => 'Professionalism', 'star_score' => 'STAR structure (optional)'] as $field => $label)
                    <div class="col-sm-6 col-lg-3"><label class="form-label" for="{{ $field }}{{ $video->id }}">{{ $label }}</label><input id="{{ $field }}{{ $video->id }}" type="number" name="{{ $field }}" class="form-control" min="0" max="100" @if($field !== 'star_score') required @endif value="{{ old($field, $feedback?->$field) }}"></div>
                    @endforeach
                </div>
                <label class="form-label mt-3" for="overallComment{{ $video->id }}">Overall comment</label>
                <textarea id="overallComment{{ $video->id }}" name="overall_comment" maxlength="4000" rows="3" class="form-control">{{ old('overall_comment', $feedback?->overall_comment) }}</textarea>
                <div class="d-flex justify-content-between align-items-center mt-3 gap-2 flex-wrap"><h3 class="h6 fw-bold mb-0">Time-coded comments</h3><button type="button" class="btn btn-outline-secondary btn-sm" data-add-timecode>Add comment at current video time</button></div>
                <div data-timecodes>
                    @foreach($feedback?->timecodes ?? [] as $cue)
                    <div class="row g-2 mt-1" data-timecode-row><div class="col-sm-3"><label class="form-label">Time (seconds)</label><input type="number" name="timecodes[{{ $loop->index }}][at_seconds]" class="form-control" min="0" max="3600" required value="{{ $cue->at_seconds }}"></div><div class="col-sm-8"><label class="form-label">Comment</label><input type="text" name="timecodes[{{ $loop->index }}][comment]" class="form-control" maxlength="1000" required value="{{ $cue->comment }}"></div><div class="col-sm-1 d-flex align-items-end"><button type="button" class="btn btn-outline-danger" data-remove-timecode aria-label="Remove comment">×</button></div></div>
                    @endforeach
                </div>
                <button type="submit" class="btn btn-primary mt-3">{{ $feedback ? 'Update review' : 'Submit review' }}</button>
            </form>
        </div></section>
    @empty
        <p>The owner has not saved any review videos yet.</p>
    @endforelse
</div>
<script>
document.querySelectorAll('[data-review-form]').forEach(form => {
    const list = form.querySelector('[data-timecodes]');
    form.querySelector('[data-add-timecode]').addEventListener('click', () => {
        if (list.querySelectorAll('[data-timecode-row]').length >= 20) return;
        const video = document.getElementById('reviewVideo' + form.dataset.videoId);
        const index = Date.now();
        const row = document.createElement('div');
        row.className = 'row g-2 mt-1';
        row.dataset.timecodeRow = '';
        row.innerHTML = `<div class="col-sm-3"><label class="form-label">Time (seconds)</label><input type="number" name="timecodes[${index}][at_seconds]" class="form-control" min="0" max="3600" required></div><div class="col-sm-8"><label class="form-label">Comment</label><input type="text" name="timecodes[${index}][comment]" class="form-control" maxlength="1000" required></div><div class="col-sm-1 d-flex align-items-end"><button type="button" class="btn btn-outline-danger" data-remove-timecode aria-label="Remove comment">×</button></div>`;
        row.querySelector('input[type=number]').value = Math.floor(video.currentTime || 0);
        list.appendChild(row);
        row.querySelector('input[type=text]').focus();
    });
    list.addEventListener('click', event => {
        if (event.target.closest('[data-remove-timecode]')) event.target.closest('[data-timecode-row]').remove();
    });
});
</script>
