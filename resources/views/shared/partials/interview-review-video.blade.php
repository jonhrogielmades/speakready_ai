<div id="reviewVideoPanel" class="rounded p-3 my-3" style="border:1px solid var(--bd);background:var(--sf);color:var(--tx);" data-upload-prefix="{{ url('/interview/sessions/'.$sessionRecord->id.'/questions') }}" data-csrf-token="{{ csrf_token() }}">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
        <div><strong>Optional review video</strong><div class="small" style="color:var(--tx2);">Record this answer for an invited peer or instructor. Video is private until you invite a reviewer.</div></div>
        <div class="d-flex gap-2">
            <button type="button" id="reviewVideoToggle" class="btn btn-outline-primary btn-sm" onclick="window.reviewVideoCapture.toggleForQuestion(questions[currentQIdx].id)">Start video</button>
            <button type="button" id="reviewVideoDiscard" class="btn btn-outline-danger btn-sm" onclick="window.reviewVideoCapture.discardForQuestion(questions[currentQIdx].id)" hidden>Discard</button>
        </div>
    </div>
    <video id="reviewVideoPreview" muted autoplay playsinline hidden style="width:100%;max-height:220px;object-fit:contain;background:#000;border-radius:8px;margin-top:10px;"></video>
    <div id="reviewVideoStatus" class="small mt-2" role="status" aria-live="polite" style="color:var(--tx2);">Video is off.</div>
    <div id="reviewVideoRecovery" class="alert alert-warning mt-2 mb-0" hidden>
        <div id="reviewVideoRecoveryText" class="small mb-2">A review video did not upload.</div>
        <div class="d-flex gap-2 flex-wrap">
            <button type="button" id="reviewVideoRetry" class="btn btn-outline-primary btn-sm">Retry upload</button>
            <button type="button" id="reviewVideoDownload" class="btn btn-outline-secondary btn-sm">Download video</button>
            <button type="button" id="reviewVideoContinue" class="btn btn-outline-warning btn-sm">Continue without this video</button>
        </div>
    </div>
</div>
<script src="{{ asset('js/shared/interview-review-video.js?v=1') }}" defer></script>
