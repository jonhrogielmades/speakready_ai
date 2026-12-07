@php
 $answerText = trim((string) ($answer->answer_text ?? ''));
 $hasVoiceRecording = trim((string) ($answer->voice_recording_path ?? '')) !== '';
 $hasVoiceEvidence = trim((string) ($answer->delivery_transcript ?? '')) !== '';
 $isVoiceModeAnswer = strtolower((string) ($answer->response_mode ?? '')) === 'voice' && $hasVoiceRecording;
 $isVoiceOnlyAnswer = $isVoiceModeAnswer && $answerText === '';
 $reviewEndedEarly = (bool) ($sessionEndedEarly ?? false);
 $providerReviewVerified = (bool) ($providerReviewVerified ?? true);
 $preparedProviderReview = ! $reviewEndedEarly && ! $providerReviewVerified && is_array($preparedProviderReview ?? null)
 ? $preparedProviderReview : null;
 $preparedReviewReady = $preparedProviderReview !== null;
 $answerDisplay = $answerText !== ''
 ? $answerText
 : ($isVoiceOnlyAnswer && $hasVoiceEvidence
 ? ($reviewEndedEarly ? 'Voice answer saved.' : (($providerReviewVerified || $preparedReviewReady) ? 'Voice answer saved. Feedback is based on the saved voice session.' : 'Voice answer saved for AI review.'))
 : ($hasVoiceRecording ? 'Transcript unavailable for the saved voice answer.' : 'No answer text was saved.'));

 $providerReview = $preparedReviewReady ? [
 'feedback_ready' => true,
 'feedback' => $preparedProviderReview['feedback'],
 'possible_answer_ready' => trim((string) $preparedProviderReview['possible_answer']) !== '',
 'possible_answer' => $preparedProviderReview['possible_answer'],
 'skipped' => (bool) $preparedProviderReview['is_skipped'],
 'insufficient' => (bool) $preparedProviderReview['insufficient'] || (bool) $preparedProviderReview['is_too_short'],
 ] : (($reviewEndedEarly || ! $providerReviewVerified) ? [] : app(\App\Services\DetailedFeedbackReviewService::class)
 ->answerReviewProviderState($answer, (bool) ($reviewInputsStale ?? false)));
 if (($providerOnlyReview ?? false) && ($providerReview['source'] ?? null) === 'local_fallback') {
     $providerReview = [];
 }
 $feedbackReady = (bool) ($providerReview['feedback_ready'] ?? false);
 $possibleAnswerReady = (bool) ($providerReview['possible_answer_ready'] ?? false);
 $sampleAnswersEnabled = \App\Support\SystemSettings::enabled('aic_sample', true);
 $answerWasSkipped = (bool) ($providerReview['skipped'] ?? false);
 $possibleAnswerNeedsMoreDetail = $feedbackReady && (bool) ($providerReview['insufficient'] ?? false);
 $awaitingProviderReview = ! $reviewEndedEarly && ! $providerReviewVerified && ! $preparedReviewReady;
 $feedbackText = $feedbackReady
 ? $providerReview['feedback']
 : ($hasVoiceRecording && ! $hasVoiceEvidence && $answerText === ''
 ? 'A saved transcript is needed before feedback can review this voice answer.'
 : (($providerReviewStatus ?? null) === 'failed'
 ? 'AI provider feedback is unavailable for this question right now. Retry the AI review.'
 : 'AI provider feedback is not ready for this question yet.'));
 $possibleAnswer = $possibleAnswerReady
 ? $providerReview['possible_answer']
 : ($answerWasSkipped || (bool) ($answer->is_skipped ?? false)
 ? 'No possible answer is generated for an unanswered question.'
 : ($possibleAnswerNeedsMoreDetail
 ? 'There is not enough answer detail to create a grounded possible answer.'
 : (($providerReviewStatus ?? null) === 'failed'
 ? 'An AI provider possible answer is unavailable right now. Retry the AI review.'
 : 'An AI provider possible answer is not ready for this question yet.')));
@endphp

<div class="review-answer-simple review-answer-minimal">
 @if($reviewEndedEarly || $awaitingProviderReview || $preparedReviewReady)
 <div class="early-ended-answer-note" role="note">
 <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
 <span>{{ $reviewEndedEarly
 ? 'This answer was saved, but it was not assessed because the interview ended early.'
 : ($preparedReviewReady
 ? 'AI provider feedback for this answer is ready. The full interview report is still being prepared.'
 : (($providerReviewStatus ?? null) === 'failed'
 ? 'This answer was saved. AI provider feedback is unavailable right now. You can retry the AI review.'
 : 'This answer was saved. AI provider feedback is being prepared.')) }}</span>
 </div>
 @endif
 <div class="review-answer-example-grid">
 <section class="review-answer-section-wide">
 <span>Your Answer</span>
 @if($isVoiceModeAnswer)
 @include('shared.partials.interview-answer-voice-recording', ['answer' => $answer, 'providerReviewVerified' => $providerReviewVerified || $preparedReviewReady])
 @else
 <p>{{ $answerDisplay }}</p>
 @endif
 @if(! $reviewEndedEarly)
 <div class="review-possible-answer-action">
 @if($possibleAnswerReady && ($providerReviewVerified || $preparedReviewReady) && $sampleAnswersEnabled)
 <form method="GET" action="{{ route('user.coach') }}">
 <input type="hidden" name="review_intent" value="possible_answer">
 <input type="hidden" name="review_answer_id" value="{{ $answer->id }}">
 <button type="submit" class="review-possible-answer-button" aria-label="Ask AI Coach about a possible answer for this question">
 <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Possible Answer
 </button>
 </form>
 @elseif($possibleAnswerReady && ! $sampleAnswersEnabled)
 <p class="review-possible-answer-status" role="status">Possible answers are currently disabled by the administrator.</p>
 @else
 <p class="review-possible-answer-status" @if(! $possibleAnswerNeedsMoreDetail && ! $answerWasSkipped) role="status" @endif>{{ $possibleAnswer }}</p>
 @endif
 </div>
 @endif
 </section>
 </div>
 @if(! $reviewEndedEarly)
 <div class="review-answer-details">
 <section class="review-answer-section review-answer-feedback-section">
 <h3 class="review-answer-section-title"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i>Feedback</h3>
 <p @if(!$feedbackReady) role="status" @endif>{{ $feedbackText }}</p>
 </section>
 </div>
 @endif

 @if(($sessionRecord->status ?? null) === 'completed'
 && ! ($sessionRecord->game_level_id ?? null)
 && $answer instanceof \App\Models\InterviewAnswer
 && \App\Services\QuestionIntentService::starApplicable($answer->question))
 @include('shared.partials.interview-star-self-assessment', ['answer' => $answer])
 @endif

 @if(($sessionRecord->status ?? null) === 'completed' && trim((string) ($answer->question->exemplar_answer ?? '')) !== '')
 <section class="mt-3 p-3" style="background:var(--sf);border:1px solid var(--bd);border-radius:12px;">
 <h6 style="color:var(--tx3);font-size:.8rem;text-transform:uppercase;">Question bank model exemplar</h6>
 <p style="color:var(--tx);font-size:.9rem;white-space:pre-wrap;margin:0;">{{ $answer->question->exemplar_answer }}</p>
 <small style="color:var(--tx3);">Illustrative answer for practice. It is separate from your answer and was not used as evidence of what you said.</small>
 </section>
 @endif
</div>
