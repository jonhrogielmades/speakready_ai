<?php

namespace App\Services;

use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\StudyAssessment;
use App\Models\StudyCohort;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CohortStudyService
{
    /** @return array<string, int|float> */
    public function snapshot(StudyCohort $cohort, InterviewSession $session, ?StudyAssessment $baseline = null): array
    {
        $session->loadMissing(['score', 'answers']);
        $score = $session->score;

        if ($session->status !== 'completed' || ! $score || ! $session->readinessScoreEligible()) {
            $this->reject('Choose a completed, scored mock interview.');
        }
        if ((int) $score->score_version < 1) {
            $this->reject('Choose an interview with a recorded scoring version.');
        }

        if (mb_strtolower(trim((string) $session->target_position)) !== mb_strtolower(trim($cohort->target_position))
            || mb_strtolower(trim((string) $session->difficulty)) !== mb_strtolower(trim($cohort->difficulty))
            || (int) $session->num_questions !== $cohort->question_count
            || (string) $session->response_mode !== $cohort->response_mode
            || $this->questionTypes($session->question_types) !== $this->questionTypes($cohort->question_types)) {
            $this->reject('This interview does not match the cohort role, difficulty, question count, types, and voice mode.');
        }

        if ($baseline && ((int) $score->score_version !== $baseline->score_version
            || (string) $session->assessment_mode !== $baseline->assessment_mode)) {
            $this->reject('The post-test must use the same score version and assessment mode as the pre-test.');
        }

        $answers = $session->answers
            ->sortBy('id')
            ->groupBy(fn (InterviewAnswer $answer): string => $answer->question_id ? 'question:'.$answer->question_id : 'answer:'.$answer->id)
            ->map(fn (Collection $attempts): InterviewAnswer => $attempts->last())
            ->values();

        if ($answers->count() !== $cohort->question_count) {
            $this->reject('The interview must contain one answer for every protocol question.');
        }

        $wordCount = 0;
        $fillerCount = 0;
        $pauseCount = 0;
        $voiceSeconds = 0;

        foreach ($answers as $answer) {
            $delivery = data_get($answer->observation_data, 'delivery', []);
            $words = (int) data_get($delivery, 'word_count', 0);
            if ($words <= 0) {
                $words = TranscriptService::wordCount($answer->delivery_transcript);
            }

            if ($answer->is_skipped || data_get($delivery, 'status') !== 'measured'
                || data_get($delivery, 'acoustic.status') !== 'measured'
                || $answer->voice_recording_transcription_status !== 'transcribed_verified'
                || $words <= 0 || (int) $answer->voice_duration <= 0 || (int) $answer->wpm <= 0) {
                $this->reject('Every protocol answer needs a verified voice transcript and complete local acoustic measurements.');
            }

            $wordCount += $words;
            $fillerCount += max(0, (int) $answer->filler_words_count);
            $pauseCount += max(0, (int) $answer->pause_count);
            $voiceSeconds += (int) $answer->voice_duration;
        }

        return [
            'answer_count' => $answers->count(),
            'word_count' => $wordCount,
            'voice_seconds' => $voiceSeconds,
            'filler_count' => $fillerCount,
            'pause_count' => $pauseCount,
            'words_per_minute' => round($wordCount * 60 / $voiceSeconds, 1),
            'fillers_per_100_words' => round($fillerCount * 100 / $wordCount, 2),
            'pauses_per_minute' => round($pauseCount * 60 / $voiceSeconds, 2),
            'clarity_score' => (int) $score->clarity_score,
            'readiness_score' => (int) $score->overall_readiness_score,
        ];
    }

    /** @return array<string, mixed> */
    public function report(StudyCohort $cohort): array
    {
        $enrollments = $cohort->enrollments()->with(['user', 'assessments'])->orderBy('id')->get();
        $pairs = [];
        $baselineCount = 0;
        $postCount = 0;

        foreach ($enrollments as $enrollment) {
            $pre = $enrollment->assessments->firstWhere('phase', 'pre');
            $post = $enrollment->assessments->firstWhere('phase', 'post');
            $baselineCount += $pre ? 1 : 0;
            $postCount += $post ? 1 : 0;
            if (! $pre || ! $post) {
                continue;
            }

            $pairs[] = [
                'user_id' => $enrollment->user_id,
                'user_email' => $enrollment->user?->email,
                'pre_session_id' => $pre->interview_session_id,
                'post_session_id' => $post->interview_session_id,
                'confidence_pre' => $pre->self_reported_confidence,
                'confidence_post' => $post->self_reported_confidence,
                'confidence_delta' => $post->self_reported_confidence - $pre->self_reported_confidence,
                'clarity_delta' => (int) $post->measurement['clarity_score'] - (int) $pre->measurement['clarity_score'],
                'wpm_delta' => round((float) $post->measurement['words_per_minute'] - (float) $pre->measurement['words_per_minute'], 1),
                'filler_rate_delta' => round((float) $post->measurement['fillers_per_100_words'] - (float) $pre->measurement['fillers_per_100_words'], 2),
                'pause_rate_delta' => round((float) $post->measurement['pauses_per_minute'] - (float) $pre->measurement['pauses_per_minute'], 2),
            ];
        }

        return [
            'enrolled_count' => $enrollments->count(),
            'baseline_count' => $baselineCount,
            'post_count' => $postCount,
            'paired_count' => count($pairs),
            'pairs' => $pairs,
            'mean_confidence_delta' => $this->mean($pairs, 'confidence_delta'),
            'mean_clarity_delta' => $this->mean($pairs, 'clarity_delta'),
            'mean_wpm_delta' => $this->mean($pairs, 'wpm_delta'),
            'mean_filler_rate_delta' => $this->mean($pairs, 'filler_rate_delta'),
            'mean_pause_rate_delta' => $this->mean($pairs, 'pause_rate_delta'),
        ];
    }

    /** @return list<string> */
    private function questionTypes(array|string|null $types): array
    {
        if (is_string($types)) {
            $decoded = json_decode($types, true);
            $types = is_array($decoded) ? $decoded : [];
        }

        $normalized = array_values(array_unique(array_map(
            fn ($type): string => ucfirst(mb_strtolower(trim((string) $type))),
            (array) $types
        )));
        sort($normalized);

        return $normalized;
    }

    /** @param list<array<string, mixed>> $rows */
    private function mean(array $rows, string $key): ?float
    {
        return $rows === [] ? null : round(array_sum(array_column($rows, $key)) / count($rows), 2);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['session_id' => $message]);
    }
}
