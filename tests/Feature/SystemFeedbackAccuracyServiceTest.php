<?php

namespace Tests\Feature;

use App\Models\AiProviderEvaluationResult;
use App\Models\AiProviderEvaluationRun;
use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\User;
use App\Services\AiProviderEvaluationService;
use App\Services\SystemFeedbackAccuracyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemFeedbackAccuracyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_uses_latest_feedback_case_scores_and_counts_failed_generation_as_zero(): void
    {
        $old = $this->createEvaluationRun(AiProviderEvaluationService::BENCHMARK_VERSION);
        $this->createEvaluationResult($old, 'openai', 'feedback_generation', 10, 10);

        $benchmark = $this->createEvaluationRun(AiProviderEvaluationService::BENCHMARK_VERSION);
        $this->createEvaluationResult($benchmark, 'openai', 'feedback_generation', 7, 10);
        $this->createEvaluationResult($benchmark, 'gemini', 'feedback_generation', 3, 5, 'failed');
        $this->createEvaluationResult($benchmark, 'openai', 'question_generation', 10, 10);
        AiProviderEvaluationResult::create([
            'run_id' => $benchmark->id,
            'provider_key' => 'cohere',
            'provider_name' => 'Cohere',
            'task_type' => 'feedback_generation',
            'case_key' => 'provider_error',
            'status' => 'failed',
            'accuracy_score' => 0,
            'evidence' => ['warnings' => ['Provider returned no feedback.']],
        ]);
        $this->createEvaluationRun(AiProviderEvaluationService::BENCHMARK_VERSION);

        $comparison = $this->createEvaluationRun(AiProviderEvaluationService::USER_REQUEST_COMPARISON_VERSION);
        $this->createEvaluationResult($comparison, 'groq', 'feedback_generation', 4, 5);

        $snapshot = app(SystemFeedbackAccuracyService::class)->snapshot();

        $this->assertSame(53, $snapshot->score);
        $this->assertTrue($snapshot->measured);
        $this->assertStringContainsString('4 provider feedback evaluation cases across 2 latest run(s)', $snapshot->coverage_label);
        $this->assertStringContainsString('updated ', $snapshot->coverage_label);
    }

    public function test_saved_safeguard_checks_and_human_audits_do_not_become_system_accuracy(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Technical', 'description' => 'Technical questions',
            'status' => 'active', 'type' => 'core',
        ]);
        $session = InterviewSession::create([
            'user_id' => $user->id, 'category_id' => $category->id,
            'difficulty' => 'medium', 'target_position' => 'Developer',
            'num_questions' => 1, 'status' => 'completed',
        ]);
        $question = Question::create([
            'category_id' => $category->id,
            'question_text' => 'How did you verify the fix?',
            'difficulty' => 'medium', 'type' => 'Technical', 'status' => 'active',
        ]);
        $answer = InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => 'I reran the test after the fix.',
            'ai_feedback' => 'The answer names a verification step.',
            'ai_provider' => 'openai',
            'coaching_feedback' => [
                'feedback_quality' => [
                    'checks' => ['question_linked' => true, 'answer_evidence_handled' => true],
                ],
            ],
        ]);

        $saved = app(SystemFeedbackAccuracyService::class)->snapshot();
        $this->assertNull($saved->score);
        $this->assertFalse($saved->measured);

        $answer->forceFill(['audit_status' => 'approved'])->save();
        $reviewed = app(SystemFeedbackAccuracyService::class)->snapshot();
        $this->assertNull($reviewed->score);
        $this->assertFalse($reviewed->measured);

        $flagged = $answer->replicate();
        $flagged->audit_status = 'flagged';
        $flagged->save();
        $mixed = app(SystemFeedbackAccuracyService::class)->snapshot();
        $this->assertNull($mixed->score);
        $this->assertFalse($mixed->measured);
    }

    public function test_it_does_not_invent_a_percentage_without_accuracy_evaluations(): void
    {
        $snapshot = app(SystemFeedbackAccuracyService::class)->snapshot();

        $this->assertNull($snapshot->score);
        $this->assertFalse($snapshot->measured);
        $this->assertStringContainsString('benchmark is needed', $snapshot->description);
    }

    private function createEvaluationRun(string $version): AiProviderEvaluationRun
    {
        return AiProviderEvaluationRun::create([
            'benchmark_version' => $version,
            'status' => 'completed',
        ]);
    }

    private function createEvaluationResult(
        AiProviderEvaluationRun $run,
        string $provider,
        string $task,
        int $passed,
        int $total,
        string $status = 'success'
    ): void {
        AiProviderEvaluationResult::create([
            'run_id' => $run->id,
            'provider_key' => $provider,
            'provider_name' => ucfirst($provider),
            'task_type' => $task,
            'case_key' => $task.'_case',
            'status' => $status,
            'accuracy_score' => (int) round(($passed / $total) * 100),
            'evidence' => [
                'accuracy_checks_passed' => $passed,
                'accuracy_checks_total' => $total,
            ],
        ]);
    }
}
