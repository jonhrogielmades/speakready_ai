# Thirty concurrent audio uploads

`scripts/stress-audio.mjs` sends 30 or more authenticated multipart audio uploads
to the real `/interview/transcribe` route. Each upload is paced (16,000 bytes/sec
by default), and three rounds run with separate user sessions. It records error
rate, HTTP/rate-limit failures, p50/p95/p99 latency, throughput and client request
concurrency. A 200 response only passes when it contains a nonempty, verified
transcript. Redirects, login responses and malformed responses fail.

## Run on a representative deployment

1. Use a staging deployment with the same web server, PHP workers, database,
   provider configuration and resource limits as the campus installation.
2. Sign in with 30 dedicated test accounts and start one interview per account.
   Record each account's cookie, CSRF token, actor ID, active interview session
   ID and question ID in a **private** manifest under ignored `test-results/`.
   Use distinct browser profiles/session jars. Do not commit credentials.
3. Use a consented speech recording (WebM/Opus, WAV or another supported format).
   Silent synthetic bytes cannot establish successful speech transcription.
4. Run the command below. Provider calls use the normal configured quotas and
   billing; the harness deliberately does not bypass authentication or throttles.
5. Capture server CPU, RAM, PHP worker saturation, database/queue latency and
   provider quota/error logs during the run. Repeat through the campus shared IP
   and retain the JSON report alongside those measurements.

```sh
node scripts/stress-audio.mjs test-results/private-users.json test-results/consented-speech.webm test-results/audio-load.json
```

Manifest structure (expand `users` to at least 30 distinct accounts):

```json
{
  "baseUrl": "https://your-staging-host.example",
  "serverDescription": "Record CPU/RAM, PHP worker count, database and provider models here",
  "audioMime": "audio/webm",
  "rounds": 3,
  "uploadBytesPerSecond": 16000,
  "timeoutMs": 180000,
  "p95LimitMs": 120000,
  "mode": "deployment",
  "users": [
    {"actorId": 1, "cookie": "SESSION_COOKIE", "csrfToken": "CSRF_TOKEN", "sessionId": 1, "questionId": 1}
  ]
}
```

The default gates require at least 30 users, three rounds, at most 1% failures
and p95 latency at or below 120 seconds. These are explicit initial acceptance
criteria; choose a stricter latency target appropriate to the seminar before
running the benchmark. The latency includes paced upload time.

Current per-IP throttles can affect a campus sharing one public IP. A 429 is a
failed load-test request; do not remove it from the report or silently bypass
the limiter. Adjust capacity and rate limits only after measuring the intended
deployment workload. The report contains no cookies, CSRF tokens, transcripts,
or provider proof. Client in-flight requests do not prove active server workers.

## Harness verification

```sh
node --test tests/Frontend/stress-audio.test.mjs
```

The test uses a local HTTP fixture to check that 30 uploads overlap, 90 requests
complete, invalid responses fail, and credentials do not enter the report.
Fixture results are explicitly marked `deploymentValidated: false`. They are
not evidence that the Laravel deployment or commercial providers sustain the
campus workload. No production load result is claimed by adding this harness.
