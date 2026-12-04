import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const markup = readFileSync(new URL('../../resources/views/shared/partials/logout-transition.blade.php', import.meta.url), 'utf8');
const script = markup.match(/<script>\s*([\s\S]*?)<\/script>/)[1]
    .replaceAll("{{ route('logout') }}", '/logout')
    .replace(/var audioUserPrefix = .*;/, 'var audioUserPrefix = "user:12:";');

test('logout and account deletion wait for private local recording cleanup before resubmitting', async () => {
    let completeCleanup;
    const cleanup = new Promise(resolve => { completeCleanup = resolve; });
    const listeners = [];
    const submissions = [];
    const scopes = [];
    const selectors = [];
    const form = { dataset: {}, checkValidity: () => true,
        addEventListener: (_, callback, options) => listeners.push({ callback, options }),
        requestSubmit: submitter => submissions.push(submitter) };
    vm.runInNewContext(script, {
        window: { SpeakReadyInterviewAudioCache: { clearOtherUsers: async () => {}, prune: async () => {}, clearUser: scope => { scopes.push(scope); return cleanup; } } },
        document: { readyState: 'complete', querySelectorAll: selector => { selectors.push(selector); return [form]; } },
        setTimeout: () => {},
    });
    assert.ok(selectors.some(selector => selector.includes('[data-account-delete-form]')));
    const interceptor = listeners.find(listener => listener.options?.capture).callback;
    const submitter = {};
    let prevented = 0;
    interceptor({ submitter, preventDefault: () => prevented++, stopImmediatePropagation: () => {} });
    assert.equal(prevented, 1);
    assert.equal(submissions.length, 0);
    assert.deepEqual(scopes, ['user:12:']);
    completeCleanup();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(submissions, [submitter]);
    interceptor({ preventDefault: () => { throw new Error('Resubmission must proceed'); } });
});

test('unavailable cache never prevents signing out', () => {
    const listeners = [];
    const form = { dataset: {}, addEventListener: (_, callback, options) => listeners.push({ callback, options }) };
    vm.runInNewContext(script, { window: {}, document: { readyState: 'complete', querySelectorAll: () => [form] } });
    listeners.find(listener => listener.options?.capture).callback({ preventDefault: () => { throw new Error('Logout blocked'); } });
});
