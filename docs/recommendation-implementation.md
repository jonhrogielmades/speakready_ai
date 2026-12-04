# Recommendation implementation and validation

Updated 5 December 2026. This document describes software changes in the current
workspace. It does not certify a deployed system or invent student-study results.

| Recommendation | Implementation | Evidence still needed |
| --- | --- | --- |
| Structured mock interview and audio feedback framing | Landing/setup copy explains measured delivery; scores carry formative-use wording. | Review deployed desktop/mobile screens with students. |
| Reproducible grading | Supported grading calls request temperature zero. Models that reject that parameter retain compatible requests. | Run the same-audio stability protocol for each configured model; temperature zero is not a guarantee of identical outputs. |
| Baseline and post-test cohort study | Admin enrollment and fixed protocol, student confidence responses, comparable paired interview measurements, and cohort reports. | Real consenting graduating-student pre/post observations; report sample sizes and missing pairs. Software alone cannot establish improvement. |
| Audio compression and cache | Compressed browser recording, bounded local pending-audio recovery, private short-lived server upload references, and cleanup. | Measure actual bandwidth reduction. Commercial transcription/feedback providers still incur their normal costs. |
| Visible score disclaimer | Shared notice on principal score surfaces explains formative use and no employment/result guarantee. | Confirm the deployed build includes these templates. |
| CV-tailored questions | PDF/DOCX/TXT upload, bounded text extraction, education context, and untrusted-data handling in question prompts. | Text-based PDFs need Poppler; scanned image PDFs require the user to provide readable text. |
| Video alongside transcript | Owner/invited reviewer views show the answer transcript beside the private video. | Browser/device checks with actual recordings; do not interpret transcript timestamps as measured video alignment. |
| Thirty concurrent audio streams | Authenticated paced-upload harness, response validation, percentile/error reporting, explicit pass gates. | Run on the representative deployment with 30 distinct test users and consented audio; retain server monitoring and result JSON. |

## Activate the changes

From the project in a Laragon terminal with PHP available:

```sh
php artisan migrate --path=database/migrations/2026_12_02_000000_create_interview_human_reviews.php --path=database/migrations/2026_12_05_000000_create_communication_study_tables.php
php artisan view:clear
```

The existing Laragon MySQL service was started on loopback and both migrations
were applied successfully to the local `speakready_ai` database. A MySQL index
name-length issue in the video review migration was corrected and the interrupted
migration resumed without deleting data. Other pending migrations were not run.
The commands above are for activating these features on another deployment;
production deployment has not been performed.

Keep Laravel's scheduler running. `privacy:prune-pending-voice` is scheduled
every ten minutes. Upload references are private, bound to the original user,
session and question, hash checked, and invalid after 30 minutes. Their temporary
files are deleted by that schedule (up to ten additional minutes), by the next
upload's expiry check, or by account deletion. A per-user limit retains at most
12 pending server files and approximately 64 MiB; an evicted reference falls back
to the device's pending recording. Browser recovery retains at most three
recordings and 64 MiB, with a 24-hour expiry checked when the app/cache is used.
Successful submissions, discard actions and sign-out/account-deletion flows
clear relevant device cache entries. Closing the browser does not run a cleanup
job: expired browser entries are removed on subsequent access.

Docker installs `poppler-utils` for PDF extraction. On another host install
`pdftotext` or configure `CV_PDFTOTEXT_BINARY` to its executable. DOCX extraction
requires PHP ZIP and DOM support. Uploaded source CV files are processed
temporarily; the extracted interview context follows existing session retention.

## Validation workflows

- [Thirty-stream test procedure](stress-testing.md)
- [Same-audio score stability procedure](audio_score_stability/README.md)
- Admin cohort setup: `/admin/cohorts`; enrolled student submission: `/cohorts`.

Mocked/fixture tests establish implementation behavior. They cannot establish
external-provider determinism, zero provider cost, student improvement, or
campus deployment capacity. Those claims remain open until the corresponding
measurements are collected.
