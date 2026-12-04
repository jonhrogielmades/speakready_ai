import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { runLoadTest, validateConfig } from '../../scripts/stress-audio.mjs';

const base = () => ({ baseUrl: 'http://127.0.0.1', mode: 'fixture', serverDescription: 'Node HTTP harness fixture',
    audioMime: 'audio/wav', rounds: 3, uploadBytesPerSecond: 32000, timeoutMs: 10000, p95LimitMs: 10000,
    users: Array.from({ length: 30 }, (_, i) => ({ actorId: i + 1, cookie: `session=private-${i}`, csrfToken: `secret-${i}`, sessionId: i + 1, questionId: 1 })) });

test('30 concurrent paced uploads validate actual response shape without leaking credentials', async () => {
    let active = 0;
    let peak = 0;
    let received = 0;
    const server = http.createServer((request, response) => {
        peak = Math.max(peak, ++active);
        assert.equal(request.url, '/interview/transcribe');
        assert.equal(request.method, 'POST');
        assert.match(request.headers['content-type'], /^multipart\/form-data/);
        request.on('data', bytes => { received += bytes.length; });
        request.on('end', () => { active--; response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify({ transcript: 'Private speech content', transcription_verified: true })); });
    });
    await new Promise(done => server.listen(0, '127.0.0.1', done));
    try {
        const config = { ...base(), baseUrl: `http://127.0.0.1:${server.address().port}` };
        const report = await runLoadTest(config, Buffer.alloc(6400));
        assert.equal(peak, 30);
        assert.equal(report.requests, 90);
        assert.equal(report.failures, 0);
        assert.equal(report.passed, true);
        assert.equal(report.deploymentValidated, false);
        assert.ok(received >= 90 * 6400);
        assert.doesNotMatch(JSON.stringify(report), /private-|secret-|Private speech content/);
    } finally { await new Promise(done => server.close(done)); }
});

test('HTTP 200 without a verified transcript fails; redirects and rate limits are not success', async () => {
    let count = 0;
    const server = http.createServer((request, response) => {
        request.resume();
        request.on('end', () => {
            const kind = count++ % 3;
            response.statusCode = [200, 302, 429][kind];
            response.end(kind === 0 ? JSON.stringify({ transcript: '', transcription_verified: false }) : '{}');
        });
    });
    await new Promise(done => server.listen(0, '127.0.0.1', done));
    try {
        const report = await runLoadTest({ ...base(), rounds: 1, baseUrl: `http://127.0.0.1:${server.address().port}` }, Buffer.alloc(32));
        assert.equal(report.failures, 30);
        assert.equal(report.passed, false);
        assert.deepEqual(new Set(report.observations.map(row => row.category)), new Set(['invalid_transcription', 'redirect', 'rate_limited']));
    } finally { await new Promise(done => server.close(done)); }
});

test('reject duplicate identities, insecure remote targets and header injection', () => {
    const config = base();
    assert.throws(() => validateConfig({ ...config, users: config.users.slice(0, 29) }), /30/);
    assert.throws(() => validateConfig({ ...config, baseUrl: 'http://example.com' }), /HTTPS/);
    assert.throws(() => validateConfig({ ...config, baseUrl: 'https://user:password@example.com' }), /credentials/);
    const users = structuredClone(config.users);
    users[1].actorId = users[0].actorId;
    assert.throws(() => validateConfig({ ...config, users }), /distinct/);
    users[1].actorId = 2;
    users[0].cookie += '\r\nInjected: yes';
    assert.throws(() => validateConfig({ ...config, users }), /requires/);
});
