import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import vm from 'node:vm';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

function finishHarness(source, replies, { requiresProvider = true, waitMilliseconds = 2000 } = {}) {
    const start = source.indexOf('async function finishInterview()');
    const end = source.indexOf('function finishResponseErrorMessage(', start);
    const statusStart = source.indexOf('async function waitForProviderReviewToFinish()');
    const statusEnd = source.indexOf('async function completeFinishReviewLoading(', statusStart);
    assert.ok(start >= 0 && end > start && statusStart >= 0 && statusEnd > statusStart,
        'finish and provider status handlers must exist');
    const calls = { requests: [], waits: [], completed: [], redirected: [], draftsCleared: 0, audioCacheCleared: 0, notices: [], readiness: [], progress: [] };
    const nodes = new Map();
    let now = 1000;
    const node = (id) => {
        if (!nodes.has(id)) nodes.set(id, {
            action: '/interview/finish', value: '', textContent: '', innerHTML: '', hidden: false,
            style: {}, classList: { add() {}, remove() {} }, setAttribute() {}, focus() {},
        });
        return nodes.get(id);
    };
    const context = {
        console: { error() {} },
        Date: { now: () => now },
        FormData: class { constructor(form) { this.form = form; } },
        feedbackSubmissionInFlight: false,
        interviewTerminated: false,
        timerSeconds: 60,
        finishRequiresProviderReview: requiresProvider,
        finishReviewRequestTimeoutMs: 195000,
        finishReviewProcessingRetryWindowMs: 180000,
        finishReviewStatusUrl: '/session/7/review/status',
        finishReviewRecoveryUrl: '',
        document: { getElementById: node },
        window: {
            SpeakReadyInterviewSetupDraft: { clear() { calls.draftsCleared++; } },
            requestAnimationFrame(callback) { callback(); },
            location: { replace(url) { calls.redirected.push(url); } },
        },
        cleanupInterviewProcesses() {}, stopQuestionTimer() {}, startFinishReviewProgress() {},
        async clearVoiceAudioCacheForSession() { calls.audioCacheCleared++; },
        async exitAutoInterviewFullscreen() {}, async exitMobileFullscreen() {},
        startFinishReviewChecklist() {}, setFinishTransitionVisible() {}, resetFinishReviewChecklist() {},
        clearFinishReviewProgressTimer() {},
        animateFinishReviewProgress(value) { calls.progress.push(Math.min(99, value)); return Promise.resolve(true); },
        setFinishReviewProgress(value) { calls.progress.push(value); },
        setFinishViewReviewReady(ready) { calls.readiness.push(ready); },
        async managedFetch(url, options) {
            calls.requests.push({ url, options });
            const reply = replies[Math.min(calls.requests.length - 1, replies.length - 1)];
            if (reply instanceof Error) throw reply;
            return { ok: reply.status >= 200 && reply.status < 300, ...reply };
        },
        async parseResponsePayload(response) { return { data: response.data || {} }; },
        async waitForFeedbackRetry(delay, attempt) {
            calls.waits.push({ delay, attempt, cleared: calls.draftsCleared, completed: calls.completed.length,
                message: node('finishTransitionMessage').textContent });
            now += waitMilliseconds;
        },
        async completeFinishReviewLoading(url) { calls.completed.push(url); },
        finishResponseErrorMessage() { return 'The feedback service returned an incomplete response.'; },
        showSessionNotice(message) { calls.notices.push(message); },
    };
    vm.createContext(context);
    vm.runInContext(source.slice(statusStart, statusEnd) + '\n' + source.slice(start, end), context);
    return { context, calls, nodes };
}

