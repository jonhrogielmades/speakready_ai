<?php

namespace App\Services;

use App\Models\InterviewSession;
use Illuminate\Support\Facades\Schema;

final class SystemFeedbackReliabilityService
{
    public function snapshot(): object
    {
        if (! Schema::hasTable('interview_sessions')
            || ! Schema::hasColumn('interview_sessions', 'status')
            || ! Schema::hasColumn('interview_sessions', 'game_level_id')
            || ! Schema::hasColumn('interview_sessions', 'feedback_status')
            || ! Schema::hasColumn('interview_sessions', 'created_at')) {
            return $this->unmeasured();
        }

        $finalized = InterviewSession::query()
            ->where('status', 'completed')
            ->whereNull('game_level_id')
            ->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->whereIn('feedback_status', ['verified', 'failed']);
        $total = (clone $finalized)->count();
        if ($total === 0) {
            return $this->unmeasured();
        }

        $successful = (clone $finalized)->where('feedback_status', 'verified')->count();

        return (object) [
            'score' => (int) round(($successful / $total) * 100),
            'measured' => true,
            'coverage_label' => $successful.'/'.$total.' completed interviews received verified AI feedback · last 30 days',
            'description' => 'System reliability is the share of completed interviews in the last 30 days whose AI feedback review was delivered successfully. Each interview counts once; failed reviews count against it, while pending reviews are excluded.',
        ];
    }

    private function unmeasured(): object
    {
        return (object) [
            'score' => null,
            'measured' => false,
            'coverage_label' => 'No finalized AI feedback reviews for completed interviews in the last 30 days',
            'description' => 'No completed interviews in the last 30 days have a final AI feedback review outcome yet.',
        ];
    }
}
