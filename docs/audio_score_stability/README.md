# Same-audio score test and retest

This command prepares suggestion 8. A completed experiment requires a consented
interview recording, the exact question it answers, and a configured speech
transcription and detailed-feedback provider. No result is claimed until the
command has actually completed ten valid trials.

```sh
php artisan ai:audio-score-stability path/to/consented-answer.webm \
  --question="Tell me about a time you resolved a customer complaint." \
  --role="Customer Service Representative" \
  --question-type=Behavioral \
  --provider=openai \
  --runs=10
```

The same audio bytes, question, role, and feedback provider are used on every
trial. Each trial independently transcribes the audio and requests one provider
feedback score. Local repair or unverified provider feedback is rejected. The
private JSON report records the audio and transcript SHA-256 hashes, provider
keys, component scores, failures, mean, range, sample variance, and sample standard deviation.
It does not retain audio, transcript text, or feedback narratives.

Structured provider feedback requests now set temperature to 0 when the
configured model accepts that parameter. Models whose APIs reject or do not
support it omit the parameter. Temperature 0 reduces sampling variation but
does not guarantee identical grades: provider model revisions, nondeterministic
inference, speech recognition, prompt changes, and other runtime changes can
still affect scores. The application stores each completed assessment rather
than silently regrading it for display. Run this experiment and inspect its
actual score spread before claiming repeatability.

If the transcript hashes are identical across successful runs, score spread
describes feedback-model stability for that one case. If transcript hashes
differ, the spread also includes speech-recognition variation and must not be
called LLM-only variance. Do not substitute a synthetic or different recording
for the same-audio experiment. Preserve the frozen application revision,
provider configuration, prompt/rubric version, and original consent record
alongside the report outside the repository. Ten runs quantify this one case;
repeat across representative recordings before making general reliability
claims.
