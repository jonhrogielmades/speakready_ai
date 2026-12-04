(function (root) {
    'use strict';

    const DATABASE_NAME = 'speakready-pending-interview-audio';
    const STORE_NAME = 'recordings';
    const MAX_ENTRIES = 3;
    const MAX_TOTAL_BYTES = 64 * 1024 * 1024;
    const MAX_RECORDING_BYTES = 25600 * 1024;
    const MAX_AGE_MS = 24 * 60 * 60 * 1000;

    function openDatabase() {
        if (!root.indexedDB) return Promise.resolve(null);
        return new Promise(resolve => {
            let request;
            try {
                request = root.indexedDB.open(DATABASE_NAME, 1);
            } catch (error) {
                resolve(null);
                return;
            }
            request.onupgradeneeded = () => {
                if (!request.result.objectStoreNames.contains(STORE_NAME)) {
                    request.result.createObjectStore(STORE_NAME, { keyPath: 'key' });
                }
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => resolve(null);
            request.onblocked = () => resolve(null);
        });
    }

    async function transaction(mode, operation) {
        const database = await openDatabase();
        if (!database) return null;
        return new Promise(resolve => {
            let result = null;
            let tx;
            let request;
            try {
                tx = database.transaction(STORE_NAME, mode);
                request = operation(tx.objectStore(STORE_NAME));
            } catch (error) {
                database.close();
                resolve(null);
                return;
            }
            request.onsuccess = () => { result = request.result; };
            tx.oncomplete = () => { database.close(); resolve(result); };
            tx.onerror = () => { database.close(); resolve(null); };
            tx.onabort = () => { database.close(); resolve(null); };
        });
    }

    const storageKey = (scope, questionKey) => `${String(scope)}:${String(questionKey)}`;
    const readAll = () => transaction('readonly', store => store.getAll());
    const removeKey = key => transaction('readwrite', store => store.delete(key));

    async function prune() {
        const rows = await readAll();
        if (!Array.isArray(rows)) return;
        const now = Date.now();
        const keep = [];
        const remove = [];
        let bytes = 0;
        rows.sort((a, b) => Number(b.createdAt || 0) - Number(a.createdAt || 0));
        for (const row of rows) {
            const size = Number(row.blob?.size || 0);
            if (!row.key || !size || size > MAX_RECORDING_BYTES || now - Number(row.createdAt || 0) > MAX_AGE_MS
                || keep.length >= MAX_ENTRIES || bytes + size > MAX_TOTAL_BYTES) {
                if (row.key) remove.push(row.key);
            } else {
                keep.push(row);
                bytes += size;
            }
        }
        await Promise.all(remove.map(removeKey));
    }

    async function put(scope, questionKey, recording) {
        const blob = recording?.blob;
        if (!scope || !questionKey || !blob || blob.size < 128 || blob.size > MAX_RECORDING_BYTES) return false;
        await prune();
        const createdAt = Date.now();
        const row = {
            key: storageKey(scope, questionKey), scope: String(scope), questionKey: String(questionKey),
            blob, createdAt, mimeType: String(recording.mimeType || blob.type || ''),
            durationSeconds: Math.max(0, Number(recording.durationSeconds || 0)),
            filename: String(recording.filename || ''),
            answerPrefix: String(recording.answerPrefix || ''),
            recordingReference: String(recording.recordingReference || ''),
            recordingReferenceCreatedAt: Number(recording.recordingReferenceCreatedAt || 0),
            transcriptionProof: String(recording.transcriptionProof || ''),
            transcriptionVerified: Boolean(recording.transcriptionVerified),
            transcript: String(recording.transcript || ''),
        };
        const saved = await transaction('readwrite', store => store.put(row));
        if (!saved) return false;
        await prune();
        return true;
    }

    async function get(scope, questionKey) {
        if (!scope || !questionKey) return null;
        await prune();
        const row = await transaction('readonly', store => store.get(storageKey(scope, questionKey)));
        if (!row?.blob || Date.now() - Number(row.createdAt || 0) > MAX_AGE_MS) return null;
        return row;
    }

    async function remove(scope, questionKey) {
        if (!scope || !questionKey) return;
        await removeKey(storageKey(scope, questionKey));
    }

    async function clearSession(scope) {
        if (!scope) return;
        const rows = await readAll();
        if (!Array.isArray(rows)) return;
        await Promise.all(rows.filter(row => row.scope === String(scope)).map(row => removeKey(row.key)));
    }

    async function clearUser(userPrefix) {
        if (!userPrefix) return;
        const rows = await readAll();
        if (!Array.isArray(rows)) return;
        await Promise.all(rows.filter(row => String(row.scope || '').startsWith(String(userPrefix))).map(row => removeKey(row.key)));
    }

    async function clearOtherUsers(userPrefix) {
        if (!userPrefix) return;
        const rows = await readAll();
        if (!Array.isArray(rows)) return;
        await Promise.all(rows.filter(row => !String(row.scope || '').startsWith(String(userPrefix))).map(row => removeKey(row.key)));
    }

    root.SpeakReadyInterviewAudioCache = { put, get, remove, clearSession, clearUser, clearOtherUsers, prune };
})(typeof window !== 'undefined' ? window : globalThis);
