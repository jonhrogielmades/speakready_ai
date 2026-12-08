# SpeakReady AI

SpeakReady AI is a Laravel-based job interview preparation platform. It combines mock interview sessions, AI-assisted feedback, interview coaching, progress reporting, and an admin console for managing the system.

The current system includes separate desktop and mobile Blade experiences, a redesigned guest/landing experience, legal and security pages, richer user dashboards, AI provider fallbacks, local speech assessment hooks, container startup hardening, and automated schema repair commands for production reliability.

## Repository

- GitHub: https://github.com/jonhrogielmades/speakready_ai.git
- Main branch: `main`
- Framework: Laravel 12
- Runtime: PHP 8.2 or higher
- Front end build tool: Vite

## Current System Highlights

- Responsive guest landing pages with separate desktop and mobile CSS in `public/css/desktop/guest.css` and `public/css/mobile/guest.css`.
- Desktop preview images for the landing/product walkthrough in `public/img/desktop-preview`.
- Username/password authentication with one-time recovery codes, Google OAuth login/register, logout, and account reactivation requests.
- User dashboard with interview history, progress summaries, recommendations, readiness metrics, notifications, and quick access to practice tools.
- Mock interview setup and live interview session flow with text answers, speech transcription, state saving, abort, finish, and AI feedback review.
- AI coaching, feedback generation, interview chat replies, and attachment/text extraction support.
- Optional interview-prep modules with chapters, resources, quizzes, progress tracking, and personalized recommendations.
- Optional job interview challenge flows with admin-generated levels, user sessions, answer scoring, progress, energy, and downloadable certificates.
- Progress, feedback, reports, session exports, skills/perks, and account settings.
- Public contact form, newsletter subscription response, privacy policy, terms of service, security page, and cookie preferences page.
- Admin console for users, job interview categories, questions, optional prep modules/challenges, interview sessions, contacts, feedback audits, AI providers, settings, notifications, and activity logs.
- Container startup script that binds early, runs migrations, repairs known schema drift, links storage, seeds the admin account, and rebuilds Laravel caches.

## Tech Stack

- Laravel 12 with Blade views
- PHP 8.2+ with PDO MySQL and PDO PostgreSQL support
- MySQL for local development by default
- PostgreSQL support for production through `DATABASE_URL`
- Laravel Sanctum, Socialite, Breeze scaffolding dependencies, and Tinker
- Jenssegers Agent for device-aware desktop/mobile view selection
- Vite 8 for front-end asset builds
- PHPUnit 11 for feature and reliability tests
- Optional Python speech pipeline through `scripts/local_speech_assess.py`

## Main Feature Areas

### Public And Guest Pages

- `/` renders the guest landing page when signed out.
- Signed-in admins are redirected to `/admin/dashboard`.
- Signed-in regular users are redirected to `/dashboard`.
- `/contact/send` stores contact messages and sends them immediately to the canonical support inbox `capstonespeakreadyai@gmail.com`.
- `/newsletter/subscribe` returns a subscription confirmation.
- `/privacy-policy`, `/terms-of-service`, `/security`, and `/cookie-preferences` render the new legal pages through `LegalPageController`.

### Authentication

