import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(new URL('../../public/js/shared/interview-review-video.js', import.meta.url), 'utf8');

function button() {
    let handler;
    return {
        disabled: false,
        addEventListener(event, callback) { if (event === 'click') handler = callback; },
        async click() { await handler?.(); },
    };
}

function setup(statuses = []) {
    const elements = {
        '#reviewVideoToggle': { disabled: false, textContent: '' },
        '#reviewVideoDiscard': { hidden: true },
        '#reviewVideoPreview': {
            hidden: true, controls: false, muted: true, srcObject: null,
            pause() {}, removeAttribute(name) { if (name === 'src') this.src = ''; },
        },
        '#reviewVideoStatus': { textContent: '' },
        '#reviewVideoRecovery': { hidden: true },
        '#reviewVideoRecoveryText': { textContent: '' },
        '#reviewVideoRetry': button(),
        '#reviewVideoDownload': button(),
        '#reviewVideoContinue': button(),
    };
    const panel = {
        dataset: { uploadPrefix: '/interview/sessions/5/questions', csrfToken: 'test-token' },
        querySelector(selector) { return elements[selector]; },
    };
    let mediaCalls = 0;
    let stoppedTracks = 0;
    let downloads = 0;
    const fetches = [];
    class Recorder {
        static isTypeSupported(type) { return type.startsWith('video/webm'); }
        constructor(stream, options) { this.stream = stream; this.mimeType = options.mimeType; this.state = 'inactive'; }
        start() { this.state = 'recording'; }
        stop() {
            this.state = 'inactive';
            this.ondataavailable?.({ data: new Blob([new Uint8Array(200)], { type: this.mimeType }) });
            this.onstop?.();
        }
    }
    const browser = { MediaRecorder: Recorder, addEventListener() {} };
    const context = {
        window: browser, MediaRecorder: Recorder, Blob, FormData, Date, setTimeout, clearTimeout,
        navigator: { mediaDevices: { async getUserMedia() {
            mediaCalls += 1;
            return { getTracks: () => [{ stop() { stoppedTracks += 1; } }] };
        } } },
        document: {
            getElementById(id) { return id === 'reviewVideoPanel' ? panel : null; },
            createElement() { return { click() { downloads += 1; }, remove() {} }; },
            body: { appendChild() {} },
        },
        URL: { createObjectURL: () => 'blob:test', revokeObjectURL() {} },
        fetch: async (url, options) => {
            fetches.push({ url, options });
            const status = statuses.shift() || 200;
            return { ok: status >= 200 && status < 300, status };
        },
    };
    vm.runInNewContext(source, context);
    return { capture: browser.reviewVideoCapture, fetches, elements, get mediaCalls() { return mediaCalls; }, get stoppedTracks() { return stoppedTracks; }, get downloads() { return downloads; } };
}

test('review video capture requires explicit start and uploads only after answer save hook', async () => {
    const app = setup();
    assert.equal(app.mediaCalls, 0);
    await app.capture.toggleForQuestion(7);
    assert.equal(app.mediaCalls, 1);
    assert.match(app.elements['#reviewVideoStatus'].textContent, /Recording this answer/);
    await app.capture.stopForSubmit(7, false);
    assert.equal(app.stoppedTracks, 1);
    assert.equal(app.fetches.length, 0);
    assert.equal(await app.capture.uploadForQuestion(7), true);
    assert.equal(app.fetches[0].url, '/interview/sessions/5/questions/7/review-video');
    assert.equal(app.fetches[0].options.body.get('_token'), 'test-token');
    assert.match(app.elements['#reviewVideoStatus'].textContent, /saved privately/);
});

test('skipping an answer discards its optional video', async () => {
    const app = setup();
    await app.capture.toggleForQuestion(7);
    await app.capture.stopForSubmit(7, true);
    assert.equal(await app.capture.uploadForQuestion(7), true);
    assert.equal(app.fetches.length, 0);
});

test('a 409 does not discard the video and recovery can retry', async () => {
    const app = setup([409, 200]);
    await app.capture.toggleForQuestion(7);
    await app.capture.stopForSubmit(7, false);
    assert.equal(await app.capture.uploadForQuestion(7), false);
    assert.equal(app.elements['#reviewVideoRecovery'].hidden, false);
    await app.elements['#reviewVideoDownload'].click();
    assert.equal(app.downloads, 1);
    const waiting = app.capture.waitForRecovery();
    await app.elements['#reviewVideoRetry'].click();
    await waiting;
    assert.equal(app.fetches.length, 2);
    assert.equal(app.elements['#reviewVideoRecovery'].hidden, true);
});
