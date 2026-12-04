import http from 'node:http';
import https from 'node:https';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { randomUUID, createHash } from 'node:crypto';

// Exercise the authenticated production upload route; no bypass or benchmark route.
export function validateConfig(config) {
    const url = new URL(config.baseUrl);
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || url.search || url.hash) {
        throw new Error('Use an HTTP(S) origin without credentials, query, or fragment.');
    }
    if (url.pathname !== '/' || (url.protocol !== 'https:' && !['localhost', '127.0.0.1', '[::1]'].includes(url.hostname))) {
        throw new Error('Use an HTTPS origin (HTTP is allowed only on loopback).');
    }
    if (!Array.isArray(config.users) || config.users.length < 30) throw new Error('At least 30 distinct authenticated users are required.');
    for (const field of ['actorId', 'cookie']) {
        if (new Set(config.users.map(user => String(user[field]))).size !== config.users.length) throw new Error(`Each user needs a distinct ${field}.`);
    }
    for (const user of config.users) {
        if (!user.actorId || !user.cookie || !user.csrfToken || !Number.isInteger(user.sessionId) || !Number.isInteger(user.questionId)
            || user.sessionId < 1 || user.questionId < 1 || /[\r\n]/.test(user.cookie + user.csrfToken)) {
            throw new Error('Every user requires actorId, cookie, csrfToken, sessionId, and questionId.');
        }
    }
    for (const [field, min, max] of [['rounds', 1, 100], ['uploadBytesPerSecond', 1024, 10000000], ['timeoutMs', 1000, 300000], ['p95LimitMs', 1, 300000]]) {
        if (!Number.isFinite(config[field]) || config[field] < min || config[field] > max) throw new Error(`Invalid ${field}.`);
    }
    if (!Number.isInteger(config.rounds)) throw new Error('rounds must be an integer.');
    if (!['deployment', 'fixture'].includes(config.mode)) throw new Error('mode must be deployment or fixture.');
    if (!config.serverDescription || !config.audioMime || /[\r\n"]/.test(config.audioMime)) throw new Error('Provide serverDescription and audioMime.');
}

function multipart(user, audio, mime) {
    const boundary = `speakready-${randomUUID()}`;
    const fields = { session_id: user.sessionId, question_id: user.questionId, final_recording: 1 };
    const before = Buffer.from(Object.entries(fields).map(([key, value]) =>
        `--${boundary}\r\nContent-Disposition: form-data; name="${key}"\r\n\r\n${value}\r\n`).join('')
        + `--${boundary}\r\nContent-Disposition: form-data; name="audio"; filename="consented-sample"\r\nContent-Type: ${mime}\r\n\r\n`);
    const after = Buffer.from(`\r\n--${boundary}--\r\n`);
    return { body: Buffer.concat([before, audio, after]), boundary };
}

function upload(config, user, audio) {
    return new Promise(resolveResult => {
        const { body, boundary } = multipart(user, audio, config.audioMime);
        const url = new URL('/interview/transcribe', config.baseUrl);
        const started = performance.now();
        let settled = false;
        let timer;
        let deadline;
        let status = 0;
        const finish = (ok, category) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            clearTimeout(deadline);
            // Never retain session cookies, CSRF tokens, transcript text or provider proof.
            resolveResult({ ok, category, status, latencyMs: Math.round(performance.now() - started), uploadBytes: body.length });
        };
        const request = (url.protocol === 'https:' ? https : http).request(url, {
            method: 'POST', agent: false,
            headers: { Accept: 'application/json', Cookie: user.cookie, 'X-CSRF-TOKEN': user.csrfToken,
                'Content-Type': `multipart/form-data; boundary=${boundary}`, 'Content-Length': body.length },
        }, response => {
            status = response.statusCode;
            let size = 0;
            const chunks = [];
            response.on('data', chunk => {
                size += chunk.length;
                if (size > 1024 * 1024) { finish(false, 'response_too_large'); response.destroy(); request.destroy(); }
                else chunks.push(chunk);
            });
            response.on('error', () => finish(false, 'response_error'));
            response.on('end', () => {
                if (status !== 200) { finish(false, status === 429 ? 'rate_limited' : status >= 300 && status < 400 ? 'redirect' : 'http_error'); return; }
                try {
                    const data = JSON.parse(Buffer.concat(chunks).toString());
                    const valid = typeof data.transcript === 'string' && data.transcript.trim().length > 0
                        && data.transcription_verified === true && !data.error;
                    finish(valid, valid ? 'success' : 'invalid_transcription');
                } catch { finish(false, 'invalid_json'); }
            });
        });
        request.on('error', () => finish(false, 'connection_error'));
        deadline = setTimeout(() => { finish(false, 'timeout'); request.destroy(); }, config.timeoutMs);
        // Pace uploads instead of sending 30 tiny instantaneous requests.
        let offset = 0;
        const chunkSize = Math.max(1, Math.ceil(config.uploadBytesPerSecond / 10));
        const send = () => {
            if (settled) { request.destroy(); return; }
            if (offset >= body.length) { request.end(); return; }
            const next = body.subarray(offset, offset + chunkSize);
            offset += next.length;
            const writable = request.write(next);
            const schedule = () => { timer = setTimeout(send, 100); };
            if (writable) schedule(); else request.once('drain', schedule);
        };
        send();
    });
}

