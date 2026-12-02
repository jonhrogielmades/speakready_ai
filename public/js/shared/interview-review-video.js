/* Optional, explicit video capture for authenticated peer and instructor review. */
(() => {
    const panel = document.getElementById('reviewVideoPanel');
    if (!panel) return;

    const toggle = panel.querySelector('#reviewVideoToggle');
    const discard = panel.querySelector('#reviewVideoDiscard');
    const preview = panel.querySelector('#reviewVideoPreview');
    const status = panel.querySelector('#reviewVideoStatus');
    const recovery = panel.querySelector('#reviewVideoRecovery');
    const recoveryText = panel.querySelector('#reviewVideoRecoveryText');
    const retryButton = panel.querySelector('#reviewVideoRetry');
    const downloadButton = panel.querySelector('#reviewVideoDownload');
    const continueButton = panel.querySelector('#reviewVideoContinue');
    const recordings = new Map();
    const savedQuestions = new Set();
    const failedUploads = new Set();
    let active = null;
    let starting = null;
    let recoveryResolver = null;
    let displayedQuestionKey = '';

    const keyFor = questionId => String(questionId ?? '');
    const mimeType = () => {
        if (!window.MediaRecorder?.isTypeSupported) return '';
        return [
            'video/webm;codecs=vp8,opus',
            'video/webm',
            'video/mp4',
        ].find(type => MediaRecorder.isTypeSupported(type)) || '';
    };
    const stopStream = stream => stream?.getTracks().forEach(track => track.stop());
    const message = value => { status.textContent = value; };

    function renderRecovery() {
        const key = failedUploads.values().next().value;
        recovery.hidden = !key;
        if (key) recoveryText.textContent = `Review video for question ${key} did not upload. Retry or download it before leaving this interview.`;
        if (!key && recoveryResolver) {
            const resolve = recoveryResolver;
            recoveryResolver = null;
            resolve();
        }
    }

    function refreshForQuestion(questionId) {
        const key = keyFor(questionId);
        displayedQuestionKey = key;
        const current = recordings.get(key);
        const recording = active?.key === key && active.recorder.state === 'recording';
        toggle.disabled = savedQuestions.has(key) || Boolean(starting) || Boolean(active && active.key !== key);
        toggle.textContent = recording ? 'Stop video' : 'Start video';
        discard.hidden = !current && !recording;
        if (recording) {
            preview.srcObject = active.stream;
            preview.hidden = false;
            message('Recording this answer. Stop before submitting.');
        } else if (current) {
            preview.srcObject = null;
            preview.src = current.url;
            preview.controls = true;
            preview.muted = true;
            preview.hidden = false;
            message('Video ready. It will upload after your answer is saved.');
        } else {
            preview.pause();
            preview.srcObject = null;
            preview.removeAttribute('src');
            preview.controls = false;
            preview.hidden = true;
            message(savedQuestions.has(key) ? 'Review video saved privately.' : 'Video is off. Recording starts only when you press Start video.');
        }
    }

    async function start(questionId) {
        const key = keyFor(questionId);
        if (!key || active || recordings.has(key) || savedQuestions.has(key)) return;
        if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            message('This browser does not support video recording. You can upload a video after the interview.');
            return;
        }

        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 }, frameRate: { ideal: 15 } },
                audio: true,
            });
            const type = mimeType();
            const recorder = new MediaRecorder(stream, type
                ? { mimeType: type, videoBitsPerSecond: 600000, audioBitsPerSecond: 64000 }
                : { videoBitsPerSecond: 600000, audioBitsPerSecond: 64000 });
            const chunks = [];
            recorder.ondataavailable = event => { if (event.data?.size) chunks.push(event.data); };
            active = { key, recorder, stream, chunks, startedAt: Date.now() };
            recorder.start(1000);
            refreshForQuestion(questionId);
        } catch (error) {
            stopStream(stream);
            active = null;
            message(error?.name === 'NotAllowedError'
                ? 'Camera and microphone permission is required to record a review video.'
                : 'Video recording could not start. You can upload a video after the interview.');
        }
    }

    async function stop() {
        if (!active) return;
        const capture = active;
        if (capture.recorder.state === 'inactive') return;
        await new Promise(resolve => {
            let settled = false;
            const finish = () => { if (!settled) { settled = true; resolve(); } };
            const timeout = setTimeout(finish, 8000);
            capture.recorder.onstop = () => { clearTimeout(timeout); finish(); };
            try { capture.recorder.stop(); } catch (_) { clearTimeout(timeout); finish(); }
        });
        stopStream(capture.stream);
        active = null;
        const blob = new Blob(capture.chunks, { type: capture.recorder.mimeType || 'video/webm' });
        if (blob.size < 128 || blob.size > 50 * 1024 * 1024) {
            refreshForQuestion(capture.key);
            message('Video is empty or exceeds 50 MB. Record a shorter answer.');
            return;
        }
        recordings.set(capture.key, {
            blob,
            url: URL.createObjectURL(blob),
            durationSeconds: Math.max(1, Math.ceil((Date.now() - capture.startedAt) / 1000)),
            recordedAt: new Date(capture.startedAt).toISOString(),
        });
        refreshForQuestion(capture.key);
    }

    async function toggleForQuestion(questionId) {
        if (active?.key === keyFor(questionId)) await stop();
        else {
            starting = start(questionId);
            try { await starting; } finally {
                starting = null;
                toggle.disabled = false;
            }
        }
    }

    function discardForQuestion(questionId) {
        const key = keyFor(questionId);
        if (active?.key === key) {
            active.recorder.onstop = null;
            if (active.recorder.state !== 'inactive') active.recorder.stop();
            stopStream(active.stream);
            active = null;
        }
        const previous = recordings.get(key);
        if (previous) URL.revokeObjectURL(previous.url);
        recordings.delete(key);
        failedUploads.delete(key);
        renderRecovery();
        refreshForQuestion(displayedQuestionKey || key);
    }

    async function stopForSubmit(questionId, skipped = false) {
        if (starting) await starting;
        if (active?.key === keyFor(questionId)) await stop();
        if (skipped) discardForQuestion(questionId);
    }

    async function uploadForQuestion(questionId) {
        const key = keyFor(questionId);
        const current = recordings.get(key);
        if (!current) return true;

        const type = current.blob.type.startsWith('video/mp4') ? 'video/mp4' : 'video/webm';
        const extension = type === 'video/mp4' ? 'mp4' : 'webm';
        const form = new FormData();
        form.append('_token', panel.dataset.csrfToken);
        form.append('video', current.blob, `review-answer-${key}.${extension}`);
        form.append('duration_seconds', String(current.durationSeconds));
        form.append('recorded_at', current.recordedAt);
        message('Uploading review video privately...');
        try {
            const response = await fetch(`${panel.dataset.uploadPrefix}/${encodeURIComponent(key)}/review-video`, {
                method: 'POST', body: form, credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) throw new Error('Upload failed');
            URL.revokeObjectURL(current.url);
            recordings.delete(key);
            failedUploads.delete(key);
            savedQuestions.add(key);
            renderRecovery();
            refreshForQuestion(displayedQuestionKey || key);
            return true;
        } catch (_) {
            failedUploads.add(key);
            renderRecovery();
            message('Your answer is saved. Choose how to handle the review video below.');
            return false;
        }
    }

    function waitForRecovery() {
        if (failedUploads.size === 0) return Promise.resolve();
        renderRecovery();
        return new Promise(resolve => { recoveryResolver = resolve; });
    }

    retryButton?.addEventListener('click', async () => {
        const key = failedUploads.values().next().value;
        if (!key) return;
        retryButton.disabled = true;
        try { await uploadForQuestion(key); } finally { retryButton.disabled = false; }
    });
    downloadButton?.addEventListener('click', () => {
        const key = failedUploads.values().next().value;
        const current = recordings.get(key);
        if (!current) return;
        const extension = current.blob.type.startsWith('video/mp4') ? 'mp4' : 'webm';
        const link = document.createElement('a');
        link.href = current.url;
        link.download = `review-answer-${key}.${extension}`;
        document.body.appendChild(link);
        link.click();
        link.remove();
    });
    continueButton?.addEventListener('click', () => {
        const key = failedUploads.values().next().value;
        if (key) discardForQuestion(key);
    });

    window.reviewVideoCapture = {
        toggleForQuestion, discardForQuestion, stopForSubmit, uploadForQuestion, refreshForQuestion, waitForRecovery,
    };
    window.addEventListener('pagehide', () => {
        stopStream(active?.stream);
        recordings.forEach(recording => URL.revokeObjectURL(recording.url));
    });
})();
