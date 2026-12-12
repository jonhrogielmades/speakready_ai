<?php

namespace App\Support;

use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class FeedbackEvidencePresenter
{
    public static function forSession(?InterviewSession $session): ?object
    {
        if (! $session) {
            return null;
        }

        $answers = self::answers($session);
        $answerCards = $answers
            ->values()
            ->map(fn (InterviewAnswer $answer, int $index): object => self::answerCard($session, $answer, $index))
            ->values();

        return (object) [
            'accuracy' => self::sessionAccuracy($answerCards),
            'reliability' => self::sessionReliability($session, $answerCards),
            'proof_stats' => self::proofStats($session, $answerCards),
            'next_action' => self::nextAction($session, $answerCards),
            'recurring_focus' => collect(),
            'answers' => $answerCards,
        ];
    }

    private static function answerCard(InterviewSession $session, InterviewAnswer $answer, int $index): object
    {
        $coaching = is_array($answer->coaching_feedback ?? null) ? $answer->coaching_feedback : [];
        $alignment = is_array(data_get($coaching, 'content_alignment')) ? data_get($coaching, 'content_alignment') : [];
        $evidenceMap = is_array($answer->evidence_map ?? null) ? $answer->evidence_map : [];
        $question = $answer->question ?? $answer;
        $answerText = self::answerContent($answer);
        $questionText = trim((string) ($answer->question->question_text ?? data_get($alignment, 'question', '')));
        $status = self::alignmentStatus($answer, $alignment);
        $statusLabel = self::statusLabel($status, data_get($alignment, 'status_label'));
        $qualityPercent = self::scoreValue(data_get($coaching, 'feedback_quality.completeness_percent'));
        $qualityReliability = self::scoreValue(data_get($coaching, 'feedback_quality.reliability_percent'));
        $reliabilityBasis = trim((string) data_get($coaching, 'feedback_quality.reliability_basis', ''));
        $calibrationStatus = Str::lower(trim((string) data_get($coaching, 'feedback_quality.calibration_status', '')));
        $calibrationChecked = filter_var(data_get($coaching, 'feedback_quality.calibration_checked', false), FILTER_VALIDATE_BOOLEAN);
        $confidence = $qualityReliability;
        if (in_array($status, ['skipped', 'insufficient_evidence', 'not_evaluated'], true)) {
            $confidence = null;
        }
        // Older reports may contain a paraphrase or a quote from another answer.
        // Recheck what we display against this saved answer, for every source.
        $evidenceQuotes = self::verifiedEvidenceQuotes(
            data_get($alignment, 'evidence_quotes', data_get($evidenceMap, 'supporting_excerpts', [])),
            $answerText
        );

        $missingPoints = self::feedbackTextList(data_get($alignment, 'missing_points', data_get($evidenceMap, 'missing_evidence', [])), $question, 3, 180);
        $nextSteps = self::feedbackTextList(data_get($alignment, 'next_attempt_steps', []), $question, 4, 190);
        $nextPractice = self::cleanFeedback(data_get($alignment, 'action', $answer->recommendation_text ?? ''), $question);
        if ($nextPractice === '' && $nextSteps !== []) {
            $nextPractice = $nextSteps[0];
        }

        $improvement = self::cleanFeedback(data_get($alignment, 'improvement_focus', ''), $question);
        if ($improvement === '' && $missingPoints !== []) {
            $improvement = $missingPoints[0];
        }
        if ($improvement === '') {
            $improvement = self::cleanFeedback($answer->recommendation_text ?? '', $question);
        }
        if ($improvement === '') {
            $improvement = 'Add a direct answer, one specific detail, and a true result or lesson.';
        }

        $whatWorked = self::cleanFeedback(data_get($alignment, 'what_worked', ''), $question);
        $impact = self::cleanFeedback(data_get($alignment, 'impact', ''), $question);
        $successCheck = self::cleanFeedback(data_get($alignment, 'success_check', ''), $question);
        $feedback = self::cleanFeedback($answer->ai_feedback ?: data_get($alignment, 'observation', ''), $question);
        $betterAnswer = self::betterAnswer((string) ($answer->better_sample_answer ?? ''), $answer, $question);
        $hasVoiceRecording = trim((string) ($answer->voice_recording_path ?? '')) !== '';
        $typedAnswerText = self::cleanText((string) ($answer->answer_text ?? ''));
        $isVoiceOnlyAnswer = $hasVoiceRecording
            && strtolower((string) ($answer->response_mode ?? '')) === 'voice'
            && $typedAnswerText === '';

        return (object) [
            'answer_id' => (int) $answer->id,
            'number' => $index + 1,
            'label' => 'Answer '.($index + 1),
            'question' => $questionText !== '' ? $questionText : 'Interview question '.($index + 1),
            'answer' => self::answerDisplay($answer, $answerText, $hasVoiceRecording, $isVoiceOnlyAnswer),
            'score' => in_array($status, ['skipped', 'insufficient_evidence', 'not_evaluated'], true)
                ? null
                : self::scoreValue($answer->score),
            'score_label' => self::scoreLabel($answer, $status),
            'status' => $status,
            'status_label' => $statusLabel,
            'status_color' => self::statusColor($status),
            'confidence' => $confidence,
            'confidence_label' => self::confidenceLabel($confidence, $status),
            'confidence_color' => self::confidenceColor($confidence, $status),
            'confidence_note' => self::confidenceNote($confidence, $status),
            'feedback_quality' => $qualityPercent,
            'feedback_reliability' => $qualityReliability,
            'score_agreement' => self::scoreAgreement(data_get($coaching, 'score_calibration')),
            'quality_label' => self::qualityLabel($qualityPercent, $qualityReliability),
            'reliability_basis' => $reliabilityBasis,
            'calibration_status' => $calibrationStatus,
            'calibration_checked' => $calibrationChecked,
            'calibration_label' => self::calibrationLabel($calibrationStatus, $calibrationChecked),
            'rubric_level' => trim((string) ($answer->rubric_level ?? '')),
            'evaluation_source' => self::evaluationSource(data_get($alignment, 'evaluation_source')),
            'evidence_quotes' => $evidenceQuotes,
            'evidence_quote' => $evidenceQuotes[0] ?? '',
            'missing_points' => $missingPoints,
            'next_steps' => $nextSteps,
            'what_worked' => $whatWorked,
            'feedback' => $feedback !== '' ? $feedback : 'No feedback was generated for this answer yet.',
            'improvement' => $improvement,
            'impact' => $impact,
            'next_practice' => $nextPractice !== '' ? $nextPractice : 'Try again with a direct opening and one true supporting detail.',
            'success_check' => $successCheck !== '' ? $successCheck : 'A reviewer can find the direct answer, the supporting detail, and the result or lesson.',
            'limitation' => self::cleanFeedback(data_get($alignment, 'limitation', ''), $question) ?: 'This review uses only the saved answer, question, and measurable practice data.',
            'better_answer' => $betterAnswer,
            'review_url' => route('user.review', $session->id),
            'has_voice_recording' => $hasVoiceRecording,
            'is_voice_only_answer' => $isVoiceOnlyAnswer,
            'voice_recording_url' => $hasVoiceRecording ? route('interview.answer.voiceRecording', $answer) : null,
        ];
    }

    private static function sessionAccuracy(Collection $answerCards): object
    {
        $scoredAnswers = $answerCards->filter(fn (object $answer): bool => ! in_array($answer->status, [
            'skipped', 'insufficient_evidence', 'not_evaluated',
        ], true));
        $agreements = $scoredAnswers->pluck('score_agreement')
            ->filter(fn ($value): bool => is_int($value));
        $scoredCount = $scoredAnswers->count();
        $checkedCount = $agreements->count();
        $score = $scoredCount > 0 && $checkedCount === $scoredCount
            ? (int) $agreements->min()
            : null;

        return (object) [
            'score' => $score,
            'checked_answers' => $checkedCount,
            'scored_answers' => $scoredCount,
            'description' => $score === null
                ? 'An AI provider score comparison with the saved answers is not available for every scored answer yet.'
                : 'The lowest AI provider score agreement with an answer-based cross-check is '.$score.'%. This checks scoring consistency, not the factual accuracy of every feedback claim.',
        ];
    }

    private static function scoreAgreement(mixed $calibration): ?int
    {
        if (! is_array($calibration)
            || ($calibration['source'] ?? null) !== 'provider_with_deterministic_cross_check'
            || ($calibration['checked'] ?? null) !== true) {
            return null;
        }

        $provider = $calibration['provider_readiness_score'] ?? null;
        $reference = $calibration['local_reference_score'] ?? null;
        if (! is_numeric($provider) || ! is_numeric($reference)
            || ! is_finite((float) $provider) || ! is_finite((float) $reference)
            || (float) $provider < 0 || (float) $provider > 100
            || (float) $reference < 0 || (float) $reference > 100) {
            return null;
        }

        return (int) round(100 - abs((float) $provider - (float) $reference));
    }

    private static function sessionReliability(InterviewSession $session, Collection $answerCards): object
    {
        $coverage = is_array($session->feedback?->coaching_summary ?? null) ? $session->feedback->coaching_summary : [];
        $reviewContext = is_array(data_get($coverage, 'review_context')) ? data_get($coverage, 'review_context') : [];
        $answerConfidence = $answerCards
            ->pluck('confidence')
            ->filter(fn ($value): bool => is_numeric($value))
            ->values();
        $answerFloor = $answerConfidence->isNotEmpty() ? (int) $answerConfidence->min() : null;
        $reviewReliability = self::scoreValue(data_get($reviewContext, 'feedback_quality.reliability_percent'));
        $validatedReliability = data_get($reviewContext, 'detailed_review_validation.status') === 'verified'
            ? self::scoreValue(data_get($reviewContext, 'detailed_review_validation.minimum_scoreable_reliability_percent'))
            : null;
        $confidence = self::conservativeScore([
            $answerFloor,
            $reviewReliability,
            $validatedReliability,
        ]);
        $lowCount = $answerCards->filter(fn (object $answer): bool => $answer->confidence === null || $answer->confidence < 80)->count();
        $answerCount = $answerCards->count();
        $quality = self::scoreValue(data_get($reviewContext, 'feedback_quality.completeness_percent', data_get($coverage, 'feedback_quality.completeness_percent')));
        $calibrationStatus = self::sessionCalibrationStatus($answerCards);

        return (object) [
            'score' => $confidence,
            'label' => self::confidenceLabel($confidence, $answerCount === 0 ? 'not_evaluated' : 'directly_answered'),
            'color' => self::confidenceColor($confidence, $answerCount === 0 ? 'not_evaluated' : 'directly_answered'),
            'description' => self::sessionReliabilityDescription($confidence, $lowCount, $answerCount),
            'context_label' => self::reviewContextLabel($reviewContext),
            'low_confidence_count' => $lowCount,
            'quality_label' => self::qualityLabel($quality, $reviewReliability),
            'coverage_status' => $calibrationStatus,
            'coverage_label' => self::calibrationLabel($calibrationStatus, $calibrationStatus !== '' && $calibrationStatus !== 'provider_only'),
            'version_label' => 'Rubric v'.(int) ($session->score?->score_version ?? 0),
        ];
    }

    private static function proofStats(InterviewSession $session, Collection $answerCards): object
    {
        $coverage = is_array($session->feedback?->coaching_summary ?? null) ? $session->feedback->coaching_summary : [];
        $answers = $answerCards->count();
        $withEvidence = $answerCards->filter(fn (object $answer): bool => $answer->evidence_quotes !== [])->count();
        $missingPoints = $answerCards->sum(fn (object $answer): int => count($answer->missing_points));
        $needsPractice = $answerCards->filter(fn (object $answer): bool => in_array($answer->status, [
            'partially_answered',
            'low_relevance',
            'insufficient_evidence',
            'skipped',
            'not_evaluated',
        ], true) || ($answer->score !== null && $answer->score < 70))->count();

        return (object) [
            'answers' => $answers,
            'with_evidence' => $withEvidence,
            'missing_points' => $missingPoints,
            'needs_practice' => $needsPractice,
            'delivery_measured' => max(0, (int) data_get($coverage, 'coverage.delivery_measured', data_get($coverage, 'delivery_measured', 0))),
            'camera_measured' => max(0, (int) data_get($coverage, 'coverage.camera_measured', data_get($coverage, 'camera_measured', 0))),
        ];
    }

    private static function nextAction(InterviewSession $session, Collection $answerCards): object
    {
        foreach ((array) data_get($session->feedback?->coaching_summary ?? [], 'priority_actions', []) as $priority) {
            if (! is_array($priority)) {
                continue;
            }

            $action = self::cleanFeedback($priority['action'] ?? '');
            if ($action === '') {
                continue;
            }

            return (object) [
                'area' => self::cleanFeedback($priority['area'] ?? 'Top practice focus') ?: 'Top practice focus',
                'action' => self::limitText($action, 210),
                'evidence' => self::limitText(self::cleanFeedback($priority['observation'] ?? ''), 210),
                'success_check' => self::limitText(self::cleanFeedback($priority['success_check'] ?? ''), 210),
                'question_number' => null,
                'review_url' => route('user.review', $session->id),
            ];
        }

        $candidate = $answerCards
            ->sortBy(fn (object $answer): int => $answer->score ?? 999)
            ->first(fn (object $answer): bool => $answer->next_practice !== '');

        if ($candidate) {
            return (object) [
                'area' => 'Question '.$candidate->number.' - '.$candidate->status_label,
                'action' => $candidate->next_practice,
                'evidence' => $candidate->evidence_quote !== '' ? 'Evidence: '.$candidate->evidence_quote : $candidate->feedback,
                'success_check' => $candidate->success_check,
                'question_number' => $candidate->number,
                'review_url' => $candidate->review_url,
            ];
        }

        return (object) [
            'area' => 'Start with one complete answer',
            'action' => 'Complete a scored practice interview, then review the answer evidence before practicing again.',
            'evidence' => '',
            'success_check' => 'The next report shows saved answers with evidence quotes and clear next steps.',
            'question_number' => null,
            'review_url' => route('interview.setup'),
        ];
    }

    private static function recurringFocus(InterviewSession $session, Collection $answerCards): Collection
    {
        $items = collect();
        foreach ((array) data_get($session->feedback?->coaching_summary ?? [], 'priority_actions', []) as $priority) {
            if (! is_array($priority)) {
                continue;
            }

            $area = self::cleanFeedback($priority['area'] ?? '');
            $action = self::cleanFeedback($priority['action'] ?? '');
            if ($area === '' && $action === '') {
                continue;
            }

            $items->push((object) [
                'area' => $area !== '' ? $area : 'Practice priority',
                'count' => max(1, (int) ($priority['affected_count'] ?? 1)),
                'action' => self::limitText($action, 170),
            ]);

            if ($items->count() >= 3) {
                return $items;
            }
        }

        return $answerCards
            ->filter(fn (object $answer): bool => $answer->missing_points !== [] || in_array($answer->status, ['partially_answered', 'low_relevance', 'insufficient_evidence'], true))
            ->map(fn (object $answer): object => (object) [
                'area' => 'Question '.$answer->number.' - '.$answer->status_label,
                'count' => max(1, count($answer->missing_points)),
                'action' => $answer->next_practice,
            ])
            ->take(3)
            ->values();
    }

    private static function answers(InterviewSession $session): Collection
    {
        $answers = $session->relationLoaded('answers')
            ? $session->answers
            : $session->answers()->whereNull('retry_of_answer_id')->with('question')->orderBy('id')->get();

        return collect($answers)
            ->filter(fn (InterviewAnswer $answer): bool => $answer->retry_of_answer_id === null)
            ->values();
    }

    private static function alignmentStatus(InterviewAnswer $answer, array $alignment): string
    {
        $status = trim((string) ($alignment['status'] ?? ''));
        if ($status !== '') {
            return $status;
        }

        if ((bool) ($answer->is_skipped ?? false)) {
            return 'skipped';
        }

        $answerText = self::answerContent($answer);
        if ($answerText === '') {
            return 'not_evaluated';
        }

        return is_numeric($answer->score ?? null) ? 'directly_answered' : 'not_evaluated';
    }

    private static function statusLabel(string $status, mixed $storedLabel = null): string
    {
        $label = is_scalar($storedLabel) ? trim((string) $storedLabel) : '';
        if ($label !== '') {
            return match (strtolower($label)) {
                'directly answered' => 'Answered directly',
                'partially answered' => 'Answered partly',
                'low relevance' => 'Low match',
                'not enough evidence' => 'Not enough detail',
                'not evaluated' => 'Not checked',
                default => $label,
            };
        }

        return match ($status) {
            'directly_answered' => 'Answered directly',
            'partially_answered' => 'Answered partly',
            'low_relevance' => 'Low match',
            'insufficient_evidence' => 'Not enough detail',
            'skipped' => 'Skipped',
            default => 'Not checked',
        };
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            'directly_answered' => '#10b981',
            'partially_answered', 'insufficient_evidence' => '#f59e0b',
            'low_relevance', 'skipped' => '#ef4444',
            default => '#64748b',
        };
    }

    private static function confidenceLabel(?int $confidence, string $status): string
    {
        if (in_array($status, ['skipped', 'insufficient_evidence', 'not_evaluated'], true)) {
            return 'Not enough evidence';
        }

        return match (true) {
            $confidence === null => 'Coverage pending',
            $confidence >= 95 => 'High safeguard coverage',
            $confidence >= 80 => 'Moderate safeguard coverage',
            $confidence >= 55 => 'Limited safeguard coverage',
            default => 'Low safeguard coverage',
        };
    }

    private static function confidenceColor(?int $confidence, string $status): string
    {
        if (in_array($status, ['skipped', 'insufficient_evidence', 'not_evaluated'], true)) {
            return '#64748b';
        }

        return match (true) {
            $confidence === null => '#64748b',
            $confidence >= 95 => '#10b981',
            $confidence >= 80 => '#2563eb',
            $confidence >= 55 => '#f59e0b',
            default => '#ef4444',
        };
    }

    private static function confidenceNote(?int $confidence, string $status): string
    {
        if (in_array($status, ['skipped', 'insufficient_evidence'], true)) {
            return 'The answer needs more usable detail before the score should be trusted strongly.';
        }

        return match (true) {
            $confidence === null => 'No internal safeguard coverage was stored for this answer.',
            $confidence >= 95 => 'The answer passed the required internal evidence and score safeguards.',
            $confidence >= 80 => 'The review is usable, but it did not meet the 95% internal safeguard threshold.',
            $confidence >= 55 => 'Several safeguards passed, but the review still has meaningful uncertainty.',
            default => 'Treat this as a coaching hint and retry with more complete detail.',
        };
    }

    private static function sessionReliabilityDescription(?int $confidence, int $lowCount, int $answerCount): string
    {
        if ($answerCount === 0) {
            return 'No saved answers are available, so feedback cannot be checked against answer evidence.';
        }

        $prefix = match (true) {
            $confidence === null => 'Internal safeguard coverage is not stored for this session.',
            $confidence >= 95 => 'The review passed the high internal safeguard-coverage threshold.',
            $confidence >= 80 => 'The review is usable, but it remains below the high internal safeguard-coverage threshold.',
            $confidence >= 55 => 'The review has meaningful uncertainty and should be checked carefully.',
            default => 'The session feedback should be treated as a coaching draft.',
        };

        if ($lowCount > 0) {
            return $prefix.' '.$lowCount.' '.Str::plural('answer', $lowCount).' need more evidence or clearer scoring.';
        }

        return $prefix.' These percentages describe internal checks, not measured feedback accuracy.';
    }

    private static function reviewContextLabel(array $context): string
    {
        if ($context === []) {
            return '';
        }

        $provider = trim((string) ($context['provider_source'] ?? ''));
        $confidence = trim((string) ($context['provider_confidence'] ?? ''));
        $rubric = trim((string) ($context['rubric_version'] ?? ''));
        $parts = [];

        if ($provider !== '') {
            $parts[] = Str::headline(str_replace('_', ' ', $provider));
        }
        $summarySource = trim((string) ($context['session_feedback_source'] ?? ''));
        if (in_array($summarySource, ['local_evidence_repair', 'mixed_provider_and_local_evidence'], true)) {
            $parts[] = 'session notes include answer-based safety edits';
        }
        if ($confidence !== '') {
            $parts[] = Str::headline($confidence).' provider confidence';
        }
        if ($rubric !== '') {
            $parts[] = 'Rubric '.$rubric;
        }
        if ((bool) ($context['insufficient_data'] ?? false)) {
            $parts[] = 'limited answer detail';
        }
        if (data_get($context, 'detailed_review_validation.status') === 'verified') {
            $parts[] = 'final evidence gate passed';
        }

        return implode(' - ', array_values(array_unique($parts)));
    }

    private static function qualityLabel(?int $completeness, ?int $reliability): string
    {
        if ($completeness === null && $reliability === null) {
            return 'Quality checks pending';
        }

        $parts = [];
        if ($completeness !== null) {
            $parts[] = $completeness.'% safeguards checked';
        }
        if ($reliability !== null) {
            $parts[] = $reliability.'% internal evidence checks';
        }

        return implode(' - ', $parts);
    }

    private static function sessionCalibrationStatus(Collection $answerCards): string
    {
        $statuses = $answerCards
            ->pluck('calibration_status')
            ->filter(fn ($status): bool => is_string($status) && $status !== '')
            ->unique()
            ->values();

        if ($statuses->isEmpty()) {
            return '';
        }
        if ($statuses->contains('cross_checked_with_concerns')) {
            return 'cross_checked_with_concerns';
        }
        if ($statuses->contains('cross_checked_with_limited_coverage')) {
            return 'cross_checked_with_limited_coverage';
        }
        $hasUnscoredAnswers = $statuses->contains(fn (string $status): bool => in_array($status, ['insufficient_evidence', 'not_scored'], true));
        $hasScoredAnswers = $statuses->contains(fn (string $status): bool => ! in_array($status, ['insufficient_evidence', 'not_scored'], true));
        if ($hasUnscoredAnswers && $hasScoredAnswers) {
            return 'mixed_scored_and_unscored';
        }
        if ($statuses->contains('provider_only')) {
            return 'provider_only';
        }
        if ($statuses->every(fn (string $status): bool => $status === 'cross_checked_clean')) {
            return 'cross_checked_clean';
        }
        if ($statuses->contains('insufficient_evidence')) {
            return 'insufficient_evidence';
        }
        if ($statuses->contains('not_scored')) {
            return 'not_scored';
        }

        return $statuses->first();
    }

    private static function calibrationLabel(string $status, bool $checked): string
    {
        return match ($status) {
            'cross_checked_clean' => 'Deterministic cross-check completed',
            'cross_checked_with_concerns' => 'Cross-check found scoring concerns',
            'cross_checked_with_limited_coverage' => 'Cross-checked with limited coverage',
            'mixed_scored_and_unscored' => 'Some answers were not scored',
            'provider_only' => 'Provider-only coverage; deterministic cross-check unavailable',
            'insufficient_evidence' => 'Insufficient evidence for a dependable cross-check',
            'not_scored' => 'Not scored',
            '' => '',
            default => $checked ? 'Internal cross-check completed' : 'Cross-check coverage is limited',
        };
    }

    private static function scoreLabel(InterviewAnswer $answer, string $status): string
    {
        if ((bool) ($answer->is_skipped ?? false) || $status === 'skipped') {
            return 'Skipped';
        }
        if (in_array($status, ['insufficient_evidence', 'not_evaluated'], true)) {
            return 'Not scored';
        }

        $score = self::scoreValue($answer->score);

        return $score === null ? 'Not scored' : $score.'%';
    }

    private static function evaluationSource(mixed $source): string
    {
        $source = is_scalar($source) ? trim((string) $source) : '';

        return match ($source) {
            'ai_evidence_validated' => 'Validated AI provider check',
            'local_trained_model' => 'Trained local model check',
            'local_evidence' => 'Local evidence check',
            'local_fallback' => 'Fallback evidence check',
            'provider' => 'AI provider check',
            '' => 'Saved review',
            default => Str::headline(str_replace('_', ' ', $source)),
        };
    }

    private static function answerDisplay(InterviewAnswer $answer, string $answerText, bool $hasVoiceRecording, bool $isVoiceOnlyAnswer): string
    {
        if ($isVoiceOnlyAnswer) {
            return 'Voice answer recorded for feedback.';
        }

        if ($answerText !== '') {
            return self::limitText($answerText, 260);
        }

        return $hasVoiceRecording ? 'Transcript unavailable. Listen to the saved voice answer.' : 'No answer text recorded.';
    }

    private static function answerContent(InterviewAnswer $answer): string
    {
        $answerText = self::cleanText((string) ($answer->answer_text ?? ''));
        if ($answerText !== '') {
            return $answerText;
        }

        return self::cleanText((string) ($answer->delivery_transcript ?? ''));
    }

    private static function textList(mixed $items, int $limit = 3, int $characterLimit = 180): array
    {
        if (! is_array($items)) {
            return [];
        }

        $results = [];
        foreach ($items as $item) {
            $text = is_scalar($item) ? self::limitText((string) $item, $characterLimit) : '';
            if ($text === '' || in_array($text, $results, true)) {
                continue;
            }

            $results[] = $text;
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    private static function feedbackTextList(mixed $items, mixed $questionSource = null, int $limit = 3, int $characterLimit = 180): array
    {
        $results = [];
        foreach (self::textList($items, $limit, $characterLimit) as $item) {
            $text = self::cleanFeedback($item, $questionSource);
            if ($text === '' || in_array($text, $results, true)) {
                continue;
            }

            $results[] = $text;
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    private static function verifiedEvidenceQuotes(mixed $items, string $answerText): array
    {
        if (! is_array($items) || $answerText === '') {
            return [];
        }

        $quotes = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $quote = self::cleanText($item);
            if ($quote === '' || ! str_contains($answerText, $quote)) {
                continue;
            }
            $quote = self::limitText($quote, 240);
            if (! in_array($quote, $quotes, true)) {
                $quotes[] = $quote;
            }
            if (count($quotes) === 3) {
                break;
            }
        }

        return $quotes;
    }

    private static function cleanFeedback(mixed $text, mixed $questionSource = null): string
    {
        $text = is_scalar($text) ? self::cleanText((string) $text) : '';
        if ($text === '') {
            return '';
        }

        if (function_exists('review_feedback_without_question_text')) {
            return self::cleanText(review_feedback_without_question_text($text, $questionSource));
        }

        return $text;
    }

    private static function betterAnswer(string $text, InterviewAnswer $answer, mixed $questionSource): string
    {
        $text = self::cleanText($text);
        if ($text === '') {
            $question = trim((string) data_get($questionSource, 'question_text', data_get($questionSource, 'question', '')));
            $focus = $question !== '' ? ' for "'.Str::limit($question, 120, '').'"' : '';

            return 'No separate rewrite could be made from the saved answer'.$focus.' without adding facts. Use the feedback above to decide what to add next.';
        }

        if (function_exists('review_better_answer_text')) {
            return self::cleanText(review_better_answer_text($text, $answer, $questionSource));
        }

        return $text;
    }

    private static function scoreValue(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return max(0, min(100, (int) round((float) $value)));
    }

    private static function conservativeScore(array $values): ?int
    {
        $scores = array_values(array_filter(
            array_map(fn ($value): ?int => self::scoreValue($value), $values),
            fn ($value): bool => $value !== null
        ));

        return $scores === [] ? null : min($scores);
    }

    private static function cleanText(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private static function limitText(string $text, int $limit): string
    {
        $clean = self::cleanText($text);
        if ($clean === '' || mb_strlen($clean, 'UTF-8') <= $limit) {
            return $clean;
        }

        return rtrim(mb_substr($clean, 0, max(1, $limit - 3), 'UTF-8'), " \t\n\r\0\x0B.,;:").'...';
    }
}
