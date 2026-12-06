import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const source = readFileSync(join(root, 'public/js/detailed-review-status.js'), 'utf8');

function eventTarget(extra = {}) {
    const handlers = new Map();
    return Object.assign({
        addEventListener(event, handler) {
            const callbacks = handlers.get(event) || [];
            callbacks.push(handler);
            handlers.set(event, callbacks);
        },
        emit(event) { (handlers.get(event) || []).forEach(handler => handler()); },
    }, extra);
}

function harness(options = {}) {
    let now = options.now || 1000000;
    let nextId = 0;
    let reloads = 0;
    const timers = new Map();
    const requests = [];
    const storage = options.storage || new Map();
    const heading = { textContent: '' };
    const detail = { textContent: '' };
    const answerCount = { textContent: '' };
    const answerTrack = { attributes: new Map(), setAttribute(name, value) { this.attributes.set(name, value); } };
    const answerBar = { style: { width: '' } };
    const summaryStage = { textContent: '' };
    const overallPercent = { textContent: '' };
    const overallTrack = { attributes: new Map(), setAttribute(name, value) { this.attributes.set(name, value); } };
    const overallBar = { style: { width: '' } };
    const reload = eventTarget({ hidden: true });
    const retry = eventTarget({ hidden: true });
    const heroLabel = { textContent: '' };
    const heroIcon = { className: '' };
    const hero = {
        className: '',
        querySelector(selector) {
            return selector === '[data-review-hero-label]' ? heroLabel : selector === 'i' ? heroIcon : null;
        },
    };
    const elements = {
        '[data-review-status-title]': heading,
        '[data-review-status-message]': detail,
        '[data-review-reload]': reload,
        '[data-review-retry]': retry,
        '[data-review-answer-count]': answerCount,
        '[data-review-answer-track]': answerTrack,
        '[data-review-answer-bar]': answerBar,
        '[data-review-summary-stage]': summaryStage,
        '[data-review-progress-percent]': overallPercent,
        '[data-review-overall-track]': overallTrack,
        '[data-review-overall-bar]': overallBar,
    };
    const panel = {
        hidden: false,
        dataset: {
            reviewStatus: options.status || 'processing',
            reviewStatusUrl: options.url || '/session/42/review/status',
            summaryPreviewReady: options.summaryPreviewReady ? 'true' : 'false',
        },
        setAttribute() {},
        querySelector(selector) { return elements[selector] || null; },
    };
    const document = eventTarget({
        hidden: !!options.hidden,
        readyState: 'complete',
        querySelector(selector) {
            if (selector === '[data-detailed-review-status]') return options.noPanel ? null : panel;
            if (selector === '[data-review-hero-state]') return hero;
            return null;
        },
    });
    const window = eventTarget({
        navigator: { onLine: options.online !== false },
        location: {
            href: 'https://speakready.test/session/42/review',
            origin: 'https://speakready.test',
            reload() { reloads += 1; },
        },
        history: {
            state: options.historyState || {},
            replaceState(state) {
                if (options.historyUnavailable) throw new Error('Unavailable');
                this.state = state;
            },
        },
        sessionStorage: {
            getItem(key) {
                if (options.storageUnavailable) throw new Error('Unavailable');
                return storage.get(key) ?? null;
            },
            setItem(key, value) {
                if (options.storageUnavailable) throw new Error('Unavailable');
                storage.set(key, value);
            },
        },
        setTimeout(callback, delay = 0) {
            const id = ++nextId;
            timers.set(id, { callback, at: now + delay });
            return id;
        },
        clearTimeout(id) { timers.delete(id); },
        fetch(url, init) {
            requests.push({ url, init });
            if (options.fetch) return options.fetch(url, init, requests.length);
            const result = options.responses?.[requests.length - 1] ?? { status: 'processing', retry_after_ms: 5000 };
            if (result instanceof Error) return Promise.reject(result);
            return Promise.resolve({ ok: true, json: async () => result });
        },
    });

    runInNewContext(source, { window, document, URL, AbortController, Date: { now: () => now } });

    async function settle() {
        for (let step = 0; step < 12; step += 1) await Promise.resolve();
    }
    async function advance(ms) {
        const target = now + ms;
        let iterations = 0;
        while (true) {
            const entry = [...timers.entries()].sort((a, b) => a[1].at - b[1].at)[0];
            if (!entry || entry[1].at > target) break;
            assert.ok(++iterations < 200, 'Unexpected polling loop');
            now = entry[1].at;
            timers.delete(entry[0]);
            entry[1].callback();
            await settle();
        }
        now = target;
        await settle();
    }
    return { window, document, panel, hero, heroLabel, heroIcon, heading, detail, answerCount, answerTrack, answerBar, summaryStage, overallPercent, overallTrack, overallBar, reload, retry, requests, storage, advance, settle, timers, get reloads() { return reloads; } };
}

