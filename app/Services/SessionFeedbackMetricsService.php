<?php

namespace App\Services;

use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use Illuminate\Support\Facades\Schema;

/** Measurements scoped to one interview, separate from system-wide rates. */
final class SessionFeedbackMetricsService
{
    public function __construct(private readonly PreparedAnswerReviewService $preparedReviews)
    {
    }

    public function forSession(?InterviewSession $session): object
    {
        return (object) [
            'accuracy' => $this->accuracy($session),
            'reliability' => $this->reliability($session),
        ];
    }

    private function accuracy(?InterviewSession $session): object
    {
        if (! $session || ! Schema::hasTable('interview_answers')
            || ! Schema::hasColumn('interview_answers', 'audit_status')
            || ! Schema::hasColumn('interview_answers', 'ai_provider')) {
            return $this->unmeasured(
                'No human-reviewed provider answers in this interview',
                'This interview has no human-reviewed AI provider feedback to measure approval.'
            );
        }

        $reviewed = InterviewAnswer::query()
            ->where('interview_session_id', $session->id)
            ->whereNull('retry_of_answer_id')
            ->whereNotNull('ai_feedback')
            ->where('ai_feedback', '!=', '')
            ->whereNotNull('ai_provider')
            ->where('ai_provider', '!=', '')
            ->whereNotIn('ai_provider', ['local', 'localmodel'])
            ->whereIn('audit_status', ['approved', 'archived', 'flagged']);
        $total = $reviewed->count();

        if ($total === 0) {
            return $this->unmeasured(
                'No human-reviewed provider answers in this interview',
                'This interview has no human-reviewed AI provider feedback to measure approval.'
            );
        }

        $approved = (clone $reviewed)->whereIn('audit_status', ['approved', 'archived'])->count();

        return (object) [
            'score' => (int) round(($approved / $total) * 100),
            'measured' => true,
            'coverage_label' => $approved.'/'.$total.' human-reviewed provider answers approved · latest interview',
            'description' => 'Latest interview review approval is the share of AI provider feedback approved by a human reviewer for this interview. It does not verify every factual claim.',
        ];
    }

    private function reliability(?InterviewSession $session): object
    {
        if (! $session) {
            return $this->unmeasured(
                'No provider reviews for a latest interview',
                'Complete an interview to measure its provider review outcomes.'
            );
        }

        $progress = $this->preparedReviews->progressForSession($session);
        $terminal = $progress['verified'] + $progress['failed'];
        if ($terminal > 0) {
            return (object) [
                'score' => (int) round(($progress['verified'] / $terminal) * 100),
                'measured' => true,
                'coverage_label' => $progress['verified'].'/'.$terminal.' current provider answer reviews verified · latest interview',
                'description' => 'Latest interview provider review success is the share of this interview’s current provider answer reviews with final outcomes that were verified. Pending reviews are excluded.',
            ];
        }

        return $this->unmeasured(
            'No completed provider answer reviews in this interview',
            'No current provider answer reviews have a final outcome for this interview yet.'
        );
    }

    private function unmeasured(string $coverageLabel, string $description): object
    {
        return (object) [
            'score' => null,
            'measured' => false,
            'coverage_label' => $coverageLabel,
            'description' => $description,
        ];
    }
}