export async function runLoadTest(config, audio) {
    validateConfig(config);
    if (!Buffer.isBuffer(audio) || !audio.length || audio.length > 25 * 1024 * 1024) throw new Error('Use a nonempty audio recording up to 25 MiB.');
    const startedAt = new Date().toISOString();
    const start = performance.now();
    let active = 0;
    let peak = 0;
    const results = [];
    for (let round = 0; round < config.rounds; round++) {
        results.push(...await Promise.all(config.users.map(async (user, index) => {
            peak = Math.max(peak, ++active);
            try { return { round: round + 1, stream: index + 1, ...await upload(config, user, audio) }; }
            finally { active--; }
        })));
    }
    const elapsedMs = Math.round(performance.now() - start);
    const times = results.map(row => row.latencyMs).sort((a, b) => a - b);
    const percentile = p => times[Math.max(0, Math.ceil(times.length * p) - 1)];
    const failures = results.filter(row => !row.ok).length;
    const report = {
        schemaVersion: 1, mode: config.mode, startedAt, targetOrigin: new URL(config.baseUrl).origin,
        serverDescription: config.serverDescription, streams: config.users.length, rounds: config.rounds,
        requests: results.length, successes: results.length - failures, failures,
        peakClientRequestsInFlight: peak, elapsedMs, requestsPerSecond: results.length / (elapsedMs / 1000),
        p50Ms: percentile(.5), p95Ms: percentile(.95), p99Ms: percentile(.99),
        errorRate: failures / results.length, audioBytes: audio.length,
        audioSha256: createHash('sha256').update(audio).digest('hex'), uploadBytesPerSecond: config.uploadBytesPerSecond,
        gates: { minimumStreams: 30, minimumRounds: 3, maximumErrorRate: .01, p95LimitMs: config.p95LimitMs },
        observations: results,
    };
    report.passed = report.streams >= 30 && report.rounds >= 3 && report.errorRate <= .01 && report.p95Ms <= config.p95LimitMs;
    report.deploymentValidated = config.mode === 'deployment' && report.passed;
    report.scope = config.mode === 'fixture' ? 'Harness validation only; not an application or campus server benchmark.'
        : 'Authenticated audio upload/transcription route only. Correlate with server CPU, RAM, worker/queue and provider quota monitoring.';
    return report;
}

async function main() {
    const [manifestPath, audioPath, reportPath] = process.argv.slice(2);
    if (!manifestPath || !audioPath || !reportPath) throw new Error('Usage: node scripts/stress-audio.mjs PRIVATE_MANIFEST.json CONSENTED_AUDIO REPORT.json');
    const config = { rounds: 3, uploadBytesPerSecond: 16000, timeoutMs: 180000, p95LimitMs: 120000, mode: 'deployment',
        ...JSON.parse(await readFile(manifestPath, 'utf8')) };
    const report = await runLoadTest(config, await readFile(audioPath));
    await mkdir(dirname(resolve(reportPath)), { recursive: true });
    await writeFile(reportPath, JSON.stringify(report, null, 2) + '\n');
    console.log(JSON.stringify({ passed: report.passed, deploymentValidated: report.deploymentValidated, requests: report.requests,
        failures: report.failures, p95Ms: report.p95Ms, reportPath }));
    if (!report.passed) process.exitCode = 1;
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
    main().catch(error => { console.error(error.message); process.exitCode = 1; });
}
