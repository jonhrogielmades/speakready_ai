<?php

namespace Tests\Feature;

use App\Jobs\GenerateInterviewFeedback;
use App\Jobs\GenerateAnswerProviderFeedback;
use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\User;
use App\Services\DetailedFeedbackReviewService;
use App\Services\PreparedAnswerReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class RealtimeReviewProgressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_final_job_waits_for_preparing_answers_before_full_provider_request(): void
    {
        [$user, $session] = $this->completedSession();
        $this->mock(PreparedAnswerReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('progressForSession')->once()->andReturn([
                'total' => 3, 'verified' => 1, 'pending' => 1, 'processing' => 1, 'failed' => 0,
            ]);
            $mock->shouldReceive('preparedReviewsForSession')->once()->andReturn(null);
        });
        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('shouldRefreshWithProvider')->twice()->andReturn(true);
            $mock->shouldNotReceive('refreshWithProvidersIfNeeded');
            $mock->shouldNotReceive('finalizeFromPreparedAnswers');
        });

        $initialKey = 'feedback-answer-initial-preparation:'.$session->id;
        Cache::put($initialKey, true, now()->addMinutes(3));
        try {
            $this->app->call([new GenerateInterviewFeedback($session->id, $user->id), 'handle']);
        } finally {
            Cache::forget($initialKey);
        }

        $this->assertSame('pending', $session->fresh()->feedback_status);
        $this->assertSame(0, (int) $session->fresh()->feedback_attempts);
        Queue::assertPushed(GenerateInterviewFeedback::class, 1);
    }

    public function test_final_job_starts_missing_focused_reviews_once_before_full_provider_request(): void
    {
        [$user, $session] = $this->completedSession();
        $question = Question::create([
            'category_id' => $session->category_id,
            'interview_session_id' => $session->id,
            'question_text' => 'How did you resolve a delayed order?',
            'type' => 'Behavioral',
            'difficulty' => 'medium',
            'status' => 'active',
        ]);
        $answer = InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => 'I checked the order status and updated the customer.',
            'response_mode' => 'text',
        ]);
        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('shouldRefreshWithProvider')->times(4)->andReturn(true);
            $mock->shouldNotReceive('refreshWithProvidersIfNeeded');
        });

        try {
            $this->app->call([new GenerateInterviewFeedback($session->id, $user->id), 'handle']);
            $this->app->call([new GenerateInterviewFeedback($session->id, $user->id), 'handle']);
        } finally {
            Cache::forget('feedback-answer-initial-preparation:'.$session->id);
        }

        $this->assertSame('pending', $session->fresh()->feedback_status);
        $this->assertSame(0, (int) $session->fresh()->feedback_attempts);
        Queue::assertPushed(GenerateAnswerProviderFeedback::class, fn ($job) =>
            $job->sessionId === $session->id && $job->answerId === $answer->id);
        Queue::assertPushed(GenerateAnswerProviderFeedback::class, 1);
        Queue::assertPushed(GenerateInterviewFeedback::class, 2);
    }

    public function test_manual_retry_waits_for_newly_queued_answer_recovery_without_a_claimed_row(): void
    {
        [$user, $session] = $this->completedSession();
        $session->forceFill(['feedback_attempts' => 5, 'feedback_failure_code' => 'provider_review_failed'])->save();
        $waitKey = 'feedback-answer-recovery-wait:'.$session->id;
        Cache::put($waitKey, true, now()->addMinutes(10));
        $this->mock(PreparedAnswerReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('progressForSession')->once()->andReturn([
                'total' => 2, 'verified' => 0, 'pending' => 2, 'processing' => 0, 'failed' => 0,
            ]);
            $mock->shouldReceive('preparedReviewsForSession')->once()->andReturn(null);
        });
        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('shouldRefreshWithProvider')->twice()->andReturn(true);
            $mock->shouldNotReceive('refreshWithProvidersIfNeeded');
        });

        try {
            $this->app->call([new GenerateInterviewFeedback($session->id, $user->id), 'handle']);
        } finally {
            Cache::forget($waitKey);
        }

        $this->assertSame('pending', $session->fresh()->feedback_status);
        $this->assertSame(5, (int) $session->fresh()->feedback_attempts);
        Queue::assertPushed(GenerateInterviewFeedback::class, 1);
    }

    public function test_terminally_failed_answer_preparation_does_not_hold_full_fallback(): void
    {
        [$user, $session] = $this->completedSession();
        $session->forceFill(['feedback_attempts' => 1, 'feedback_failure_code' => 'provider_review_failed'])->save();
        $waitKey = 'feedback-answer-recovery-wait:'.$session->id;
        Cache::put($waitKey, true, now()->addMinutes(10));
        $this->mock(PreparedAnswerReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('progressForSession')->once()->andReturn([
                'total' => 2, 'verified' => 0, 'pending' => 1, 'processing' => 0, 'failed' => 1,
            ]);
            $mock->shouldReceive('preparedReviewsForSession')->twice()->andReturn(null);
        });
        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('shouldRefreshWithProvider')->twice()->andReturn(true);
            $mock->shouldReceive('refreshWithProvidersIfNeeded')->once()
                ->andThrow(new RuntimeException('Full provider fallback attempted.'));
        });

        try {
            $this->app->call([new GenerateInterviewFeedback($session->id, $user->id), 'handle']);
            $this->fail('The full provider fallback should have been attempted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Full provider fallback attempted.', $error->getMessage());
        } finally {
            Cache::forget($waitKey);
        }

        Queue::assertNotPushed(GenerateInterviewFeedback::class);
    }

    public function test_initial_preparation_failure_stops_waiting_and_attempts_full_review(): void
    {
        [$user, $session] = $this->completedSession();
        $initialKey = 'feedback-answer-initial-preparation:'.$session->id;
        Cache::put($initialKey, true, now()->addMinutes(3));
        $this->mock(PreparedAnswerReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('progressForSession')->once()->andReturn([
                'total' => 1, 'verified' => 0, 'pending' => 0, 'processing' => 0, 'failed' => 1,
            ]);
            $mock->shouldReceive('preparedReviewsForSession')->twice()->andReturn(null);
        });
        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('shouldRefreshWithProvider')->twice()->andReturn(true);
            $mock->shouldReceive('refreshWithProvidersIfNeeded')->once()
                ->andThrow(new RuntimeException('Full provider fallback attempted.'));
        });

        try {
            $this->app->call([new GenerateInterviewFeedback($session->id, $user->id), 'handle']);
            $this->fail('The full provider fallback should have been attempted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Full provider fallback attempted.', $error->getMessage());
        } finally {
            Cache::forget($initialKey);
        }

        $this->assertSame(1, (int) $session->fresh()->feedback_attempts);
        Queue::assertNotPushed(GenerateInterviewFeedback::class);
    }

    public function test_review_status_reports_live_answer_progress(): void
    {
        [$user, $session] = $this->completedSession();
        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('shouldRefreshWithProvider')->twice()->andReturn(true);
        });
        $this->mock(PreparedAnswerReviewService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('progressForSession')->twice()->andReturn([
                'total' => 3, 'verified' => 2, 'pending' => 0, 'processing' => 1, 'failed' => 0,
            ]);
            $mock->shouldReceive('currentVisibleReviewsForSession')->twice()->andReturn([
                10 => ['feedback' => 'Provider feedback for the saved answer.'],
                11 => ['feedback' => 'More provider feedback for the saved answer.'],
            ]);
        });

        $this->actingAs($user)->getJson(route('user.review.status', $session->id))
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('retry_after_ms', 2000)
            ->assertJsonPath('verified_answers', 2)
            ->assertJsonPath('total_answers', 3)
            ->assertJsonPath('message', 'AI feedback prepared for 2 of 3 answers. Reviewing the rest now.');

        $session->forceFill(['feedback_status' => 'failed'])->save();
        $this->actingAs($user)->getJson(route('user.review.status', $session->id))
            ->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('verified_answers', 2)
            ->assertJsonPath('total_answers', 3)
            ->assertJsonPath('message', 'Provider AI feedback for 2 of 3 answers is available below. Retry the final AI summary.');

        Queue::assertNothingPushed();
    }

    /** @return array{User, InterviewSession} */
    private function completedSession(): array
    {
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);
        $category = Category::create(['title' => 'Behavioral']);
        $session = InterviewSession::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'difficulty' => 'medium',
            'target_position' => 'Support Specialist',
            'status' => 'completed',
            'feedback_status' => 'pending',
            'feedback_attempts' => 0,
        ]);

        return [$user, $session];
    }
}
