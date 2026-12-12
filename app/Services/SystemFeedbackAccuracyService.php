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
                $benchmark['cases'].' feedback cases · '.$benchmark['total'].' benchmark checks',
                'System feedback accuracy is the share of automated checks passed by AI providers on feedback-generation benchmark and saved-answer comparison cases. It does not measure the factual correctness of every feedback claim.'
            );
        }

        $audit = $this->humanReview();
        if ($audit['total'] > 0) {
            return $this->result(
                $audit['passed'],
                $audit['total'],
                $audit['total'].' provider feedback reviews',
                'System feedback accuracy uses the share of AI provider feedback approved by human reviewers. This reflects reviewed answers, not every response the system has generated.'
            );
        }

        $saved = $this->savedFeedbackChecks();
        if ($saved['total'] > 0) {
            return $this->result(
                $saved['passed'],
                $saved['total'],
                $saved['answers'].' provider answers · '.$saved['total'].' feedback checks',
                'System feedback accuracy uses internal checks on saved AI provider feedback and user answers. These checks do not independently verify every factual claim.'
            );
        }

        return (object) [
            'score' => 0,
            'measured' => false,
            'coverage_label' => '0 evaluated feedback checks',
            'description' => 'No provider feedback accuracy measurements have been recorded yet. The 0% display means there are no evaluated checks, not that measured accuracy is zero.',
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

    private function savedFeedbackChecks(): array
    {
        if (! Schema::hasTable('interview_answers')
            || ! Schema::hasColumn('interview_answers', 'coaching_feedback')
            || ! Schema::hasColumn('interview_answers', 'ai_provider')) {
            return ['passed' => 0, 'total' => 0, 'answers' => 0];
        }

        $passed = 0;
        $total = 0;
        $answers = 0;
        $records = InterviewAnswer::query()
            ->whereNotNull('ai_provider')
            ->where('ai_provider', '!=', '')
            ->whereNotIn('ai_provider', ['local', 'localmodel'])
            ->whereNotNull('coaching_feedback')
            ->latest('id')
            ->limit(200)
            ->get(['coaching_feedback']);

        foreach ($records as $record) {
            $checks = data_get($record->coaching_feedback, 'feedback_quality.checks');
            if (! is_array($checks) || $checks === []) {
                continue;
            }

            foreach ($checks as $check) {
                if (! is_bool($check)) {
                    continue;
                }
                $total++;
                $passed += (int) $check;
            }
            $answers++;
        }

        return compact('passed', 'total', 'answers');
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
