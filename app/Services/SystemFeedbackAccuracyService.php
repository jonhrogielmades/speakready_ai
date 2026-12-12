<?php

namespace App\Services;

use App\Models\AiProviderEvaluationResult;
use App\Models\AiProviderEvaluationRun;
use App\Models\InterviewAnswer;
use Illuminate\Support\Facades\Schema;

final class SystemFeedbackAccuracyService
{
    public function snapshot(): object
    {
        $benchmark = $this->benchmarkChecks();
        if ($benchmark['total'] > 0) {
            return $this->result(
                $benchmark['passed'],
                $benchmark['total'],
                $benchmark['passed'].'/'.$benchmark['total'].' benchmark checks passed · '.$benchmark['cases'].' feedback cases',
                'System feedback accuracy is the share of automated checks passed by AI providers on feedback-generation benchmark and saved-answer comparison cases. It does not measure the factual correctness of every feedback claim.'
            );
        }

        $audit = $this->humanReview();
        if ($audit['total'] > 0) {
            return $this->result(
                $audit['passed'],
                $audit['total'],
                $audit['passed'].'/'.$audit['total'].' human-approved provider reviews',
                'System feedback accuracy uses the share of AI provider feedback approved by human reviewers. This reflects reviewed answers, not every response the system has generated.'
            );
        }

        return (object) [
            'score' => null,
            'measured' => false,
            'coverage_label' => 'No accuracy evaluations yet',
            'description' => 'No feedback benchmark or human-reviewed provider feedback is available, so system accuracy has not been measured.',
        ];
    }

    private function benchmarkChecks(): array
    {
        if (! Schema::hasTable('ai_provider_evaluation_runs')
            || ! Schema::hasTable('ai_provider_evaluation_results')
            || ! Schema::hasColumn('ai_provider_evaluation_runs', 'benchmark_version')
            || ! Schema::hasColumn('ai_provider_evaluation_runs', 'status')
            || ! Schema::hasColumn('ai_provider_evaluation_results', 'evidence')) {
            return ['passed' => 0, 'total' => 0, 'cases' => 0];
        }

        $passed = 0;
        $total = 0;
        $cases = 0;
        foreach ([
            AiProviderEvaluationService::BENCHMARK_VERSION,
            AiProviderEvaluationService::USER_REQUEST_COMPARISON_VERSION,
        ] as $version) {
            $runs = AiProviderEvaluationRun::query()
                ->where('benchmark_version', $version)
                ->where('status', 'completed')
                ->latest('id')
                ->limit(5)
                ->get(['id']);

            foreach ($runs as $run) {
                $runPassed = 0;
                $runTotal = 0;
                $runCases = 0;
                $results = AiProviderEvaluationResult::query()
                    ->where('run_id', $run->id)
                    ->where('task_type', 'feedback_generation')
                    ->get(['evidence']);

                foreach ($results as $result) {
                    $evidence = is_array($result->evidence) ? $result->evidence : [];
                    $checkTotal = $evidence['accuracy_checks_total'] ?? null;
                    $checkPassed = $evidence['accuracy_checks_passed'] ?? null;
                    if (! is_numeric($checkTotal) || ! is_numeric($checkPassed)
                        || (int) $checkTotal <= 0 || (int) $checkPassed < 0
                        || (int) $checkPassed > (int) $checkTotal) {
                        continue;
                    }

                    $runPassed += (int) $checkPassed;
                    $runTotal += (int) $checkTotal;
                    $runCases++;
                }

                if ($runTotal > 0) {
                    $passed += $runPassed;
                    $total += $runTotal;
                    $cases += $runCases;
                    break;
                }
            }
        }

        return compact('passed', 'total', 'cases');
    }

    private function humanReview(): array
    {
        if (! Schema::hasTable('interview_answers')
            || ! Schema::hasColumn('interview_answers', 'audit_status')
            || ! Schema::hasColumn('interview_answers', 'ai_provider')) {
            return ['passed' => 0, 'total' => 0];
        }

        $reviewed = InterviewAnswer::query()
            ->whereNotNull('ai_feedback')
            ->where('ai_feedback', '!=', '')
            ->whereNotNull('ai_provider')
            ->where('ai_provider', '!=', '')
            ->whereNotIn('ai_provider', ['local', 'localmodel'])
            ->whereIn('audit_status', ['approved', 'archived', 'flagged']);

        return [
            'passed' => (clone $reviewed)->whereIn('audit_status', ['approved', 'archived'])->count(),
            'total' => $reviewed->count(),
        ];
    }

    private function result(int $passed, int $total, string $coverageLabel, string $description): object
    {
        return (object) [
            'score' => (int) round(($passed / $total) * 100),
            'measured' => true,
            'coverage_label' => $coverageLabel,
            'description' => $description,
        ];
    }
}
