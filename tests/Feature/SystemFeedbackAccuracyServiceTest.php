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

    public function test_it_uses_latest_feedback_checks_from_all_providers_including_failed_quality_gates(): void
    {
        $old = $this->createEvaluationRun(AiProviderEvaluationService::BENCHMARK_VERSION);
        $this->createEvaluationResult($old, 'openai', 'feedback_generation', 10, 10);

        $benchmark = $this->createEvaluationRun(AiProviderEvaluationService::BENCHMARK_VERSION);
        $this->createEvaluationResult($benchmark, 'openai', 'feedback_generation', 7, 10);
        $this->createEvaluationResult($benchmark, 'gemini', 'feedback_generation', 3, 5, 'failed');
        $this->createEvaluationResult($benchmark, 'openai', 'question_generation', 10, 10);

        $comparison = $this->createEvaluationRun(AiProviderEvaluationService::USER_REQUEST_COMPARISON_VERSION);
        $this->createEvaluationResult($comparison, 'groq', 'feedback_generation', 4, 5);

        $snapshot = app(SystemFeedbackAccuracyService::class)->snapshot();

        $this->assertSame(70, $snapshot->score);
        $this->assertTrue($snapshot->measured);
        $this->assertSame('14/20 benchmark checks passed · 3 feedback cases', $snapshot->coverage_label);
    }

    public function test_saved_safeguard_checks_do_not_become_accuracy_and_human_reviews_do(): void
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
        $this->assertSame(100, $reviewed->score);
        $this->assertSame('1/1 human-approved provider reviews', $reviewed->coverage_label);

        $flagged = $answer->replicate();
        $flagged->audit_status = 'flagged';
        $flagged->save();
        $mixed = app(SystemFeedbackAccuracyService::class)->snapshot();
        $this->assertSame(50, $mixed->score);
        $this->assertSame('1/2 human-approved provider reviews', $mixed->coverage_label);
    }

    public function test_it_does_not_invent_a_percentage_without_accuracy_evaluations(): void
    {
        $snapshot = app(SystemFeedbackAccuracyService::class)->snapshot();

        $this->assertNull($snapshot->score);
        $this->assertFalse($snapshot->measured);
        $this->assertStringContainsString('has not been measured', $snapshot->description);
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
