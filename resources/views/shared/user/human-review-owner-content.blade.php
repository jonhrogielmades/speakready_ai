<div class="container py-4" style="max-width:1100px;color:var(--tx);">
    <a href="{{ route('user.review', $session) }}" class="btn btn-link px-0">Back to AI Feedback Review</a>
    <h1 class="h3 fw-bold mb-2">Peer and instructor review</h1>
    <p style="color:var(--tx2);">Upload a video of an answer, then invite a SpeakReady account to grade it. Only you and active invited reviewers can watch the private video and read its saved transcript.</p>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

    <section class="card mb-4" style="background:var(--sf);color:var(--tx);border-color:var(--bd);">
        <div class="card-body">
            <h2 class="h5 fw-bold">Invite a reviewer</h2>
            <p class="small" style="color:var(--tx2);">The reviewer needs an existing active account. You can invite any other user as a peer. Instructor invitations require an administrator to verify the person's credentials first.</p>
            <form method="POST" action="{{ route('interview.human-review.invite.store', $session) }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-6"><label for="reviewerEmail" class="form-label">Reviewer account email</label><input id="reviewerEmail" name="reviewer_email" type="email" class="form-control" required maxlength="255" value="{{ old('reviewer_email') }}"></div>
                <div class="col-md-3"><label for="reviewerRole" class="form-label">Reviewer role</label><select id="reviewerRole" name="reviewer_role" class="form-select"><option value="peer" @selected(old('reviewer_role') === 'peer')>Peer</option><option value="instructor" @selected(old('reviewer_role') === 'instructor')>Verified instructor</option></select></div>
                <div class="col-md-3"><button type="submit" class="btn btn-primary w-100" @disabled($videos->isEmpty() || !in_array($session->status, ['completed', 'ended'], true))>Invite</button></div>
            </form>
            @if($videos->isEmpty())<p class="small mt-2 mb-0" style="color:var(--tx3);">Save at least one review video first.</p>@endif
            @if(!in_array($session->status, ['completed', 'ended'], true))<p class="small mt-2 mb-0" style="color:var(--tx3);">Invitations open after the interview ends.</p>@endif
        </div>
    </section>

    @if($invites->isNotEmpty())
    <section class="card mb-4" style="background:var(--sf);color:var(--tx);border-color:var(--bd);"><div class="card-body">
        <h2 class="h5 fw-bold">Reviewers</h2>
        <div class="d-flex flex-column gap-2">
            @foreach($invites as $invite)
            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
                <span>{{ $invite->reviewer?->name ?? 'Former user' }} · {{ $invite->reviewer_role === 'instructor' ? 'Verified instructor' : 'Peer' }} · {{ $invite->revoked_at ? 'Access revoked' : ($invite->reviewer_role === 'instructor' && ! $invite->reviewer?->isVerifiedInstructor() ? 'Verification unavailable' : 'Access active') }}</span>
                @if(!$invite->revoked_at)<form method="POST" action="{{ route('interview.human-review.invite.revoke', $invite) }}">@csrf<button type="submit" class="btn btn-outline-danger btn-sm">Revoke access</button></form>@endif
            </div>
            @endforeach
        </div>
    </div></section>
    @endif

    <h2 class="h5 fw-bold mb-3">Answer videos and feedback</h2>
    @forelse($session->answers as $index => $answer)
        @php($video = $videos->get($answer->id))
        <section class="card mb-3" style="background:var(--sf);color:var(--tx);border-color:var(--bd);"><div class="card-body">
            <h3 class="h6 fw-bold">Question {{ $index + 1 }}: {{ $answer->question?->question_text ?? 'Interview question' }}</h3>
            @if($video)
                <p class="small" style="color:var(--tx2);">Uploaded {{ $video->created_at?->format('M j, Y g:i A') }}@if($video->recorded_at) · Device-reported recording time {{ $video->recorded_at->format('M j, Y g:i A') }}@endif · {{ $video->duration_seconds ? gmdate('i:s', $video->duration_seconds).' measured duration' : ($video->reported_duration_seconds ? 'About '.gmdate('i:s', $video->reported_duration_seconds).' (device reported)' : 'Duration unavailable') }}</p>
                @php($reviewTranscript = trim((string) ($answer->delivery_transcript ?: $answer->answer_text)))
                <div class="row g-3 align-items-start mb-2">
                    <div class="col-lg-7">
                        <video id="ownerReviewVideo{{ $video->id }}" controls preload="metadata" class="w-100 rounded" style="max-height:420px;background:#000;" aria-label="Recording for question {{ $index + 1 }}"><source src="{{ route('interview.human-review.video', $video) }}" type="{{ $video->mime_type }}"></video>
                    </div>
                    <div class="col-lg-5">
                        <section class="rounded p-3 h-100" aria-label="Saved answer transcript" style="border:1px solid var(--bd);background:var(--sf);">
                            <h4 class="h6 fw-bold mb-2">{{ trim((string) $answer->delivery_transcript) !== '' ? 'Answer transcript' : 'Saved answer text' }}</h4>
                            <div style="max-height:380px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;">{{ $reviewTranscript !== '' ? $reviewTranscript : 'No transcript is available for this answer.' }}</div>
                        </section>
                    </div>
                </div>
                <form method="POST" action="{{ route('interview.human-review.video.delete', $video) }}" onsubmit="return confirm('Delete this video and all reviewer feedback linked to it?')">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger btn-sm">Delete video and feedback</button></form>
                @forelse($video->feedback as $feedback)
                    <div class="border rounded p-3 mt-3" style="border-color:var(--bd)!important;">
                        <strong>{{ $feedback->reviewer?->name ?? 'Former reviewer' }}</strong> · {{ $feedback->submitted_at?->format('M j, Y g:i A') }}<br>
                        <span>Clarity {{ $feedback->clarity_score }}/100 · Relevance {{ $feedback->relevance_score }}/100 · Professionalism {{ $feedback->professionalism_score }}/100 @if($feedback->star_score !== null) · STAR {{ $feedback->star_score }}/100 @endif</span>
                        @if($feedback->overall_comment)<p class="mt-2 mb-1">{{ $feedback->overall_comment }}</p>@endif
                        @foreach($feedback->timecodes as $cue)
                            <div><button type="button" class="btn btn-link btn-sm px-0" onclick="const v=document.getElementById('ownerReviewVideo{{ $video->id }}');v.currentTime={{ $cue->at_seconds }};v.play();">{{ gmdate('i:s', $cue->at_seconds) }}</button> {{ $cue->comment }}</div>
                        @endforeach
                    </div>
                @empty
                    <p class="small mt-2 mb-0" style="color:var(--tx3);">No reviewer feedback yet.</p>
                @endforelse
            @elseif(!$answer->is_skipped)
                <form method="POST" action="{{ route('interview.human-review.video.upload', [$session, $answer->question_id]) }}" enctype="multipart/form-data" class="row g-2 align-items-end">
                    @csrf
                    <input type="hidden" name="answer_id" value="{{ $answer->id }}">
                    <div class="col-md-8"><label class="form-label">Video file (WebM, MP4, or MOV, up to 50 MB)</label><input type="file" name="video" accept="video/webm,video/mp4,video/quicktime" class="form-control" required></div>
                    <div class="col-md-4"><button type="submit" class="btn btn-outline-primary w-100">Upload video</button></div>
                </form>
            @else
                <p class="small mb-0" style="color:var(--tx3);">This question was skipped.</p>
            @endif
        </div></section>
    @empty
        <p>No answers are saved for this interview.</p>
    @endforelse
</div>
