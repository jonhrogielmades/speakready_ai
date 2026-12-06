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
 $localPreview = null;
 if (! $reviewEndedEarly && ! $providerReviewVerified && ! $preparedReviewReady) {
     $localAnswer = (bool) ($answer->is_skipped ?? false)
         ? ''
         : ($answerText !== '' ? $answerText : trim((string) ($answer->delivery_transcript ?? '')));
     if ($localAnswer !== '' || (bool) ($answer->is_skipped ?? false)) {
         try {
             $localPreview = $localFeedbackReport['answer_feedback'][(string) $answer->id] ?? null;
             $localPreview ??= \App\Services\AIService::localReviewQuestionFeedback([
                 'id' => $answer->id,
                 'question' => $answer->question->question_text ?? '',
                 'question_type' => $answer->question->type ?? null,
                 'answer' => $localAnswer,
                 'is_skipped' => (bool) ($answer->is_skipped ?? false),
                 'expected_guide' => $answer->question->expected_guide ?? null,
                 'mapped_skills' => $answer->question->mapped_skills ?? [],
                 'response_mode' => $answer->response_mode ?? 'text',
                 'delivery_transcript' => $answer->delivery_transcript ?? '',
             ]);
         } catch (\Throwable $error) {
             \Illuminate\Support\Facades\Log::warning('Local answer preview could not be prepared.', [
                 'answer_id' => $answer->id,
                 'error_type' => $error::class,
             ]);
             $localPreview = null;
         }
     }
 }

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
 $answerWasSkipped = (bool) ($providerReview['skipped'] ?? false);
 $possibleAnswerNeedsMoreDetail = $feedbackReady && (bool) ($providerReview['insufficient'] ?? false);
 $usingLocalPreview = ! $reviewEndedEarly && ! $providerReviewVerified && ! $preparedReviewReady;
 $localFeedback = trim((string) ($localPreview['ai_feedback'] ?? ''));
 $localPossibleAnswer = trim((string) ($localPreview['better_sample_answer'] ?? ''));
 $feedbackText = $feedbackReady
 ? $providerReview['feedback']
 : ($localFeedback !== '' ? $localFeedback
 : ($hasVoiceRecording && ! $hasVoiceEvidence && $answerText === ''
 ? 'A saved transcript is needed before feedback can review this voice answer.'
 : 'Feedback is not ready for this question yet.'));
 $possibleAnswer = $possibleAnswerReady
 ? $providerReview['possible_answer']
 : ($usingLocalPreview && $localPossibleAnswer !== '' ? $localPossibleAnswer
 : ($answerWasSkipped || (bool) ($answer->is_skipped ?? false)
 ? 'No possible answer is generated for an unanswered question.'
 : ($possibleAnswerNeedsMoreDetail || (bool) ($localPreview['is_too_short'] ?? false)
 ? 'There is not enough answer detail to create a grounded possible answer.'
 : 'A possible answer is not available for this question yet.')));
@endphp

<div class="review-answer-simple review-answer-minimal">
 @if($reviewEndedEarly || $usingLocalPreview || $preparedReviewReady)
 <div class="early-ended-answer-note" role="note">
 <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
 <span>{{ $reviewEndedEarly
 ? 'This answer was saved, but it was not assessed because the interview ended early.'
 : ($preparedReviewReady
 ? 'AI provider feedback for this answer is ready. The full interview report is still being prepared.'
 : (($providerReviewStatus ?? null) === 'failed'
 ? 'This answer was saved. Preliminary local feedback is available while the AI provider review is unavailable.'
 : 'This answer was saved. Preliminary local feedback is available while the AI provider review continues.')) }}</span>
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
 </section>
 </div>
 @if(! $reviewEndedEarly)
 <div class="review-answer-details">
 <section class="review-answer-section review-answer-feedback-section">
 <h3 class="review-answer-section-title"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i>Feedback</h3>
 @if($usingLocalPreview && $localFeedback !== '')
 <small>Local feedback preview</small>
 @endif
 <p @if(!$feedbackReady && $localFeedback === '') role="status" @endif>{{ $feedbackText }}</p>
 </section>
 <section class="review-answer-section review-answer-possible-section">
 <h3 class="review-answer-section-title"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Possible Answer</h3>
 @if($usingLocalPreview && $localPossibleAnswer !== '')
 <small>Preliminary local possible answer</small>
 @endif
 <p @if(!$possibleAnswerReady && $localPossibleAnswer === '' && !$possibleAnswerNeedsMoreDetail && !$answerWasSkipped) role="status" @endif>{{ $possibleAnswer }}</p>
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
