<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewAnswerProviderReview;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\User;
use App\Services\PreparedAnswerReviewService;
use App\Services\SessionFeedbackMetricsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionFeedbackMetricsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reports_no_session_measurement_without_observed_reviews(): void
    {
        $metrics = app(SessionFeedbackMetricsService::class)->forSession(null);

        $this->assertNull($metrics->accuracy->score);
        $this->assertNull($metrics->reliability->score);
        $this->assertFalse($metrics->accuracy->measured);
        $this->assertFalse($metrics->reliability->measured);
    }

    public function test_each_interview_uses_its_own_human_and_provider_review_outcomes(): void
    {
        [$first, $question] = $this->sessionAndQuestion();
        $approved = $this->answer($first, $question, 'approved');
        $flagged = $this->answer($first, $question, 'flagged');
        $this->preparedReview($approved, 'verified');
        $this->preparedReview($flagged, 'failed');

        [$second, $otherQuestion] = $this->sessionAndQuestion($first->user);
        $otherApproved = $this->answer($second, $otherQuestion, 'approved');
        $this->preparedReview($otherApproved, 'failed');

        $service = app(SessionFeedbackMetricsService::class);
        $firstMetrics = $service->forSession($first);
        $secondMetrics = $service->forSession($second);

        $this->assertSame(50, $firstMetrics->accuracy->score);
        $this->assertSame(50, $firstMetrics->reliability->score);
        $this->assertSame('1/2 human-reviewed provider answers approved · latest interview', $firstMetrics->accuracy->coverage_label);
        $this->assertSame('1/2 current provider answer reviews verified · latest interview', $firstMetrics->reliability->coverage_label);
        $this->assertSame(100, $secondMetrics->accuracy->score);
        $this->assertSame(0, $secondMetrics->reliability->score);
        $this->assertSame('0/1 current provider answer reviews verified · latest interview', $secondMetrics->reliability->coverage_label);
    }

    public function test_a_final_review_without_prepared_answer_results_does_not_invent_a_rate(): void
    {
        [$session, $question] = $this->sessionAndQuestion();
        $this->answer($session, $question, 'under_review');
        $session->feedback_status = 'verified';
        $session->save();

        $metrics = app(SessionFeedbackMetricsService::class)->forSession($session);

        $this->assertNull($metrics->accuracy->score);
        $this->assertNull($metrics->reliability->score);
        $this->assertFalse($metrics->reliability->measured);
    }

    private function sessionAndQuestion(?User $user = null): array
    {
        $user ??= User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Technical', 'description' => 'Technical questions',
            'status' => 'active', 'type' => 'core',
        ]);
        $session = InterviewSession::create([
            'user_id' => $user->id, 'category_id' => $category->id,
            'difficulty' => 'medium', 'target_position' => 'Developer',
            'num_questions' => 2, 'status' => 'completed',
        ]);
        $question = Question::create([
            'category_id' => $category->id,
            'question_text' => 'How did you verify the fix?',
            'difficulty' => 'medium', 'type' => 'Technical', 'status' => 'active',
        ]);

        return [$session, $question];
    }

    private function answer(InterviewSession $session, Question $question, string $auditStatus): InterviewAnswer
    {
        return InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => 'I reproduced the issue and verified the fix.',
            'ai_feedback' => 'The answer describes a verification step.',
            'ai_provider' => 'openai',
            'audit_status' => $auditStatus,
        ])->load('question');
    }

    private function preparedReview(InterviewAnswer $answer, string $status): void
    {
        $prepared = app(PreparedAnswerReviewService::class);
        InterviewAnswerProviderReview::create([
            'interview_session_id' => $answer->interview_session_id,
            'interview_answer_id' => $answer->id,
            'status' => $status,
            'input_fingerprint' => $prepared->inputFingerprint($answer->interviewSession, $answer),
            'provider_key' => 'openai',
            'payload' => $status === 'verified' ? [
                'id' => $answer->id,
                'evaluation_source' => 'ai_evidence_validated',
                'answer_review_source' => 'ai_provider',
                'provider_narratives_verified' => true,
                'feedback_quality' => ['status' => 'verified', 'completeness_percent' => 100],
            ] : null,
        ]);
    }
}
