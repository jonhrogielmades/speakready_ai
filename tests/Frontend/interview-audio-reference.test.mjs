import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import vm from 'node:vm';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

function functionSource(source, name) {
    let start = source.indexOf(`function ${name}(`);
    assert.ok(start >= 0, `${name} is missing`);
    if (source.slice(start - 6, start) === 'async ') start -= 6;
    const signatureEnd = source.indexOf(') {', start);
    let depth = 0;
    for (let index = signatureEnd + 2; index < source.length; index++) {
        if (source[index] === '{') depth++;
        if (source[index] === '}' && --depth === 0) return source.slice(start, index + 1);
    }
    assert.fail(`${name} has no closing brace`);
}

for (const layout of ['desktop', 'mobile']) {
    const source = readFileSync(join(root, `resources/views/${layout}/interview/session.blade.php`), 'utf8');

    function harness(referenceAge = 0) {
        const blob = new Blob([new Uint8Array(256)], { type: 'audio/webm' });
        const recording = {
            blob, filename: 'answer.webm', mimeType: 'audio/webm', durationSeconds: 8,
            recordingReference: 'temporary-reference', recordingReferenceCreatedAt: Date.now() - referenceAge,
            transcriptionProof: 'proof',
        };
        const calls = { requests: [], persisted: [] };
        const context = {
            Blob, FormData, Date,
            currentQIdx: 0,
            isVoiceTranscriptionMode: () => true,
            submittableVoiceSessionRecording: () => recording,
            voiceSessionKeyFor: () => 'question:7',
            voiceSessionFilename: () => 'answer.webm',
            async persistVoiceSessionRecording(key, value) { calls.persisted.push([key, value.recordingReference]); },
            async postFormJsonWithRetry(url, formData) {
                calls.requests.push({ url, formData: [...formData.entries()] });
                if (calls.requests.length === 1) {
                    const error = new Error('Expired reference');
                    error.status = 422;
                    error.payload = { error_code: 'recording_reference_invalid' };
                    throw error;
                }
                return { success: true };
            },
        };
        vm.createContext(context);
        vm.runInContext([
            functionSource(source, 'appendVoiceSessionRecordingUpload'),
            functionSource(source, 'postAnswerWithRecordingFallback'),
        ].join('\n'), context);
        return { context, recording, calls };
    }

    test(`${layout} uses a fresh server reference and falls back once to cached audio`, async () => {
        const { context, recording, calls } = harness();
        const formData = new FormData();
        assert.equal(context.appendVoiceSessionRecordingUpload(formData), true);
        assert.equal(formData.has('voice_recording_reference'), true);
        assert.equal(formData.has('voice_audio'), false);
        assert.deepEqual(await context.postAnswerWithRecordingFallback('/answer', formData), { success: true });
        assert.equal(calls.requests.length, 2);
        assert.equal(calls.requests[1].formData.some(([key]) => key === 'voice_audio'), true);
        assert.equal(formData.has('voice_recording_reference'), false);
        assert.equal(recording.recordingReference, '');
        assert.deepEqual(calls.persisted, [['question:7', '']]);
    });

    test(`${layout} uploads the blob directly when a reference is stale`, () => {
        const { context } = harness(26 * 60 * 1000);
        const formData = new FormData();
        assert.equal(context.appendVoiceSessionRecordingUpload(formData), true);
        assert.equal(formData.has('voice_audio'), true);
        assert.equal(formData.has('voice_recording_reference'), false);
    });
}