- Register, login, logout, and username recovery-code password reset routes are handled by `AuthController`.
- Registration creates local username-and-password accounts. Google appears only on login; a first Google sign-in creates the account automatically through Socialite, using the `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, and `GOOGLE_REDIRECT_URI` environment variables.
- Deleted or inactive users can request reactivation, and admins can approve those requests.

### User Workspace

Regular users can access:

- `/dashboard` for the main readiness dashboard.
- `/interview/setup` and `/interview/session` for mock interview practice.
- `/progress`, `/feedback`, `/reports`, and `/session/{id}/review` for results and reflection.
- `/coach` for AI coaching conversations.
- `/notifications` and `/account` for utility workflows.

### Interviews And Feedback

Interview sessions support:

- Category, target role, difficulty, focus, question type, timing, and response-mode preferences through the setup screen.
- Live answer submission and saved in-progress session state.
- Speech-to-text through OpenAI when configured, with browser speech APIs as no-key fallback behavior where the UI supports it.
- Optional local speech assessment for ASR evidence, pronunciation evidence, alignment data, and GOP integration.
- Evidence-based coaching and AI provider fallback handling when external providers are unavailable or return incomplete JSON.
- Admin-side KNN readiness matching support, comparing a scored interview with similar historical scored sessions as a secondary readiness signal.

### Optional Camera Observations

Desktop and mobile interviews and challenges share `public/js/shared/camera-observations.js`. Each check freezes one video frame for both detectors, rejects stale results and multiple people, and waits for stable observations before showing head direction, shoulder alignment, torso alignment, or movement. Missing or uncertain landmarks remain unmeasured. Torso alignment requires visible shoulders and hips; a face or nose alone cannot establish posture. Movement uses elapsed time and shoulder width to reduce changes caused by sampling speed and camera distance.

Interview camera protocol 3 includes frame timestamps, detector age, person counts, landmark confidence, and per-cue availability. The server independently rejects malformed, duplicate, stale, and ambiguous samples, checks temporal coverage, and uses only measured cues in each percentage. Camera observations are optional and do not contribute to answer scores or readiness, whether feedback comes from local assessment or an AI provider. The signal-check score describes input quality, not the probability that a cue is correct.

Model assets use fixed versions. Landmark geometry follows the [MediaPipe pose landmark coordinate documentation](https://ai.google.dev/edge/mediapipe/solutions/vision/pose_landmarker), with face detection supplied by [face-api.js](https://github.com/justadudewhohacks/face-api.js). Camera geometry remains a browser estimate: the head cue estimates sideways turns, not vertical tilt or eye contact, and visible alignment does not establish confidence, honesty, personality, intent, or job fit. Only a bounded window of recent samples is retained; very long answers may have insufficient coverage for a camera summary.

Automated camera tests use synthetic landmarks and simulated browser lifecycle events. These verify safeguards and regressions, **not a 95–100% real-world accuracy claim**. Before publishing an accuracy target, evaluate consented, independently labelled recordings across lighting, devices, camera angles, skin tones, glasses, seated positions, and mobility differences. Report per-cue precision/recall, false cues, abstention rates, latency, and subgroup results on a held-out set; do not count unmeasured frames as correct detections.

Run the browser regression suite with `node --test tests/Frontend/*.test.mjs` and camera feedback checks with `php artisan test --filter=EvidenceBasedCoachingServiceTest`.

### Question Generation Algorithm Evaluation

Question generation uses a hybrid pipeline instead of relying on one algorithm. The current default path is source-backed retrieval plus AI generation, with deterministic dataset fallback when an external model is unavailable.

| Process | Algorithms Or Approaches Evaluated | Current Choice | Evaluation Notes |
| --- | --- | --- | --- |
| Source intake and cleaning | Rule-based CSV/JSONL normalization; schema-validated dataset manifests; duplicate removal by normalized text; manual admin question-bank CRUD | Rule-based normalization with manifest-backed storage and normalized-text deduplication | Keeps private datasets reproducible, accepts CSV/JSONL inputs, and avoids duplicate question wording before retrieval or generation. |
| Dataset/category routing | Keyword category matching; explicit admin/user dataset selection; source alias mapping; fallback to core job-interview dataset | Job-interview-only category routing plus dataset aliases | Keeps supported practice centered on job interviews while still providing a safe default. |
| Question type and intent detection | Regex/rule-based intent classification; stored question type labels; expected-guide/skill-context signals; STAR applicability checks | Rule-based intent classification enriched by stored type and guide context | This is explainable, testable, and suitable for deciding whether a question needs STAR evidence, personal action, or measurable results. |
| Candidate retrieval | Sentence-BERT semantic similarity; lexical hash vector similarity; difficulty/type/category metadata bonus; role and job-description overlap scoring | Sentence-BERT in production, lexical hash in tests/fallback, with metadata bonuses | Semantic retrieval finds role-relevant examples, while metadata bonuses keep matches aligned to requested difficulty, question type, category, target role, and job description. |
| Question generation | Retrieval-augmented LLM prompting; template/adaptation from source-backed examples; direct provider JSON generation; localized/simplified wording constraints | Retrieval-augmented provider generation through `AIService::generateQuestions` | The generated question must be role-specific, concise, difficulty-calibrated, source-aware, JSON-formatted, and adaptable to language or accessibility preferences. |
| Fallback selection | Embedding recommender; ordered reliable dataset records by difficulty/type; database question-bank random selection; generated role-alignment rewrite | Embedding recommender first, then reliable dataset/database fallback | This keeps the interview usable even without AI credentials and prevents a blank session when the provider fails. |
| Provider scoring and routing | Schema completeness score; expected-term/role accuracy score; uniqueness and question-like format score; safety score; recent operational reliability and latency weighting | Weighted provider ranking for `question_generation` | The best provider is selected from recent evidence, not hard-coded preference, using quality, accuracy, reliability, schema, safety, and response-time signals. |

### KNN Readiness Matching

The system includes a K-Nearest Neighbors readiness match through `App\Services\KnnReadinessClassifier`.
It uses score features such as clarity, relevance, grammar, professionalism, confidence,
and STAR method when those fields are available.

The weighted Euclidean distance formula is:

```text
d = sqrt(sum(weight_i * (target_i - neighbor_i)^2) / sum(weight_i))
```

The classifier selects the nearest scored sessions, applies inverse-distance weighting, predicts a readiness
score and band, and reports a confidence/reliability band. This is a comparison aid, not a guarantee of hiring
success or perfect scoring accuracy.

### Readiness Algorithm Suite

The admin dashboard also runs `App\Services\ReadinessAlgorithmSuite` as a secondary analysis layer. It does not replace
the saved readiness score; it adds explainable checks that support readiness review and module recommendations.

Implemented algorithms:

- Weighted Scoring: `(sum(score_i * weight_i)) / sum(weight_i)`
- TF-IDF Cosine Similarity: `(A dot B) / (||A|| * ||B||)`
- Decision Tree: `IF/ELSE` score thresholds for readiness bands
- Naive Bayes: `argmax P(class) * product P(feature_i | class)`
- Logistic Regression: `1 / (1 + e^-(b0 + b1x1 + ... + bnxn))`
- K-Means Clustering: assign score patterns to nearest centroids
- Random Forest: majority vote from multiple bootstrapped decision trees

### Job Interview Challenges

The legacy game tables support optional job interview challenge flows. These features should stay grounded in job interview preparation.

- Admin-created or AI-generated interview challenge levels.
- Job interview category-linked practice.
- User game sessions and answer records.
- Energy and progression tracking.
- Interview guidance, success criteria, scoring, and certificates.
- Downloadable certificates by category.

### Admin Console

Admins can access:

- `/admin/dashboard` for overview metrics.
- `/admin/settings` for system settings.
- `/admin/users` for user management, exports, status updates, delete/restore-related flows, and reactivation approval.
- `/admin/categories` for job interview and interview-challenge categories.
- `/admin/questions` for question CRUD, bulk delete, import, export, analytics, dataset imports, and AI generation.
- `/admin/modules` for optional interview-prep modules, chapters, resources, quizzes, quiz questions, AI generation, and challenge attachments.
- `/admin/game` for optional job interview challenge level management and AI generation.
- `/admin/sessions` for session monitoring, archive, restore, flagging, deletion, review, and CSV export.
- `/admin/contacts` for stored contact messages.
- `/admin/feedback` for feedback audits, complaints, status updates, notes, and export.
- `/admin/ai/providers` for AI provider configuration, primary provider selection, and fallback provider selection.
- `/admin/notifications` and admin activity APIs for announcements and activity cleanup.

## Project Structure

```text
app/
  Console/Commands/        Custom schema repair, dataset, and maintenance commands
  Helpers/ViewHelper.php   Device-aware `mobile_view()` helper
  Http/Controllers/        Public, user, admin, auth, interview, and game controllers
  Models/                  Eloquent models for interviews, learning, games, AI, contacts, and users
  Services/                AI, speech, scoring, recommendations, exports, and readiness services
config/                    Laravel app, database, mail, services, session, cache, and filesystem config
database/
  migrations/              Full application schema
  seeders/                 Admin account and optional category/game seeders
public/
  css/desktop/             Desktop-specific UI styles
  css/mobile/              Mobile-specific UI styles
  img/desktop-preview/     Landing preview images
  js/                      Shared front-end scripts and vendor helpers
resources/views/
  desktop/                 Desktop Blade pages and layouts
  mobile/                  Mobile Blade pages and layouts
  legal/                   Shared legal page view
routes/web.php             Public, user, and admin web routes
scripts/local_speech_assess.py
tests/Feature/             Feature, smoke, hardening, and route tests
Dockerfile
docker-start.sh            Container startup and maintenance entrypoint
```

## Requirements

Install these before running the app locally:

- PHP 8.2 or higher
- Composer
- Node.js 20.19 or higher, or Node.js 22.12 or higher
- npm 10 or higher
- MySQL, MariaDB, PostgreSQL, or SQLite
- Git
- Optional: Python 3, FFmpeg, Whisper/faster-whisper/transformers, and Montreal Forced Aligner for local speech assessment

## Local Setup

### 1. Clone The Repository

```bash
git clone https://github.com/jonhrogielmades/speakready_ai.git
cd speakready_ai
```

### 2. Install Dependencies

```bash
composer install
npm install
```

If Composer cannot find PHP on Windows, open a Laragon terminal or add Laragon's active PHP folder to your PATH.

### 3. Create The Environment File

```bash
cp .env.example .env
```

On Windows Command Prompt:

```cmd
copy .env.example .env
```

### 4. Configure Core Environment Values

Update `.env` for local development:

```env
APP_NAME="SpeakReady AI"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=speakready_ai
DB_USERNAME=root
DB_PASSWORD=
```

Create the empty `speakready_ai` database before running migrations.

### 5. Generate The App Key

```bash
php artisan key:generate
```

### 6. Run Migrations And Seed The Admin Account

```bash
php artisan migrate --seed
```

`DatabaseSeeder` seeds the admin account only. By default, local development creates:

```text
Email: capstonespeakreadyai@gmail.com
Password: password
```

For production, set these before seeding. `ADMIN_PASSWORD` is required before the production admin account can be created. It is a bootstrap value only; rerunning the seeder preserves a password changed later through account settings:

```env
ADMIN_EMAIL=capstonespeakreadyai@gmail.com
ADMIN_NAME="System Admin"
ADMIN_PASSWORD=change-this-password
ADMIN_EMAIL_NOTIFICATIONS=true
ADMIN_ALERT_EMAIL=capstonespeakreadyai@gmail.com
```

There is no tracked `database_dump.sql` in this repository, so migrations are the source of truth for setup.

Optional starter content seeders are available if you want baseline job interview categories or interview challenge levels:

```bash
php artisan db:seed --class=CategorySeeder
php artisan db:seed --class=GameLevelSeeder
```

### 7. Link Public Storage

```bash
php artisan storage:link
```

### 8. Start The Front-End Build

```bash
npm run dev
```

Keep this terminal running while developing.

### 9. Start Laravel

Open a second terminal:

```bash
php artisan serve --host=0.0.0.0 --port=8000
```

Then open http://localhost:8000.

## Production Build

For a production asset build:

```bash
npm run build
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Do not commit generated `public/build`, `vendor`, `node_modules`, `.env`, SQL dumps, ZIP files, logs, or temporary audit folders.

## Environment Reference

### App And Session

```env
APP_NAME="SpeakReady AI"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.example
SESSION_SECURE_COOKIE=true
```

### Database

Local MySQL example:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=speakready_ai
DB_USERNAME=root
DB_PASSWORD=
```

PostgreSQL production example:

```env
DB_CONNECTION=pgsql
DATABASE_URL=postgresql://user:password@host:5432/database
DB_SSLMODE=require
```

Use the full database URL from your hosting provider. If you prefer separate environment variables, set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, and `DB_SSLMODE` explicitly.

### Mail And Password Recovery

Local mailpit-style development from `.env.example`:

```env
MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_ENCRYPTION=null
MAIL_FROM_ADDRESS="hello@example.com"
MAIL_FROM_NAME="${APP_NAME}"
```

Gmail SMTP example:

```env
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=yourgmail@gmail.com
MAIL_PASSWORD="your-google-app-password"
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=yourgmail@gmail.com
MAIL_FROM_NAME="${APP_NAME}"
```

Gmail requires a Google App Password. Some hosts block common SMTP ports, so use an HTTPS/API mail provider if SMTP is unavailable in your production environment.

Local username/password registration requires a recovery email. The Forgot Password page verifies the username and recovery email, then sends a one-time recovery code. The code expires after 15 minutes, is stored only as a hash, and is invalidated after a successful password reset. Google Login accounts continue using Google Login and are not eligible for the local recovery-code email flow.

The public contact form saves each request to the database and sends it immediately to `capstonespeakreadyai@gmail.com`. The destination is intentionally not taken from the admin-user table, so an old admin address cannot cause a delivery bounce. Configure Gmail SMTP with a Google App Password, set `MAIL_USERNAME` and `MAIL_FROM_ADDRESS` to the sending Gmail account, then redeploy so the container rebuilds Laravel's cached configuration.

Important administrator activity is also delivered to `ADMIN_ALERT_EMAIL` when `ADMIN_EMAIL_NOTIFICATIONS=true`. This includes registrations, reactivation requests, sign-ins, account/security changes, completed interviews and games, certificates, and administrator changes that appear in the admin notification feed. Routine progress events are kept in the application without generating inbox noise. These alerts are separate from the optional `notif_email` user setting, which controls mail sent to each user about their own notifications.

For production username/password recovery, the same mail configuration is used. Set `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`, `MAIL_ENCRYPTION=tls`, `MAIL_USERNAME` to the sending Gmail address, `MAIL_PASSWORD` to that account's Google App Password (not the normal Gmail password), and `MAIL_FROM_ADDRESS` to the same authorized sender. Keep `MAIL_USE_SYSTEM_SETTINGS=false` so deployment secrets cannot be replaced by old values stored in the admin settings table. If `BREVO_API_KEY` is set, recovery mail uses Brevo instead and `MAIL_FROM_ADDRESS` must be a verified Brevo sender. Keep `RUN_MIGRATIONS_ON_START=true`, redeploy, and confirm the startup log contains a successful `php artisan migrate --force` run.

Brevo API example for password reset and recovery-code emails:

```env
BREVO_API_KEY=your_brevo_api_key
MAIL_FROM_ADDRESS=your_verified_sender@example.com
MAIL_FROM_NAME="${APP_NAME}"
```

### Google OAuth

```env
GOOGLE_CLIENT_ID=your_google_client_id
GOOGLE_CLIENT_SECRET=your_google_client_secret
GOOGLE_REDIRECT_URI=http://localhost:8000/auth/google/callback
```

For production, change `GOOGLE_REDIRECT_URI` to your HTTPS domain callback URL.

### AI Providers

The app can use multiple AI providers and fall back by priority:

```env
AI_PROVIDER=openai
INTERVIEW_CHATBOT_DEFAULT_PROVIDER=openai
AI_DEFAULT_PROVIDER_PRIORITY=openai,gemini,groq,cohere
INTERVIEW_CHATBOT_PROVIDER_PRIORITY=openai,gemini,groq,cohere
AI_FEEDBACK_PROVIDER_PRIORITY=openai,gemini,groq,cohere
AI_ATTACHMENT_EXTRACTION_PROVIDER_PRIORITY=openai,gemini

GEMINI_API_KEY=
GROQ_API_KEY=
COHERE_API_KEY=
OPENAI_API_KEY=
```

Provider URLs and model names are already listed in `.env.example`. Configure at least one provider key for AI generation, coaching, and feedback features.
For Dokploy, set provider keys in the deployment environment; the Docker image does not include the local `.env`. The default Gemini model is `gemini-3.5-flash-lite`; update an existing `GEMINI_MODEL` value in Dokploy if it points to a model your API project cannot access. Leave `OPENAI_FEEDBACK_MODEL` blank to use the compact `gpt-4o-mini` default for feedback, including the overall session summary. If the feedback model is rejected as unavailable, feedback retries once with `OPENAI_MODEL` before trying another provider. Redeploy after changing these values so Laravel rebuilds its cached configuration.

Recommended hosted AI runtime limits:

```env
AI_FEEDBACK_TIMEOUT=45
AI_FEEDBACK_DEADLINE_SECONDS=150
AI_FEEDBACK_MAX_PROVIDERS=4
AI_FEEDBACK_ATTEMPTS=2
AI_FEEDBACK_HTTP_ATTEMPTS=2
AI_FEEDBACK_RETRY_DELAY_MS=250
AI_FEEDBACK_MAX_OUTPUT_TOKENS=16384
AI_FEEDBACK_FINALIZATION_TIMEOUT=45
AI_FEEDBACK_FINALIZATION_DEADLINE_SECONDS=180
AI_FEEDBACK_FINALIZATION_ATTEMPTS=2
AI_FEEDBACK_FINALIZATION_HTTP_ATTEMPTS=2
AI_FEEDBACK_FINALIZATION_RETRY_DELAY_MS=250
AI_FEEDBACK_REVIEW_RETRY_COOLDOWN_MINUTES=10
AI_FEEDBACK_REVIEW_MIN_RELIABILITY_PERCENT=95
OPENAI_JSON_MODE_FALLBACK=false
AI_PROVIDER_JSON_MODE_FALLBACK=false
AI_GAME_FEEDBACK_TIMEOUT=30
AI_GAME_FEEDBACK_DEADLINE_SECONDS=90
AI_GAME_FEEDBACK_ATTEMPTS=2
AI_GAME_FEEDBACK_HTTP_ATTEMPTS=2
AI_GAME_FEEDBACK_RETRY_DELAY_MS=250
AI_VOICE_ANALYSIS_TIMEOUT=12
AI_VOICE_ANALYSIS_MAX_PROVIDERS=2
AI_VOICE_ANALYSIS_HTTP_ATTEMPTS=1
AI_PROVIDER_TIMEOUT=45
AI_PROVIDER_CONNECT_TIMEOUT=5
AI_PROVIDER_RETRIES=2
AI_PROVIDER_RETRY_DELAY_MS=250
AI_JSON_MAX_TOKENS=4096
AI_CHAT_MAX_TOKENS=1000
AI_COACH_CHAT_TIMEOUT=20
AI_COACH_CHAT_ATTEMPTS=1
AI_COACH_CHAT_MAX_PROVIDERS=3
AI_COACH_MIN_RELIABILITY_PERCENT=95
```

AI Coach chat and structured feedback request temperature 0 where the model supports it, with bounded provider failover and a deterministic evidence gate before responses are saved. Some models do not accept a temperature parameter; even temperature 0 does not guarantee identical provider outputs. `AI_COACH_MIN_RELIABILITY_PERCENT` is the required safeguard pass rate (clamped to 95-100), not a statistical accuracy claim; every critical check must also pass. Unsupported personal facts, scores, guarantees, external sources, high-risk numbers, file claims, topic drift, and prompt-boundary leaks fail closed to a local response. The final gate decision is stored with each coach reply for auditing. Users must still verify personal claims, scores, employers, credentials, dates, and results before using them in an interview.

### Feedback Reliability And Fallbacks

Interview follow-ups use the latest saved answer and recent connected turns. When every hosted provider fails or returns an unusable question, the interview tries a validated local backup so a saved answer can advance. The backup is labeled separately and is not saved to the AI question bank. Both hosted replies and local backups check for repeated questions and already-supplied outcomes. Local probes use a real answer detail when available, preserve uncertainty, and continue the same example while respecting the selected question type and role. An unsafe off-topic answer can still leave the next question unavailable rather than invent a connection to the target role.

For ordinary interviews, questions and answers are saved in the database as the interview progresses; finishing marks the session complete before queuing AI review. AI Feedback Review shows an overall summary, strengths, weaknesses, and next steps while the full report is pending or has failed. A compact provider request can supply those four fields independently of per-answer reviews, using a 2,048-output-token limit and up to 12,000 saved-answer text characters shared across the session. When the provider summary is ready, the final report reuses it after the full saved-answer validation gate instead of requesting the same summary again. Until then, a clearly labeled local preview remains available. Local and provider previews are stored in separate database tables with saved-input fingerprints; the verified Feedback and Score rows are written only after final validation. The answer cards keep the saved answer visible, with Feedback and Possible Answer buttons for the review text.

The queue tries APIs in `AI_DETAILED_REVIEW_PROVIDER_PRIORITY` order (OpenAI, Gemini, Groq, Cohere by default). The focused provider path requests at most 4,096 output tokens per answer before model-specific minimums; the larger `AI_FEEDBACK_MAX_OUTPUT_TOKENS` setting is reserved for full-session recovery. The initial full-report job waits briefly so in-flight answer reviews can finish and avoid duplicate provider work. Provider text replaces local guidance only after it passes saved-answer checks and is persisted. Failed jobs remain visible with saved feedback; `feedback:requeue-stale` automatically recovers abandoned or failed reviews up to a bounded attempt count and audits older verified reports for stale validation. After repairing credentials or a model setting, an operator can run `php artisan feedback:requeue-stale --reset-config-failures --limit=50` to recover terminal configuration failures. After deploying a review-code fix or restoring provider access, run `php artisan feedback:requeue-stale --reset-review-failures --limit=50` to retry terminal review failures without resetting credential or model failures. Both reset options require an explicit operator command; the scheduler does not reset exhausted attempts automatically. The AI Feedback Review page offers a retry button when the provider review fails. Run a database or Redis queue worker and the Laravel scheduler in every deployment. Dokploy's `docker-start.sh` starts both by default, and `RUN_MIGRATIONS_ON_START=true` applies the preview tables. A sync queue is routed to the database for these jobs, so a worker must still be running. Provider calls use `AI_FEEDBACK_REVIEW_REFRESH_*` limits, independent of the interview HTTP request.

For local development on Windows/Laragon, set `QUEUE_CONNECTION=database` and keep this one worker command running in a separate terminal while you interview. It handles both answer reviews and the session summary; stop it with Ctrl+C when finished:

```powershell
php artisan queue:work database --queue=review-answers,default --sleep=1 --tries=3 --timeout=190 --backoff=5
```

For automatic recovery of stalled or failed provider reviews, also run `php artisan schedule:work` in another terminal. The saved local preview can appear immediately while the queue worker makes real provider calls.

On Dokploy, set `AI_DETAILED_REVIEW_MAX_PROVIDERS=0` to let the review cascade try every configured provider when one response fails validation. Redeploy after changing this Compose environment value because Laravel caches configuration. The smoke command should then list all configured providers; add `--show-rejected` to inspect synthetic rejected feedback fields.

Run `php artisan ai:smoke-detailed-feedback --answer-only --prepared-summary` with configured provider keys to check both provider calls using a synthetic answer. `--provider=openai` tests one provider. The saved-answer persistence gate is covered by the review integration tests. A passing smoke check verifies the current API response only; provider quotas, network access, and response quality can change later. On Dokploy, set the API keys in the Compose environment editor and redeploy; the image excludes your local `.env`, and Laravel caches configuration at startup. The default `AI_FEEDBACK_MAX_OUTPUT_TOKENS=16384` fits the default Dokploy `gpt-4o-mini` model; higher configured values are capped for known model limits.

Local and hosted scoring share action/result checks: dates and team sizes do not establish an outcome, and a hypothetical plan is not a completed behavioral example. Qualitative and unsuccessful outcomes still count as reported evidence. Provider numeric claims must preserve quantities and units from the answer. AI Feedback Review refreshes compare a locked input fingerprint before saving, so an in-flight API response cannot overwrite feedback after its answer or question changed. Displayed evidence excerpts are also checked against the saved answer.

Learning Game provider feedback is narrative enrichment only. The deterministic game rubric remains authoritative for scores, pass/fail, XP, and progression; provider score fields are ignored, and any provider, validation, or persistence failure preserves the deterministic scorecard and coaching fallback.

The 95-100 reliability settings are validation targets for required safeguards, not a guarantee of 95-100% empirical accuracy. Measure any accuracy claim on a consented, representative, human-reviewed evaluation set, including supported roles, question types, languages, accents, and response modes, and continue monitoring evidence errors, score calibration, fallback rate, and provider drift.

The `AI_VOICE_ANALYSIS_*` values are reserved for hosted voice-analysis tuning. Current voice recording, transcription, and delivery coaching behavior is controlled by the transcription, TTS, and feedback settings below.

### HR Question Recommendation Pipeline

SpeakReady can recommend mock interview questions from the private HR question
dataset with this flow:

```text
HR Interview Dataset
Data Cleaning
Role + Category + Difficulty Processing
Sentence-BERT Encoding
Question Embedding Database
Similarity Matching
Recommended Interview Question
SpeakReady AI Mock Interview
```

First normalize the uploaded HR archive into the private question bank:

```bash
python scripts/prepare_question_bank_from_archive.py --archive="C:\path\to\archive.zip"
```

Install the Sentence-BERT runtime, then build the private embedding database:

```bash
python -m pip install -r requirements-question-recommender.txt
php artisan ai:build-question-embedding-index
```

The default embedding index is stored at:

```text
storage/app/private/datasets/embeddings/questions/latest/question_embeddings.json
```

When that index exists, mock interviews use it for source-backed similarity
matching before falling back to the ordered question bank. For CI or machines
without ML packages, use `--backend=lexical_hash` only as a smoke-test backend.

The optional trained question reranker is fail-closed. It runs only when its
`validation_metrics.json` proves evaluation on a held-out set with at least 200
examples and precision@5 of at least 0.95. The validation file must also bind
the evidence to the exact `model.safetensors` file by SHA-256, so stale metrics
from an older model cannot enable a replacement model. Without that evidence,
SpeakReady keeps the source-backed Sentence-BERT ordering instead of trusting
an unvalidated classifier. The required validation artifact shape is:

```json
{
  "schema_version": 1,
  "data_split": "held_out",
  "evaluation_examples": 500,
  "model_sha256": "<sha256-of-model.safetensors>",
  "metrics": { "precision_at_5": 0.97 }
}
```

### Local Feedback Model Training

SpeakReady can train a private local feedback scoring model from reviewed interview answers. This is meant for answer scoring and coaching support, not question generation or general chat.

Export approved/archived answers with an explicit `verified_scores` audit event into JSONL:

```bash
php artisan ai:export-feedback-training
```

Train the model inside the app:

```bash
php artisan ai:train-feedback-model
```

The default model artifact is stored privately at:

```text
storage/app/private/models/feedback/latest/model.json
```

The admin verification form directly checks clarity, relevance, and grammar.
The exported overall score is partly derived from session professionalism, and
professionalism and STAR can still come from automated scoring. Each export row
records exactly which score fields were verified; a status change to approved or
archived alone does not make an answer a reviewed training label. Use
`--include-unreviewed` only when inspecting or testing these other rows.

The trainer writes a schema v3 artifact with richer text/context features,
sparse feature scaling, small-data confidence shrinkage, a deterministic
group-aware holdout split, per-score MAE/RMSE/tolerance metrics, label-origin
provenance, and a lightweight ensemble for larger datasets. The predictor
remains compatible with older artifacts, but the runtime will not use an old
or unvalidated artifact when the production validation gate is enabled.

The trained local model remains available for training and other explicitly local workflows. Ordinary completed interviews show evidence-based local feedback while they await a validated hosted provider review:

```env
LOCAL_FEEDBACK_MODEL_ENABLED=true
LOCAL_FEEDBACK_MODEL_REQUIRE_VALIDATION=true
LOCAL_FEEDBACK_MODEL_VALIDATION_FRACTION=0.20
LOCAL_FEEDBACK_MODEL_MIN_VALIDATION_EXAMPLES=100
LOCAL_FEEDBACK_MODEL_MAX_VALIDATION_MAE=5
LOCAL_FEEDBACK_MODEL_MIN_WITHIN_10_RATE=0.95
LOCAL_FEEDBACK_MODEL_MIN_VALIDATION_SKILL=0.10
LOCAL_FEEDBACK_MODEL_MIN_HUMAN_REVIEWED_RATIO=1.0
AI_FEEDBACK_PROVIDER_PRIORITY=openai,gemini,groq,cohere
```

These thresholds mean that every score field needs at least 100 held-out
examples, at least 95% of held-out predictions must be within 10 points of the
reviewed label, the worst field MAE must be at most 5, and every score field
must have an independently human-scored label. Every score model must also
beat a mean-label baseline by at least 10%. The current admin form verifies
only three of the six output scores, so its exports cannot pass the production
gate until a full score-labeling workflow and independent evaluation are added.
Synthetic bootstrap data can exercise the pipeline but cannot make a model
production-ready.

Automatic retraining can run through Laravel's scheduler. It exports reviewed labels first, compares the dataset checksum with the current model, and trains when the labels changed or the current artifact fails the production gate:

```env
LOCAL_FEEDBACK_MODEL_AUTO_TRAIN=true
LOCAL_FEEDBACK_MODEL_AUTO_TRAIN_TIME=02:30
LOCAL_FEEDBACK_MODEL_AUTO_TRAIN_MIN_EXAMPLES=500
LOCAL_FEEDBACK_MODEL_AUTO_TRAIN_EPOCHS=80
```

Run the automatic check manually:

```bash
php artisan ai:auto-train-feedback-model
```

For production auto training, make sure Laravel's scheduler runs every minute through cron or a worker process:

```bash
php artisan schedule:run
```

Once all six score fields can be independently rated, use at least 500 fully
rated answers so a 20% group-aware split can provide the minimum 100
independent validation answers before real scoring is considered.
Passing `--force` saves a smoke-test artifact, but the runtime quality gate will
still refuse to use it if validation or provenance checks fail. A failed forced
artifact is redirected to the private `models/feedback/smoke` directory rather
than replacing the configured production model:

```bash
php artisan ai:train-feedback-model --force
```

### Measuring AI Accuracy With Human Labels

Use consented, independently reviewed examples that were not used to tune the
model or prompts. Compare providers on the same cases, and inspect each language,
role, and response mode as well as the overall result. The existing simulated
feedback dataset and automated provider checks are diagnostic proxies, not
human ground truth.

For speech, save a UTF-8 CSV with
`language,reference,hypothesis,reference_provenance,reference_review_id`.
Set `reference_provenance` to `human_verified` only when a reviewer checked the
audio. Optional columns are `provider`, `critical_names`, `critical_numbers`,
and `latency_ms`; separate critical phrases with `|`. Then run:

```bash
python scripts/evaluate_transcriptions.py labeled_transcripts.csv --output asr_report.json
```

This reports corpus word and character error rates, empty results, critical
name/number recall, and p95 latency by language and provider. It compares saved
text offline; it does not call an ASR API or verify reviewer identity.

For provider questions, feedback, and local readiness scoring, create a JSONL file with one
held-out, human-reviewed case per line. Each case needs a unique `case_id`,
`split: "held_out"`, `label_origin: "human_reviewed"`, a `review_id`, and named
`predictions`. It also needs human `expected` scores or a readiness band, or a
human correctness judgment of the provider text. Optional
`language`, `role`, and `response_mode` fields support subgroup checks. An optional
`feedback_correct` or `question_correct` boolean on a prediction records a
human judgment of its written feedback or generated question. For a review of
text quality alone, use `"expected":{}` with at least one such judgment. For
example (illustrative values only):

```json
{"case_id":"case-001","split":"held_out","label_origin":"human_reviewed","review_id":"review-001","language":"English","role":"Customer Service Representative","expected":{"score":82,"clarity_score":80,"readiness_band":"Ready for Simulation"},"predictions":{"openai":{"score":78,"clarity_score":83,"feedback_correct":true},"local":{"score":70,"clarity_score":76}}}
```

```bash
python scripts/evaluate_scoring_accuracy.py --input labeled_scores.jsonl
```

The report gives score MAE, the fraction within 10 points, prediction coverage,
readiness-band confusion, and reviewed feedback and question correctness by provider, with
language, role, and response-mode breakdowns. `--allow-proxy` keeps synthetic or training cases
in a separate diagnostic section. Neither evaluator releases example text in
its aggregate report or establishes that the supplied labels were truly human
reviewed; retain the review records and inspect the sampling before making an
accuracy claim.

### Speech, Transcription, And Voice Analysis

Browser live captions are used first for real-time interview transcription where supported. OpenAI/Gemini transcription can be configured as a cloud fallback when browser speech recognition is unavailable or fails. Cloud fallback availability still depends on provider API quotas.

For Interview Voice and Hybrid modes, and for Learning Game recorded Hybrid answers, live captions are previews only. Stop/Submit sends the complete recording once through the configured transcription chain, and the returned transcript is bound to the exact user, session, question, audio bytes, and transcript with a short-lived encrypted proof. Hybrid edits remain the written answer while the audio-bound server transcript remains separate delivery evidence. If the proof is missing, expired, or changed, the server retranscribes the uploaded recording instead of trusting browser text. Empty provider results continue to the next provider, malformed structured fallback output is rejected, and server-owned retries share one bounded total time budget. Every cloud provider receives a protected slice of that budget; a retry is allowed only from time still left in the same slice. Cloud transcription retains priority; when local speech is enabled, `AI_TRANSCRIPTION_LOCAL_FALLBACK_RESERVE_SECONDS` protects a bounded tail of that same budget for high-confidence local ASR. Live chunks and finish-time batch recovery defer the costly local pronunciation/alignment pipeline, and all recordings recovered during one finish request share the bounded `AI_TRANSCRIPTION_FINISH_RECOVERY_TIMEOUT` window. The server clamps its deadline below the matching browser request timeout, leaving five seconds for response transport and handling. `transcription_verified` means that this encrypted binding was verified; it does not mean that every transcribed word was independently proven correct.

No speech provider can guarantee 100% accuracy for every accent, language mix, microphone, or noise condition. Validate the deployment with consented, representative English, Filipino/Tagalog, Cebuano/Bisaya, and code-switched recordings and track word error rate, critical names/numbers, empty results, and p95 latency before claiming a percentage.

```env
OPENAI_API_KEY=
AI_TRANSCRIPTION_PROVIDER_PRIORITY=openai,gemini
AI_TRANSCRIBE_RATE_LIMIT_PER_MINUTE=20
OPENAI_TRANSCRIPTION_MODEL=gpt-transcribe
GEMINI_TRANSCRIPTION_MODEL=gemini-3.5-flash-lite
AI_TRANSCRIPTION_TIMEOUT=90
AI_TRANSCRIPTION_CONNECT_TIMEOUT=10
AI_TRANSCRIPTION_HTTP_ATTEMPTS=3
AI_TRANSCRIPTION_RETRY_DELAY_MS=500
AI_TRANSCRIPTION_TOTAL_TIMEOUT=105
AI_TRANSCRIPTION_FINISH_RECOVERY_TIMEOUT=20
AI_TRANSCRIPTION_LOCAL_FALLBACK_RESERVE_SECONDS=20
AI_TRANSCRIPTION_CHUNKING_STRATEGY=auto
AI_TRANSCRIPTION_GEMINI_MAX_OUTPUT_TOKENS=8192
AI_TRANSCRIPTION_RECORDING_BITRATE=128000
AI_TRANSCRIPTION_CHUNK_MS=8000
AI_TRANSCRIPTION_MOBILE_CHUNK_MS=10000
AI_TRANSCRIPTION_DRAIN_TIMEOUT_MS=20000
AI_TRANSCRIPTION_REQUEST_TIMEOUT_MS=30000
AI_TRANSCRIPTION_FULL_REQUEST_TIMEOUT_MS=120000
AI_TRANSCRIPTION_MAX_IN_FLIGHT=2
AI_TRANSCRIPTION_RATE_LIMIT_COOLDOWN_SECONDS=90
AI_TRANSCRIPTION_PROOF_TTL_SECONDS=1800
FFPROBE_COMMAND=ffprobe
AI_VOICE_ANALYSIS_TIMEOUT=12
AI_VOICE_ANALYSIS_MAX_PROVIDERS=2
AI_VOICE_ANALYSIS_HTTP_ATTEMPTS=1
AI_INTERVIEW_TTS_ENABLED=true
AI_TTS_ENABLED=false
AI_TTS_PROVIDER=openai,gemini,elevenlabs
AI_TTS_TIMEOUT=30
OPENAI_TTS_MODEL=gpt-4o-mini-tts
OPENAI_TTS_VOICE=nova
OPENAI_TTS_SPEED=0.90
GEMINI_TTS_MODEL=gemini-3.1-flash-tts-preview
GEMINI_TTS_VOICE=Leda
GEMINI_TTS_STYLE="Say in a warm, clear, professional female interviewer voice with natural English pronunciation and medium, measured pacing"
ELEVENLABS_TTS_MODEL=eleven_multilingual_v2
ELEVENLABS_TTS_VOICE_ID=21m00Tcm4TlvDq8ikWAM
ELEVENLABS_TTS_SPEED=0.90
```

Voice previews and new interview sessions request OpenAI speech only. Each of the six interviewers has a distinct OpenAI voice; the model and voice stay fixed for a session's questions, repeats, and closing speech. Active sessions previously pinned to Gemini or ElevenLabs switch to their avatar's OpenAI voice on their next successful OpenAI speech request. If server audio fails during an interview, the device's speech voice takes over when supported and the question remains readable.

`AI_INTERVIEW_TTS_ENABLED=true` enables interview speech independently of `AI_TTS_ENABLED`. Configure a valid OpenAI speech API key in Dokploy or an active OpenAI provider in the application, then redeploy so Laravel loads the updated configuration. An active OpenAI provider record takes precedence over `OPENAI_API_KEY`; if speech returns HTTP 401 or 403, check that active key and its Speech API access. Healthy chat requests alone do not confirm speech access. `AI_TTS_PROVIDER` and the Gemini and ElevenLabs TTS settings apply to onboarding and game speech, not interviewer audio. `OPENAI_TTS_VOICE` is also used outside the interview; interviewer avatar voices are selected by the application. The current OpenAI Speech API model, `gpt-4o-mini-tts`, is [scheduled to shut down on January 6, 2027](https://developers.openai.com/api/docs/guides/text-to-speech); migrate it before then.

Optional local speech assessment:

```env
LOCAL_SPEECH_ENABLED=false
LOCAL_SPEECH_PYTHON=python
LOCAL_SPEECH_SCRIPT=scripts/local_speech_assess.py
LOCAL_SPEECH_TIMEOUT=90
LOCAL_ASR_BACKEND=whisper
LOCAL_ASR_MODEL=base
LOCAL_ASR_DEVICE=auto
LOCAL_PRONUNCIATION_BACKEND=ctc
LOCAL_PRONUNCIATION_MODEL=facebook/wav2vec2-base-960h
LOCAL_ALIGNMENT_BACKEND=mfa
MFA_COMMAND=mfa
MFA_DICTIONARY=
MFA_ACOUSTIC_MODEL=
FFMPEG_COMMAND=ffmpeg
LOCAL_GOP_BACKEND=mfa
LOCAL_GOP_COMMAND=
LOCAL_PRONUNCIATION_REQUIRE_TRUE_GOP=true
LOCAL_SPEECH_MIN_TRANSCRIPT_CONFIDENCE=60
LOCAL_SPEECH_MIN_SCORING_RELIABILITY=80
```

Install the selected Python tools first. If `LOCAL_GOP_COMMAND` is not configured,
the app does not invent a true GOP score. CTC transcript agreement remains
available as limited coaching evidence, but it is not saved as a pronunciation
score. Local ASR is accepted as a fallback transcript only when the backend
reports the configured minimum confidence. A pronunciation score is exposed
only for measured true-GOP output whose combined speech evidence passes the
configured reliability threshold.

## Container Deployment

This repository includes `Dockerfile`, `nginx.conf`, and `docker-start.sh`.

Recommended container settings:

- Start command: handled by the Docker `CMD` when using the included Dockerfile
- Public port: `$PORT`, defaulting to `80`
- Database: configure `DATABASE_URL` or the standard `DB_*` variables
- `APP_URL` set to your production domain
- `APP_ENV=production`
- `APP_DEBUG=false`
- `SESSION_SECURE_COOKIE=true`
- `CACHE_DRIVER=database`
- `QUEUE_CONNECTION=database`
- `SESSION_DRIVER=database`

Optional peer/instructor review videos are limited to 50 MiB per file by Laravel. The included container allows 55 MiB PHP file uploads and 60 MiB multipart requests through PHP and Nginx; any upstream proxy must also allow at least 60 MiB. The image includes `ffprobe` (from FFmpeg) to measure video duration for time-coded feedback validation.

On startup, `docker-start.sh`:

- Creates required storage and cache directories.
- Validates required production environment values and infers `DB_CONNECTION` from `DATABASE_URL` when possible.
- Clears stale Laravel caches.
- Starts PHP-FPM and Nginx behind a maintenance gate, then runs migrations and repairs runtime schemas for AI providers, voice sessions, questions, interview answers, scores, feedback, and game tables.
- Removes the maintenance gate only after all required startup work succeeds. `STARTUP_MAINTENANCE_FAIL_OPEN` defaults to `false`; set it to `true` only as an emergency override.
- Runs the idempotent admin account seeder when `RUN_DATABASE_SEEDERS=true` (the container default). A fresh production database requires `ADMIN_PASSWORD`; set `RUN_DATABASE_SEEDERS=false` only when the administrator is provisioned separately.
- Links storage and rebuilds optimized caches.
- Runs the queue worker and scheduler in restart loops and writes heartbeat files for operational health checks.

The container health check calls Laravel's `GET /up` readiness endpoint. It returns `200` only when the supported PHP runtime, Laravel boot, startup-maintenance state, writable storage, configured queue/scheduler heartbeats, and a live database query are healthy; otherwise it returns `503`. External AI, mail, and push providers do not block readiness.

Read the JSON body as well as the HTTP status. A `200` response with `"status":"degraded"` and `"failed_jobs":false` means the number of recent failed queue jobs exceeds the monitoring limit. It does not identify which jobs failed or prove an AI provider failure. In the Dokploy app terminal, inspect `php artisan queue:failed` and the app logs, then run `php artisan ai:smoke-detailed-feedback --provider=openai` (or another configured provider) to test provider access and response validation. Once the cause is fixed, `php artisan feedback:requeue-stale --limit=50` can recover eligible interview reviews.

Queue and scheduler monitoring defaults are:

```env
QUEUE_HEALTHCHECK_ENABLED=true
QUEUE_HEARTBEAT_MAX_AGE_SECONDS=420
QUEUE_WORKER_MAX_TIME=240
QUEUE_REVIEW_ANSWER_WORKERS=2
QUEUE_REVIEW_ANSWER_HEALTHCHECK_ENABLED=true
SCHEDULER_HEALTHCHECK_ENABLED=true
SCHEDULER_HEARTBEAT_MAX_AGE_SECONDS=180
```

Set `QUEUE_HEALTHCHECK_ENABLED=false` when `QUEUE_CONNECTION=sync` or `null`. The readiness controller also automatically ignores the queue heartbeat for those two drivers.

### Backups and restores

The Compose `backup` service creates a transactionally consistent MariaDB dump plus a storage archive every 24 hours. Each timestamped backup includes SHA-256 checksums and a manifest in the `speakready_backups` volume. `BACKUP_INTERVAL_SECONDS` and `BACKUP_RETENTION_DAYS` control the schedule and local retention.

A Docker volume is not an off-host backup. Replicate `speakready_backups` to encrypted object storage or another host, monitor the backup container logs, and perform a restore drill after deployment changes. To restore, stop application traffic, mount the selected backup and target storage into a MariaDB client container, then run:

```bash
RESTORE_CONFIRM=restore-speakready \
RESTORE_STORAGE_PATH=/restore/storage \
DB_HOST=db DB_DATABASE=speakready_ai DB_USERNAME=speakready DB_PASSWORD='...' \
sh ./scripts/restore-backup.sh /backups/20261029T120000Z
```

The restore script verifies checksums and refuses to run without the explicit confirmation value or a fresh, empty staging storage directory. Swap the restored storage volume into place only after validation; do not overlay a live volume. Re-run migrations and `/up` checks before reopening traffic. Define recovery objectives for the deployment; with the defaults, the maximum planned data-loss window is 24 hours.

Optional production maintenance:

```env
REPAIR_FEEDBACK_ON_START=true
REPAIR_FEEDBACK_LIMIT=250
```

Use this only when older completed interviews need feedback coaching backfill during startup.

### Dokploy deployment

Use Dokploy's Docker Compose service for this repository:

```text
Provider: GitHub
Repository: jonhrogielmades/speakready_ai
Branch: main
Compose Path: ./docker-compose.yml
Compose Type: Docker Compose, not Stack
Auto Deploy: enable this only for direct Dokploy deployments; GitHub Actions also triggers Dokploy after passing checks
```

In Dokploy, paste the values from `dokploy.env.example` into the Docker Compose environment editor, then replace every `CHANGE_ME_*` value with production secrets. Keep `APP_KEY`, `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `APP_URL`, `SESSION_DOMAIN`, and any AI/mail/OAuth keys stable between deploys.

The `app` service sets `pull_policy: build`, so each Dokploy deploy rebuilds the image from the freshly cloned GitHub commit. If you override Dokploy's advanced command, include build and orphan cleanup flags:

```text
compose -p speakready-ai -f docker-compose.yml up -d --build --remove-orphans
```

The workflow validates Composer metadata and PHP syntax, PHP and frontend dependency audits, frontend contract checks, every unit and feature test in isolated processes, a fresh MariaDB migration, and the production frontend build on every push to `main`. After both `quality` and `schema-mariadb` pass, it automatically triggers Dokploy and verifies the live application. A failed check skips deployment; inspect that push's GitHub Actions run before troubleshooting Dokploy. Direct Dokploy Auto Deploy can be left disabled when this gated GitHub Actions path is used, avoiding duplicate rollouts. `workflow_dispatch` also runs the checks and deployment when a manual rerun is needed. Configure either `DOKPLOY_WEBHOOK_URL`, or all three API secrets: `DOKPLOY_URL`, `DOKPLOY_API_KEY`, and `DOKPLOY_COMPOSE_ID`. Set `DEPLOY_HEALTHCHECK_URL` when the public readiness URL is not `https://speakreadyai.online/up`. Deployment verification waits for three consecutive healthy responses with the current review asset.

Startup readiness files are deliberately stored under `/tmp/speakready` inside each app container. Never move them into the shared `speakready_storage` volume: a new container would otherwise put the still-serving container into maintenance during a rollout. Standard Docker Compose replacement can still have a brief stop/start cutover; true start-first zero-downtime deployment requires a Dokploy Application/Swarm health check and update policy (or an equivalent blue/green setup).

If post-deploy verification fails, keep traffic on the last healthy container when the platform supports rolling updates. Otherwise, redeploy the previous known-good commit from Dokploy without selecting fresh volumes. Never use a volume reset as an application rollback. Verify `/up`, login, and one non-destructive interview page before considering recovery complete.

## Useful Artisan Commands

```bash
php artisan datasets:check
php artisan app:ensure-ai-provider-schema --force --create-missing
php artisan app:ensure-voice-schema --force --create-missing
php artisan app:ensure-question-schema --force --create-missing
php artisan app:ensure-interview-answer-schema --force --create-missing
php artisan app:ensure-score-schema --force --create-missing
php artisan app:ensure-feedback-schema --force --create-missing
php artisan app:ensure-game-schema --force
php artisan app:normalize-id-sequences --force
php artisan app:repair-feedback-coaching --limit=250
php artisan ai:export-feedback-training
php artisan ai:train-feedback-model
php artisan ai:auto-train-feedback-model
```

## Testing

Run the feature test suite:

```bash
php artisan test
```

Run a focused test file:

```bash
php artisan test tests/Feature/RouteIntegrityTest.php
```

Run Laravel-aware static analysis:

```bash
composer analyse
```

PHPStan runs at level 5 across the application, configuration, factories, seeders, and routes. Existing legacy findings are recorded in `phpstan-baseline.neon`; do not add new findings to the baseline when changing code. CI fails on any new unbaselined issue.

The current feature tests cover authentication, password reset, route integrity, page smoke checks, mobile layout behavior, landing stats, admin flows, AI provider schema repair, question/voice schema repair, interview security, learning game guidance, progress/report accuracy, user utilities, and hardening paths.

## Troubleshooting

- `500 Server Error`: check `.env`, generate `APP_KEY`, verify database credentials, run migrations, then run `php artisan optimize:clear`.
- CSS or JavaScript missing: run `npm install`, then `npm run dev` for local work or `npm run build` for production.
- Uploaded files or audio are not loading: run `php artisan storage:link`.
- Login or session problems in production: verify `APP_URL`, HTTPS, `SESSION_SECURE_COOKIE`, and cache state.
- Google login fails: verify Google OAuth credentials and callback URL.
- Password recovery shows a database-readiness error: run `php artisan migrate --force` against the production database, keep `RUN_MIGRATIONS_ON_START=true`, and redeploy. The recovery-code columns must exist on `users`.
- Password recovery shows a delivery error: verify `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, and `MAIL_FROM_ADDRESS`; Gmail requires a Google App Password. If SMTP is blocked, configure Brevo with a verified sender instead.
- Password reset emails do not send: check mail credentials; if your host blocks SMTP, use an HTTPS/API mail provider instead.
- AI features return fallback messages: configure at least one provider API key and check provider priority values.
- Speech analysis is incomplete: configure OpenAI transcription or enable and install the local speech pipeline tools.
- Database host cannot resolve: use the full `DATABASE_URL` or verify the standard `DB_*` variables for your hosting provider.
- Schema drift after deployment: run the relevant `app:ensure-*` command or redeploy so `docker-start.sh` runs maintenance.

## Notes For Maintainers

- `mobile_view()` selects `desktop.*` or `mobile.*` Blade templates based on request device attributes.
- Guest layout CSS was moved into dedicated desktop/mobile CSS files to keep guest Blade layouts smaller and easier to maintain.
- Legal pages share `resources/views/legal/show.blade.php` and are populated by `LegalPageController`.
- Legacy game tables remain for optional job interview challenges, but candidate-facing scope should stay focused on job interviews.
- Contact messages are saved to the database before email is attempted, so support requests are not lost if SMTP fails.
- Temporary Codex audit and browser profile folders are ignored by Git and should not be committed.
