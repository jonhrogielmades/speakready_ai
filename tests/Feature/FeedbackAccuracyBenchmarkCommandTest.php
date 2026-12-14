<?php

namespace Tests\Feature;

use App\Models\AiProviderEvaluationResult;
use App\Models\AiProviderEvaluationRun;
use App\Services\AiProviderEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class FeedbackAccuracyBenchmarkCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
    }

    public function test_it_skips_a_recent_benchmark_with_feedback_results(): void
    {
        $this->evaluationRun(now(), true);
        $service = Mockery::mock(AiProviderEvaluationService::class);
        $service->shouldNotReceive('hasBenchmarkProviders');
        $service->shouldNotReceive('runBenchmark');
        $this->app->instance(AiProviderEvaluationService::class, $service);

        $this->artisan('ai:benchmark-feedback')
            ->expectsOutput('Feedback accuracy benchmark already has feedback results from the last seven days.')
            ->assertSuccessful();
    }

    public function test_it_skips_a_recent_all_failed_feedback_benchmark(): void
    {
        $run = $this->evaluationRun(now(), false);
        AiProviderEvaluationResult::create([
            'run_id' => $run->id,
            'provider_key' => 'openai',
            'provider_name' => 'OpenAI',
            'task_type' => 'feedback_generation',
            'case_key' => 'failed_feedback_case',
            'status' => 'failed',
            'accuracy_score' => 0,
            'evidence' => [],
        ]);
        $service = Mockery::mock(AiProviderEvaluationService::class);
        $service->shouldNotReceive('hasBenchmarkProviders');
        $service->shouldNotReceive('runBenchmark');
        $this->app->instance(AiProviderEvaluationService::class, $service);

        $this->artisan('ai:benchmark-feedback')
            ->expectsOutput('Feedback accuracy benchmark already has feedback results from the last seven days.')
            ->assertSuccessful();
    }

    public function test_it_runs_when_recent_runs_have_no_feedback_results_and_older_results_are_stale(): void
    {
        $this->evaluationRun(now()->subDays(8), true);
        $this->evaluationRun(now(), false);
        $completed = new AiProviderEvaluationRun(['case_count' => 10]);
        $completed->id = 42;
        $service = Mockery::mock(AiProviderEvaluationService::class);
        $service->shouldReceive('hasBenchmarkProviders')->once()->andReturn(true);
        $service->shouldReceive('runBenchmark')->once()->andReturn($completed);
        $this->app->instance(AiProviderEvaluationService::class, $service);

        $this->artisan('ai:benchmark-feedback')
            ->expectsOutput('Feedback accuracy benchmark completed (run #42).')
            ->assertSuccessful();
    }

    public function test_it_does_not_create_empty_runs_without_a_configured_provider(): void
    {
        $service = Mockery::mock(AiProviderEvaluationService::class);
        $service->shouldReceive('hasBenchmarkProviders')->once()->andReturn(false);
        $service->shouldNotReceive('runBenchmark');
        $this->app->instance(AiProviderEvaluationService::class, $service);

        $this->artisan('ai:benchmark-feedback')
            ->expectsOutput('No configured AI provider is available for the feedback accuracy benchmark.')
            ->assertSuccessful();
        $this->assertDatabaseCount('ai_provider_evaluation_runs', 0);
    }

    public function test_it_skips_when_another_benchmark_is_running(): void
    {
        $lock = Cache::lock('ai-feedback-accuracy-benchmark', 60);
        $this->assertTrue($lock->get());
        $service = Mockery::mock(AiProviderEvaluationService::class);
        $service->shouldNotReceive('hasBenchmarkProviders');
        $service->shouldNotReceive('runBenchmark');
        $this->app->instance(AiProviderEvaluationService::class, $service);

        try {
            $this->artisan('ai:benchmark-feedback')
                ->expectsOutput('Feedback accuracy benchmark is already running.')
                ->assertSuccessful();
        } finally {
            $lock->release();
        }
    }

    private function evaluationRun($completedAt, bool $withChecks): AiProviderEvaluationRun
    {
        $run = AiProviderEvaluationRun::create([
            'benchmark_version' => AiProviderEvaluationService::BENCHMARK_VERSION,
            'status' => 'completed',
            'started_at' => $completedAt,
            'completed_at' => $completedAt,
        ]);
        if (! $withChecks) {
            return $run;
        }

        AiProviderEvaluationResult::create([
            'run_id' => $run->id,
            'provider_key' => 'openai',
            'provider_name' => 'OpenAI',
            'task_type' => 'feedback_generation',
            'case_key' => 'feedback_case',
            'status' => 'success',
            'evidence' => ['accuracy_checks_total' => 10, 'accuracy_checks_passed' => 8],
        ]);

        return $run;
    }
}