test('desktop and mobile show review progress and a CSRF protected retry form for failures', () => {
    const view = readFileSync(join(root, 'resources/views/shared/user/review-content.blade.php'), 'utf8');
    assert.match(view, /@if\(!\$sessionEndedEarly && \(\$providerReviewPending \?\? false\)\)/);
    assert.match(view, /route\('user\.review\.status', \$sessionRecord\)/);
    assert.match(view, /data-detailed-review-status data-review-status-url=/);
    assert.match(view, /data-summary-preview-ready=/);
    assert.match(view, /data-review-progress role="group"/);
    assert.match(view, /data-review-answer-track role="progressbar"/);
    assert.match(view, /data-review-overall-track role="progressbar"/);
    assert.match(view, /data-review-progress-percent/);
    assert.match(view, /data-review-summary-stage/);
    assert.match(view, /data-review-hero-state/);
    assert.match(view, /data-review-hero-label/);
    assert.match(view, /route\('user\.review\.refresh', \$sessionRecord\)/);
    assert.match(view, /<form\b[^>]*data-review-retry[^>]*>[\s\S]*?@csrf[\s\S]*?Retry AI review[\s\S]*?<\/form>/);
    assert.match(view, /role="status" aria-live="polite" aria-atomic="true"/);
    assert.match(view, /detailed-review-status\.js\?v=11/);
    for (const layout of ['desktop', 'mobile']) {
        const wrapper = readFileSync(join(root, `resources/views/${layout}/user/review.blade.php`), 'utf8');
        assert.match(wrapper, /@include\('shared\.user\.review-content'/);
    }
});

test('does nothing when there are no pending provider reviews', async () => {
    const ui = harness({ noPanel: true });
    await ui.advance(180000);
    assert.equal(ui.requests.length, 0);
});

test('failed review offers retry while polling and hides it after automatic recovery', async () => {
    const ui = harness({ responses: [{ status: 'processing' }, { status: 'failed' }, { status: 'pending' }] });
    await ui.advance(0);
    assert.equal(ui.panel.hidden, false);
    assert.equal(ui.retry.hidden, true);
    await ui.advance(2000);
    assert.equal(ui.panel.hidden, false);
    assert.equal(ui.heading.textContent, 'AI provider review is unavailable right now.');
    assert.equal(ui.retry.hidden, false);
    assert.equal(ui.hero.className, 'ai-feedback-state ai-feedback-state-failed');
    assert.equal(ui.heroLabel.textContent, 'Provider unavailable');
    await ui.advance(15000);
    assert.equal(ui.requests.length, 3);
    assert.equal(ui.heading.textContent, 'AI provider analysis is in progress.');
    assert.equal(ui.retry.hidden, true);
    assert.equal(ui.hero.className, 'ai-feedback-state ai-feedback-state-pending');
    assert.equal(ui.heroLabel.textContent, 'AI analysis in progress');
});

test('reads status without mutations and refreshes automatically after processing and pending', async () => {
    const ui = harness({ responses: [{ status: 'processing' }, { status: 'pending', retry_after_ms: 7000 }, { status: 'verified', review_ready: true, progress_percent: 100 }] });
    await ui.advance(0);
    assert.equal(ui.requests.length, 1);
    assert.equal(ui.requests[0].init.method, 'GET');
    assert.equal(ui.requests[0].init.credentials, 'same-origin');
    assert.equal(ui.requests[0].init.cache, 'no-store');
    await ui.advance(2000);
    await ui.advance(7000);
    assert.equal(ui.reloads, 1);
    assert.equal(ui.panel.hidden, true);
    assert.equal(ui.retry.hidden, true);
    assert.equal(ui.hero.className, 'ai-feedback-state ai-feedback-state-ready');
    assert.equal(ui.heroLabel.textContent, 'AI report ready');
    await ui.advance(180000);
    assert.equal(ui.requests.length, 3);
});

test('updates real provider answer counts and the separate overall summary stage', async () => {
    const ui = harness({ responses: [
        { status: 'processing', summary_preview_ready: false, provider_progress: { total: 3, verified: 1, processing: 1, pending: 1, failed: 0 } },
        { status: 'processing', summary_preview_ready: true, provider_progress: { total: 3, verified: 3, processing: 0, pending: 0, failed: 0 } },
    ] });
    await ui.advance(0);
    assert.equal(ui.answerCount.textContent, '1 of 3 ready');
    assert.equal(ui.answerTrack.attributes.get('aria-valuenow'), '1');
    assert.equal(ui.answerTrack.attributes.get('aria-valuemax'), '3');
    assert.equal(ui.answerBar.style.width, '33%');
    assert.equal(ui.summaryStage.textContent, 'Overall AI summary: being prepared');

    await ui.advance(2000);
    assert.equal(ui.answerCount.textContent, '3 of 3 ready');
    assert.equal(ui.answerBar.style.width, '100%');
    assert.equal(ui.summaryStage.textContent, 'Overall AI summary: ready');
});

test('overall progress stays below 100 until the current provider review is verified and ready', async () => {
    const ui = harness({ responses: [
        { status: 'processing', review_ready: false, progress_percent: 66 },
        { status: 'verified', review_ready: false, progress_percent: 100 },
        { status: 'verified', review_ready: true, progress_percent: 100 },
    ] });
    await ui.advance(0);
    assert.equal(ui.overallPercent.textContent, '66%');
    assert.equal(ui.overallTrack.attributes.get('aria-valuenow'), '66');
    assert.equal(ui.overallBar.style.width, '66%');
    assert.equal(ui.reloads, 0);

    await ui.advance(2000);
    assert.equal(ui.overallPercent.textContent, '99%');
    assert.equal(ui.heroLabel.textContent, 'AI analysis in progress');
    assert.equal(ui.reloads, 0);

    await ui.advance(2000);
    assert.equal(ui.overallPercent.textContent, '100%');
    assert.equal(ui.overallTrack.attributes.get('aria-valuenow'), '100');
    assert.equal(ui.reloads, 1);
});

test('a stale page cannot enter an automatic reload loop', async () => {
    const storage = new Map();
    const first = harness({ storage, responses: [{ status: 'verified', review_ready: true, progress_percent: 100 }] });
    await first.advance(0);
    assert.equal(first.reloads, 1);
    const second = harness({ storage, responses: [{ status: 'verified', review_ready: true, progress_percent: 100 }] });
    await second.advance(0);
    assert.equal(second.reloads, 0);
    assert.equal(second.panel.hidden, false);
    assert.equal(second.reload.hidden, false);
    second.reload.emit('click');
    assert.equal(second.reloads, 1);
});

test('new provider session summary reloads once and then stays visible', async () => {
    const storage = new Map();
    const first = harness({ storage, responses: [{ status: 'failed', summary_preview_ready: true }] });
    await first.advance(0);
    assert.equal(first.reloads, 1);

    const second = harness({ storage, summaryPreviewReady: true, responses: [{ status: 'failed', summary_preview_ready: true }] });
    await second.advance(0);
    assert.equal(second.reloads, 0);
    assert.equal(second.heading.textContent, 'Provider AI session summary is available below.');
});

test('a stale page offers one manual reload instead of looping on summary readiness', async () => {
    const storage = new Map();
    const first = harness({ storage, responses: [{ status: 'failed', summary_preview_ready: true }] });
    await first.advance(0);
    assert.equal(first.reloads, 1);

    const second = harness({ storage, responses: [{ status: 'failed', summary_preview_ready: true }] });
    await second.advance(0);
    assert.equal(second.reloads, 0);
    assert.equal(second.reload.hidden, false);
    assert.equal(second.reload.textContent, 'Show AI session summary');
});

test('history state prevents reload loops if session storage is unavailable', async () => {
    const first = harness({ storageUnavailable: true, responses: [{ status: 'verified', review_ready: true, progress_percent: 100 }] });
    await first.advance(0);
    const second = harness({ storageUnavailable: true, historyState: first.window.history.state, responses: [{ status: 'verified', review_ready: true, progress_percent: 100 }] });
    await second.advance(0);
    assert.equal(first.reloads, 1);
    assert.equal(second.reloads, 0);
    assert.equal(second.reload.hidden, false);
});

test('falls back to an explicit reload if persistent guards are unavailable', async () => {
    const ui = harness({ storageUnavailable: true, historyUnavailable: true, responses: [{ status: 'verified', review_ready: true, progress_percent: 100 }] });
    await ui.advance(0);
    assert.equal(ui.reloads, 0);
    assert.equal(ui.reload.hidden, false);
});

test('an initial failed review shows available feedback and keeps polling', async () => {
    const ui = harness({ status: 'failed' });
    assert.equal(ui.heading.textContent, 'AI provider review is unavailable right now.');
    assert.equal(ui.retry.hidden, false);
    await ui.advance(0);
    assert.equal(ui.requests.length, 1);
});

test('a failed result keeps polling and shows the message as plain text', async () => {
    const ui = harness({ responses: [{ status: 'failed', message: '<img src=x onerror=alert(1)>' }] });
    await ui.advance(0);
    assert.equal(ui.requests.length, 1);
    assert.equal(ui.detail.textContent, '<img src=x onerror=alert(1)>');
    assert.equal(ui.retry.hidden, false);
    await ui.advance(15000);
    assert.equal(ui.requests.length, 2);
});

test('pauses on hidden pages and offline, resumes when visible and online', async () => {
    const ui = harness({ hidden: true });
    await ui.advance(5000);
    assert.equal(ui.requests.length, 0);
    ui.document.hidden = false;
    ui.document.emit('visibilitychange');
    await ui.advance(0);
    assert.equal(ui.requests.length, 1);
    ui.window.navigator.onLine = false;
    ui.window.emit('offline');
    await ui.advance(10000);
    assert.equal(ui.requests.length, 1);
    ui.window.navigator.onLine = true;
    ui.window.emit('online');
    await ui.advance(0);
    assert.equal(ui.requests.length, 2);
});

test('pagehide cancels in-flight work and ignores its late ready result', async () => {
    let resolve;
    const ui = harness({ fetch: () => new Promise(done => { resolve = done; }) });
    await ui.advance(0);
    ui.window.emit('pagehide');
    assert.equal(ui.requests[0].init.signal.aborted, true);
    resolve({ ok: true, json: async () => ({ status: 'ready' }) });
    await ui.settle();
    await ui.advance(180000);
    assert.equal(ui.reloads, 0);
    assert.equal(ui.requests.length, 1);
});

test('repeated network or invalid status failures offer a manual status reload', async () => {
    const ui = harness({ responses: [new Error('Network'), { unexpected: 'shape' }, new Error('Network')] });
    await ui.advance(180000);
    assert.equal(ui.requests.length, 3);
    assert.equal(ui.reload.hidden, false);
});

test('a successful status clears transient connection failures', async () => {
    const ui = harness({ responses: [new Error('Network'), { status: 'processing' }, new Error('Network'), { status: 'verified', review_ready: true, progress_percent: 100 }] });
    await ui.advance(30000);
    assert.equal(ui.reloads, 1);
});

test('bounds delays and total polling duration', async () => {
    const ui = harness({ responses: [{ status: 'processing', retry_after_ms: -1 }, { status: 'pending', retry_after_ms: 9999999 }] });
    await ui.advance(1999);
    assert.equal(ui.requests.length, 1);
    await ui.advance(1);
    assert.equal(ui.requests.length, 2);
    await ui.advance(14999);
    assert.equal(ui.requests.length, 2);
    await ui.advance(1);
    assert.equal(ui.requests.length, 3);
    await ui.advance(600000);
    assert.equal(ui.reload.hidden, false);
    assert.ok(ui.requests.length <= 300);
    assert.equal(ui.timers.size, 0);
});

test('allows queued provider attempts to finish before the ten-minute polling limit', async () => {
    const ui = harness();
    await ui.advance(540000);
    assert.equal(ui.reload.hidden, true);
    assert.ok(ui.requests.length > 60);
    await ui.advance(60000);
    assert.equal(ui.reload.hidden, false);
    assert.ok(ui.requests.length <= 300);
});

test('times out stalled requests without allowing overlapping polls', async () => {
    const ui = harness({ fetch: (_url, init) => new Promise((_resolve, reject) => {
        init.signal.addEventListener('abort', () => reject(new Error('Aborted')));
    }) });
    await ui.advance(14000);
    assert.equal(ui.requests.length, 1);
    await ui.advance(6000);
    assert.equal(ui.requests.length, 2);
    assert.equal(ui.requests[0].init.signal.aborted, true);
    await ui.advance(180000);
    assert.equal(ui.requests.length, 3);
    assert.equal(ui.reload.hidden, false);
});

test('refuses cross-origin status requests', async () => {
    const ui = harness({ url: 'https://other.test/review/status' });
    await ui.advance(180000);
    assert.equal(ui.requests.length, 0);
    assert.equal(ui.reload.hidden, false);
});
