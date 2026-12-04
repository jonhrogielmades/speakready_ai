# Graduating-student communication pre/post study

Run `php artisan migrate` during deployment before opening the cohort pages.

This workflow records a paired communication practice assessment. It does not
claim that the product has improved confidence or delivery until real students
complete both phases and the results are analyzed.

## Workflow

1. An administrator opens `/admin/cohorts`, creates a named graduation-year
   cohort, and freezes the target role, difficulty, question count, question
   types, and voice response mode.
2. The administrator enrolls existing active student accounts by email **before**
   their first protocol interview. Graduation-year membership is assigned by
   the administrator; the application does not independently verify enrollment
   or degree completion.
3. The student opens `/cohorts`, starts a mock interview with the cohort's exact
   settings, completes every question with voice and a verified transcript, and
   submits that completed session as the pre-test. The student enters their own
   current confidence rating from 0 (not confident) to 100 (very confident).
4. After practice, the student repeats the same protocol and submits a later
   completed session as the post-test with a new confidence rating.
5. The administrator opens the cohort report. It counts enrollment, each phase,
   and complete pairs. Mean changes use only complete pairs; unpaired results
   never enter the change calculation.

The application rejects sessions from another account, sessions created before
enrollment, unscored or incomplete sessions, reused sessions, mismatched role,
difficulty, question count, question types or response mode, and post-tests
with a different score version or assessment mode. A post-test must follow its
pre-test. The submitted snapshot includes word count, voice duration, words
per minute, filler candidates per 100 words, possible pauses per minute, and
rubric clarity/readiness scores. Every included answer must have verified
transcription and complete local acoustic measurement. Once submitted, each
phase is locked to preserve the recorded comparison.

## Interpretation

The confidence rating is a direct student response, not a trait inferred from
voice, camera, or AI output. WPM change is descriptive; faster speech is not
automatically better. Filler and pause detection are estimates affected by
transcription quality, recording conditions, and language. Rubric scores can
vary even at temperature 0; freeze the app revision, prompt, provider/model,
rubric, and recording setup during a study. Matching interview settings do not
guarantee equally difficult generated questions. For a formal impact claim,
pre-register outcomes and analysis, use a sufficiently sized cohort and a
comparison design, review consent/privacy requirements, and report uncertainty
and missing data. The report does not predict employment.
