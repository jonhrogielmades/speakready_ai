import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

function runHandoff(layout, { serverPrompt, serverAnswerId, requestAnswerId = '42' }) {
    const source = readFileSync(join(root, `resources/views/${layout}/user/coach.blade.php`), 'utf8');
    const start = source.indexOf('function readCoachReviewPromptHandoff() {');
    const end = source.indexOf('async function sendMsg(', start);
    assert.ok(start >= 0 && end > start, `${layout} coach handoff functions are present`);
    const handoff = source.slice(start, end)
        .replace("@json($coachReviewHandoffPrompt ?? '')", JSON.stringify(serverPrompt))
        .replace('@json($coachReviewHandoffAnswerId ?? null)', JSON.stringify(serverAnswerId));

    const staleKey = 'speakready.aiCoach.reviewPrompt';
    const storage = new Map([[staleKey, JSON.stringify({ prompt: 'stale prompt', reviewAnswerId: 99 })]]);
    const sent = [];
    const input = { value: '' };
    const window = {
        location: { href: `https://speakready.test/coach?review_intent=possible_answer&review_answer_id=${requestAnswerId}` },
        history: { replaceState(_state, _title, url) { window.location.href = url; } },
        sessionStorage: {
            getItem(key) { return storage.get(key) ?? null; },
            removeItem(key) { storage.delete(key); },
        },
        setTimeout(callback) { callback(); },
    };
    const document = {
        title: 'AI Coach',
        getElementById(id) { return id === 'chatMsg' ? input : null; },
    };
    runInNewContext(`
        let coachReviewAnswerIdHandoff = null;
        let coachReviewPromptHandoffPending = false;
        let coachSending = false;
        function resetCoachVoiceTranscript() {}
        function resizeCoachTextarea() {}
        function showCoachFeedback() {}
        function sendMsg() { sent.push({ prompt: document.getElementById('chatMsg').value, answerId: coachReviewAnswerIdHandoff }); }
        ${handoff}
        sendCoachReviewPromptHandoff();
    `, { window, document, URL, sent });

    return { sent, storage, url: new URL(window.location.href) };
}

for (const layout of ['desktop', 'mobile']) {
    test(`${layout} coach auto-sends the complete question and answer prompt for the matching saved answer`, () => {
        const question = `Describe your customer's <support handoff> issue? ${'What happened next? '.repeat(600)}`;
        const answer = `I mapped the handoff. ${'I recorded the missed approval. '.repeat(600)}I confirmed the final result.`;
        const prompt = `Interview question:\n${question}\n\nMy saved answer:\n${answer}\n\nPlease write a possible answer to this exact interview question, or rewrite my saved answer into clearer interview-ready sentences. Use only facts in my saved answer, and mark missing details for verification. Include usable answer sentences in your reply.`;
        assert.ok(prompt.length > 30000);
        const result = runHandoff(layout, { serverPrompt: prompt, serverAnswerId: 42 });

        assert.equal(result.sent.length, 1);
        assert.equal(result.sent[0].prompt, prompt);
        assert.equal(result.sent[0].answerId, '42');
        assert.equal(result.storage.has('speakready.aiCoach.reviewPrompt'), false);
        assert.equal(result.url.searchParams.has('review_intent'), false);
        assert.equal(result.url.searchParams.has('review_answer_id'), false);
        assert.equal(result.url.searchParams.has('review_prompt'), false);
    });

    test(`${layout} coach does not send another answer when the server handoff is unavailable`, () => {
        const result = runHandoff(layout, { serverPrompt: '', serverAnswerId: null });

        assert.deepEqual(result.sent, []);
        assert.equal(result.storage.has('speakready.aiCoach.reviewPrompt'), false);
        assert.equal(result.url.searchParams.has('review_answer_id'), false);
    });
}
