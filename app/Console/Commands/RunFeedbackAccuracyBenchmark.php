<?php

namespace App\Console\Commands;

use App\Models\AiProviderEvaluationResult;
use App\Models\AiProviderEvaluationRun;
use App\Services\AiProviderEvaluationService;
use App\Support\AiProviderEvaluationSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunFeedbackAccuracyBenchmark extends Command
{
    protected $signature = 'ai:benchmark-feedback';

    protected $description = 'Refresh the provider benchmark evidence used for Feedback Center system accuracy';

    public function handle(AiProviderEvaluationService $evaluations): int
    {
        $lock = Cache::lock('ai-feedback-accuracy-benchmark', 7200);
        if (! $lock->get()) {
            $this->info('Feedback accuracy benchmark is already running.');

            return self::SUCCESS;
        }

        try {
            AiProviderEvaluationSchema::ensure();

            if ($this->hasFreshFeedbackResults()) {
                $this->info('Feedback accuracy benchmark already has feedback results from the last seven days.');

                return self::SUCCESS;
            }

            if (! $evaluations->hasBenchmarkProviders()) {
                $this->info('No configured AI provider is available for the feedback accuracy benchmark.');

                return self::SUCCESS;
            }

            $run = $evaluations->runBenchmark();
            if ((int) $run->case_count === 0) {
                $this->warn('Benchmark finished without any provider cases.');

                return self::SUCCESS;
            }

            $this->info('Feedback accuracy benchmark completed (run #'.$run->id.').');

            return self::SUCCESS;
        } catch (Throwable $error) {
            Log::error('Feedback accuracy benchmark failed.', ['error_type' => $error::class]);
            $this->error('Feedback accuracy benchmark failed. Check the application log.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function hasFreshFeedbackResults(): bool
    {
        $recentRunIds = AiProviderEvaluationRun::query()
            ->where('benchmark_version', AiProviderEvaluationService::BENCHMARK_VERSION)
            ->where('status', 'completed')
            ->where('completed_at', '>=', now()->subDays(7))
            ->pluck('id');

        if ($recentRunIds->isEmpty()) {
            return false;
        }

        return AiProviderEvaluationResult::query()
            ->whereIn('run_id', $recentRunIds)
            ->where('task_type', 'feedback_generation')
            ->exists();
    }
}
