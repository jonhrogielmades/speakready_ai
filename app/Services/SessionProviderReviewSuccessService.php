<?php

namespace App\Services;

use App\Models\InterviewSession;

/** The success rate of completed provider answer reviews for one interview. */
final class SessionProviderReviewSuccessService
{
    public function __construct(private readonly PreparedAnswerReviewService $preparedReviews)
    {
    }

    public function snapshot(?InterviewSession $session): object
    {
        if (! $session) {
            return $this->unmeasured();
        }

        $progress = $this->preparedReviews->progressForSession($session);
        $terminal = $progress['verified'] + $progress['failed'];
        if ($terminal === 0) {
            return $this->unmeasured();
        }

        return (object) [
            'score' => (int) round(($progress['verified'] / $terminal) * 100),
            'measured' => true,
            'coverage_label' => $progress['verified'].'/'.$terminal.' current provider answer reviews verified · latest interview',
            'description' => 'Latest interview provider review success is the share of this interview’s current provider answer reviews with final outcomes that were verified. Pending reviews are excluded.',
        ];
    }

    private function unmeasured(): object
    {
        return (object) [
            'score' => null,
            'measured' => false,
            'coverage_label' => 'No completed provider answer reviews in this interview',
            'description' => 'No current provider answer reviews have a final outcome for this interview yet.',
        ];
    }
}