for (const layout of ['desktop', 'mobile']) {
    const source = readFileSync(join(root, `resources/views/${layout}/interview/session.blade.php`), 'utf8');

    test(`${layout} keeps View Feedback disabled until progress reaches 100%`, () => {
        const start = source.indexOf('function setFinishReviewProgress(');
        const end = source.indexOf('function resetFinishReviewLoading()', start);
        assert.ok(start >= 0 && end > start);
        const label = { textContent: '' };
        const button = {
            hidden: true, disabled: true, attributes: new Map(),
            setAttribute(name, value) { this.attributes.set(name, value); },
            classList: { toggle() {}, remove() {} },
            querySelector() { return label; },
        };
        const track = { attributes: new Map(), classList: { toggle() {} },
            setAttribute(name, value) { this.attributes.set(name, value); } };
        const bar = { style: { width: '' } };
        const percent = { textContent: '' };
        const caption = { textContent: '' };
        const context = {
            finishReviewProgressValue: 0, finishReviewRedirectUrl: '',
            document: {
                getElementById(id) {
                    return { finishReviewProgressBar: bar, finishReviewProgressPercent: percent,
                        finishReviewProgressCaption: caption,
                        finishViewReviewButton: button }[id] || null;
                },
                querySelector() { return track; },
            },
        };
        vm.createContext(context);
        vm.runInContext(source.slice(start, end), context);

        context.setFinishReviewProgress(99);
        context.setFinishViewReviewReady(true, '/session/7/review');
        assert.equal(percent.textContent, '99%');
        assert.equal(caption.textContent, 'Estimated progress');
        assert.equal(button.hidden, true);
        assert.equal(button.disabled, true);
        assert.equal(button.attributes.get('aria-disabled'), 'true');
        assert.equal(context.finishReviewRedirectUrl, '');

        context.setFinishReviewProgress(100);
        context.setFinishViewReviewReady(true, '/session/7/review');
        assert.equal(percent.textContent, '100%');
        assert.equal(caption.textContent, 'Review verified');
        assert.equal(button.hidden, false);
        assert.equal(button.disabled, false);
        assert.equal(button.attributes.get('aria-disabled'), 'false');
        assert.equal(context.finishReviewRedirectUrl, '/session/7/review');
    });

    test(`${layout} counts verified progress up one percent at a time and stops on reset`, async () => {
        const start = source.indexOf('let finishReviewChecklistTimers = [];');
        const end = source.indexOf('function finishReviewResponseModeLabel()', start);
        assert.ok(start >= 0 && end > start);

        const timers = new Map();
        const shown = [];
        let nextTimerId = 1;
        let percentText = '';
        const percent = {
            get textContent() { return percentText; },
            set textContent(value) { percentText = value; shown.push(value); },
        };
        const label = { textContent: '' };
        const button = {
            hidden: true, disabled: true, attributes: new Map(),
            setAttribute(name, value) { this.attributes.set(name, value); },
            classList: { toggle() {}, remove() {} },
            querySelector() { return label; },
        };
        const track = {
            setAttribute() {}, classList: { toggle() {} },
        };
        const nodes = {
            finishReviewProgressBar: { style: {} },
            finishReviewProgressPercent: percent,
            finishReviewProgressCaption: { textContent: '' },
            finishViewReviewButton: button,
            finishTransitionTitle: { innerHTML: '' },
            finishTransitionMessage: { textContent: '' },
        };
        const context = {
            document: {
                getElementById(id) { return nodes[id] || null; },
                querySelector() { return track; },
                querySelectorAll() { return []; },
            },
            window: {
                setInterval(callback, delay) { const id = nextTimerId++; timers.set(id, { callback, delay }); return id; },
                clearInterval(id) { timers.delete(id); },
            },
        };
        const tick = async (delay = 30) => {
            for (const timer of [...timers.values()]) {
                if (timer.delay === delay) timer.callback();
            }
            await Promise.resolve();
        };
        const drain = async () => {
            for (let i = 0; i < 120 && [...timers.values()].some(timer => timer.delay === 30); i++) await tick();
            assert.equal([...timers.values()].filter(timer => timer.delay === 30).length, 0,
                'the count-up interval must stop when it reaches its target');
        };

        vm.createContext(context);
        vm.runInContext(source.slice(start, end), context);
        context.startFinishReviewProgress();
        const firstShown = shown.length;
        for (let i = 0; i < 10; i++) {
            await tick(1000);
            await drain();
        }
        assert.deepEqual(shown.slice(firstShown),
            Array.from({ length: 10 }, (_, index) => `${index + 1}%`),
            'estimated progress must count upward while no provider update arrives');

        const secondTarget = context.animateFinishReviewProgress(20);
        await drain();
        await secondTarget;
        assert.deepEqual(shown.slice(firstShown),
            Array.from({ length: 20 }, (_, index) => `${index + 1}%`));
        assert.equal(percent.textContent, '20%');

        context.setFinishViewReviewReady(true, '/session/7/review');
        assert.equal(button.hidden, true);
        assert.equal(button.disabled, true);

        for (let i = 0; i < 75; i++) {
            await tick(1000);
            await drain();
        }
        await tick(1000);
        assert.equal(percent.textContent, '95%', 'the estimate must stop short of completion');
        assert.equal(button.hidden, true);

        const unreadyTarget = context.animateFinishReviewProgress(100);
        await drain();
        await unreadyTarget;
        assert.equal(percent.textContent, '99%', 'progress cannot claim readiness before the provider review is ready');
        assert.equal(button.hidden, true);

        context.setFinishReviewProgress(100);
        context.setFinishViewReviewReady(true, '/session/7/review');
        assert.equal(button.hidden, false);
        assert.equal(button.disabled, false);

        context.resetFinishReviewLoading();
        const cancelledTarget = context.animateFinishReviewProgress(40);
        assert.equal(typeof cancelledTarget.then, 'function');
        await tick();
        context.resetFinishReviewLoading();
        assert.equal(percent.textContent, '0%');
        assert.equal(timers.size, 0, 'reset must cancel the old animation');
        assert.equal(await cancelledTarget, false,
            'reset must settle anyone waiting for the old animation');
    });

    test(`${layout} requires server-confirmed question reviews before completing analysis`, async () => {
        assert.match(source, /const finishRequiresProviderReview = @json\(! \$sessionRecord->game_level_id\);/);
        const { context, calls } = finishHarness(source, [
            { status: 200, data: { redirect_url: '/session/7/review', review_ready: true } },
        ]);
        assert.equal(await context.finishInterview(), true);
        assert.deepEqual(calls.completed, ['/session/7/review']);
        assert.equal(calls.draftsCleared, 1);
        assert.equal(calls.audioCacheCleared, 1);
        assert.equal(calls.requests[0].options.timeoutMs, 195000);
        assert.equal(calls.notices.length, 0);
    });

    for (const reviewReady of [undefined, false, 'true', 1]) {
        test(`${layout} cannot mark a report ready for review_ready=${String(reviewReady)}`, async () => {
            const { context, calls, nodes } = finishHarness(source, [
                { status: 200, data: { redirect_url: '/session/7/review', review_ready: reviewReady } },
            ]);
            assert.equal(await context.finishInterview(), false);
            assert.deepEqual(calls.completed, []);
            assert.equal(calls.draftsCleared, 0, 'keep the draft until every question has ready feedback');
            assert.equal(calls.audioCacheCleared, 0);
            assert.equal(context.feedbackSubmissionInFlight, false);
            assert.deepEqual(calls.readiness, [false]);
            assert.match(calls.notices[0], /answers are saved.*every question/);
            assert.equal(nodes.get('finishRetryButton').style.display, 'inline-flex');
        });
    }

    test(`${layout} waits for verified provider status before completing a pending review`, async () => {
        const { context, calls } = finishHarness(source, [
            { status: 202, data: { redirect_url: '/session/7/review', review_ready: false, retry_after_ms: 1500 } },
            { status: 200, data: { status: 'processing', review_ready: false, progress_percent: 45 } },
            { status: 200, data: { status: 'verified', review_ready: true, progress_percent: 100 } },
        ]);
        assert.equal(await context.finishInterview(), true);
        assert.equal(calls.requests.length, 3);
        assert.equal(calls.requests[1].url, '/session/7/review/status');
        assert.equal(calls.requests[1].options.method, 'GET');
        assert.equal(calls.waits.length, 1);
        assert.equal(calls.waits[0].completed, 0);
        assert.deepEqual(calls.progress, [45, 99]);
        assert.deepEqual(calls.completed, ['/session/7/review']);
        assert.deepEqual(calls.redirected, []);
        assert.equal(calls.draftsCleared, 1);
        assert.equal(calls.audioCacheCleared, 1);
    });

    test(`${layout} keeps View Feedback unavailable when the provider status fails`, async () => {
        const { context, calls, nodes } = finishHarness(source, [
            { status: 202, data: { redirect_url: '/session/7/review', review_ready: false } },
            { status: 200, data: { status: 'failed', review_ready: false, progress_percent: 70,
                message: 'AI providers could not complete the review.' } },
        ]);
        assert.equal(await context.finishInterview(), false);
        assert.deepEqual(calls.completed, []);
        assert.deepEqual(calls.redirected, []);
        assert.deepEqual(calls.readiness, [false]);
        assert.deepEqual(calls.progress, [70]);
        assert.equal(nodes.get('finishRetryButton').textContent, 'Open AI review status');
        assert.equal(nodes.get('finishBackButton').style.display, 'none');
    });

    test(`${layout} bounds pending retries when no report destination is supplied`, async () => {
        const { context, calls } = finishHarness(source, [
            { status: 202, data: { review_ready: false } },
        ], { waitMilliseconds: 181000 });
        assert.equal(await context.finishInterview(), false);
        assert.equal(calls.requests.length, 2);
        assert.equal(calls.waits.length, 1);
        assert.deepEqual(calls.completed, []);
        assert.deepEqual(calls.redirected, []);
        assert.equal(calls.draftsCleared, 0);
        assert.equal(calls.audioCacheCleared, 0);
        assert.match(calls.notices[0], /still processing/);
    });

    test(`${layout} keeps the separate game result protocol compatible`, async () => {
        const { context, calls } = finishHarness(source, [
            { status: 200, data: { redirect_url: '/game/result/7' } },
        ], { requiresProvider: false });
        assert.equal(await context.finishInterview(), true);
        assert.deepEqual(calls.completed, ['/game/result/7']);
    });

    test(`${layout} preserves answers and draft when the provider request times out`, async () => {
        const error = new Error('Request timed out');
        error.name = 'AbortError';
        const { context, calls } = finishHarness(source, [error]);
        assert.equal(await context.finishInterview(), false);
        assert.deepEqual(calls.completed, []);
        assert.equal(calls.draftsCleared, 0);
        assert.match(calls.notices[0], /answers are saved/);
    });
}
