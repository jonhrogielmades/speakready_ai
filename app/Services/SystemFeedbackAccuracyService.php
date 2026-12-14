<?php

namespace App\Services;

use App\Models\AiProviderEvaluationResult;
use App\Models\AiProviderEvaluationRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

final class SystemFeedbackAccuracyService
{
    public function snapshot(): object
    {
        $evaluations = $this->evaluationCases();
        if ($evaluations['cases'] > 0) {
            $coverage = $evaluations['cases'].' provider feedback evaluation cases across '
                .$evaluations['runs'].' latest run(s)';
            if ($evaluations['latest_at']) {
                $coverage .= ' · updated '.$evaluations['latest_at']->timezone((string) config('app.timezone', 'UTC'))
                    ->format('M j, Y g:i A');
            }

            return (object) [
                'score' => (int) round($evaluations['score_sum'] / $evaluations['cases']),
                'measured' => true,
                'coverage_label' => $coverage,
                'description' => 'System feedback accuracy is the average automated accuracy-check score across completed AI provider feedback evaluation cases. Cases that fail to generate feedback score zero. This does not verify every factual claim.',
            ];
        }

        return (object) [
            'score' => null,
            'measured' => false,
            'coverage_label' => 'No provider feedback evaluations yet',
            'description' => 'A provider feedback benchmark is needed before system accuracy can be measured.',
        ];
    }

    private function evaluationCases(): array
    {
        if (! Schema::hasTable('ai_provider_evaluation_runs')
            || ! Schema::hasTable('ai_provider_evaluation_results')
            || ! Schema::hasColumn('ai_provider_evaluation_runs', 'benchmark_version')
            || ! Schema::hasColumn('ai_provider_evaluation_runs', 'status')
            || ! Schema::hasColumn('ai_provider_evaluation_results', 'accuracy_score')
            || ! Schema::hasColumn('ai_provider_evaluation_results', 'task_type')) {
            return ['score_sum' => 0, 'cases' => 0, 'runs' => 0, 'latest_at' => null];
        }

        $scoreSum = 0;
        $cases = 0;
        $runCount = 0;
        $latestAt = null;
        foreach ([
            AiProviderEvaluationService::BENCHMARK_VERSION,
            AiProviderEvaluationService::USER_REQUEST_COMPARISON_VERSION,
        ] as $version) {
            $run = AiProviderEvaluationRun::query()
                ->where('benchmark_version', $version)
                ->where('status', 'completed')
                ->whereHas('results', fn ($query) => $query
                    ->where('task_type', 'feedback_generation')
                    ->whereBetween('accuracy_score', [0, 100]))
                ->latest('id')
                ->first(['id', 'created_at', 'completed_at']);

            if (! $run) {
                continue;
            }

            $scores = AiProviderEvaluationResult::query()
                ->where('run_id', $run->id)
                ->where('task_type', 'feedback_generation')
                ->whereBetween('accuracy_score', [0, 100])
                ->pluck('accuracy_score');

            $scoreSum += $scores->sum(fn ($score): float => (float) $score);
            $cases += $scores->count();
            $runCount++;
            $completedAt = $run->completed_at ?? $run->created_at;
            if ($completedAt instanceof CarbonInterface
                && (! $latestAt || $completedAt->greaterThan($latestAt))) {
                $latestAt = $completedAt;
            }
        }

        return ['score_sum' => $scoreSum, 'cases' => $cases, 'runs' => $runCount, 'latest_at' => $latestAt];
    }
}
