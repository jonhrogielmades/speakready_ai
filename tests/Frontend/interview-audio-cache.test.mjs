import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const source = fs.readFileSync(new URL('../../public/js/shared/interview-audio-cache.js', import.meta.url), 'utf8');

function createFakeIndexedDb() {
    const records = new Map();
    const database = {
        objectStoreNames: { contains: () => true },
        createObjectStore: () => {},
        close: () => {},
        transaction: () => {
            const transaction = {
                oncomplete: null, onerror: null, onabort: null,
                objectStore: () => {
                    const request = operation => {
                        const result = { result: undefined, onsuccess: null };
                        queueMicrotask(() => {
                            result.result = operation();
                            result.onsuccess?.();
                            queueMicrotask(() => transaction.oncomplete?.());
                        });
                        return result;
                    };
                    return {
                        getAll: () => request(() => [...records.values()]),
                        get: key => request(() => records.get(key)),
                        put: value => request(() => { records.set(value.key, value); return value.key; }),
                        delete: key => request(() => { records.delete(key); return undefined; }),
                    };
                },
            };
            return transaction;
        },
    };
    return {
        records,
        open: () => {
            const result = { result: database, onsuccess: null, onupgradeneeded: null };
            queueMicrotask(() => result.onsuccess?.());
            return result;
        },
    };
}

function makeCache() {
    const indexedDB = createFakeIndexedDb();
    const context = { indexedDB, Blob, Date, console };
    context.window = context;
    vm.runInNewContext(source, context);
    return { cache: context.SpeakReadyInterviewAudioCache, indexedDB };
}

const audio = () => ({ blob: new Blob([new Uint8Array(256)], { type: 'audio/webm' }), mimeType: 'audio/webm' });

test('pending audio is scoped to the user and session, and explicit deletion removes it', async () => {
    const { cache } = makeCache();
    assert.equal(await cache.put('user:1:session:10', 'question:2', audio()), true);
    assert.equal((await cache.get('user:1:session:10', 'question:2')).blob.size, 256);
    assert.equal(await cache.get('user:2:session:10', 'question:2'), null);
    await cache.remove('user:1:session:10', 'question:2');
    assert.equal(await cache.get('user:1:session:10', 'question:2'), null);
});

test('account switching clears another user’s pending audio', async () => {
    const { cache } = makeCache();
    await cache.put('user:1:session:10', 'question:2', audio());
    await cache.put('user:2:session:11', 'question:3', audio());
    await cache.clearOtherUsers('user:2:');
    assert.equal(await cache.get('user:1:session:10', 'question:2'), null);
    assert.ok(await cache.get('user:2:session:11', 'question:3'));
    await cache.clearUser('user:2:');
    assert.equal(await cache.get('user:2:session:11', 'question:3'), null);
});

test('cache expires old recordings and keeps at most three', async () => {
    const { cache, indexedDB } = makeCache();
    for (let index = 0; index < 4; index++) {
        await cache.put('user:1:session:10', `question:${index}`, audio());
        await new Promise(resolve => setTimeout(resolve, 2));
    }
    assert.equal(indexedDB.records.size, 3);
    const oldest = [...indexedDB.records.values()][0];
    oldest.createdAt = Date.now() - 25 * 60 * 60 * 1000;
    await cache.prune();
    assert.equal(indexedDB.records.has(oldest.key), false);
});
