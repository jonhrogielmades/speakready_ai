<?php

namespace App\Services;

use App\Models\AiProviderLog;
use Illuminate\Support\Facades\Schema;

final class SystemFeedbackReliabilityService
{
    public function snapshot(): object
    {
        if (! Schema::hasTable('ai_provider_logs')
            || ! Schema::hasColumn('ai_provider_logs', 'module')
            || ! Schema::hasColumn('ai_provider_logs', 'status')
            || ! Schema::hasColumn('ai_provider_logs', 'created_at')) {
            return $this->unmeasured();
        }

        $attempts = AiProviderLog::query()
            ->where('module', 'feedback_generation')
            ->where('created_at', '>=', now()->subDays(29)->startOfDay());
        $total = (clone $attempts)->count();
        if ($total === 0) {
            return $this->unmeasured();
        }

        $successful = (clone $attempts)->whereIn('status', ['success', 'repaired'])->count();

        return (object) [
            'score' => (int) round(($successful / $total) * 100),
            'measured' => true,
            'coverage_label' => $successful.'/'.$total.' successful feedback requests · last 30 days',
            'description' => 'System reliability is the share of AI provider feedback requests that succeeded in the last 30 days. Failed and rejected requests count against it.',
        ];
    }

    private function unmeasured(): object
    {
        return (object) [
            'score' => null,
            'measured' => false,
            'coverage_label' => 'No feedback requests in the last 30 days',
            'description' => 'No AI provider feedback requests were recorded in the last 30 days, so system reliability has not been measured.',
        ];
    }
}
