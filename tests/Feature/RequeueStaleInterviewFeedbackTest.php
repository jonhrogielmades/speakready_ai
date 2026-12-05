<?php

namespace Tests\Feature;

use App\Jobs\GenerateInterviewFeedback;
use App\Jobs\GenerateSessionProviderPreview;
use App\Models\Category;
use App\Models\InterviewSession;
use App\Models\User;
use App\Services\DetailedFeedbackReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class RequeueStaleInterviewFeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_provider_reviews_are_requeued_while_fresh_and_exhausted_reviews_are_left_alone(): void
    {
        Queue::fake();
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);
        $category = Category::create(['title' => 'Technical']);
        $pending = $this->makeReviewSession($user, $category, 'pending', 1);
        $processing = $this->makeReviewSession($user, $category, 'processing', 2);
        $failed = $this->makeReviewSession($user, $category, 'failed', 3);
        $fresh = $this->makeReviewSession($user, $category, 'pending', 0);
        $exhausted = $this->makeReviewSession($user, $category, 'failed', 9);
        $exhaustedProcessing = $this->makeReviewSession($user, $category, 'processing', 9);

        $this->backdate($pending, 4);
        $this->backdate($failed, 16);
        $this->backdate($exhausted, 20);
        $processing->forceFill(['feedback_started_at' => now()->subMinutes(6)])->save();
        $exhaustedProcessing->forceFill(['feedback_started_at' => now()->subMinutes(6)])->save();

        $this->artisan('feedback:requeue-stale')->assertSuccessful()
            ->expectsOutput('Requeued 3 provider feedback reviews.');

        Queue::assertPushed(GenerateInterviewFeedback::class, 3);
        Queue::assertPushed(GenerateSessionProviderPreview::class, 3);
        $queuedIds = Queue::pushed(GenerateInterviewFeedback::class)
            ->map(fn (GenerateInterviewFeedback $job): int => $job->sessionId)
            ->sort()->values()->all();
        $this->assertSame(collect([$pending->id, $processing->id, $failed->id])->sort()->values()->all(), $queuedIds);
        $this->assertSame('pending', $processing->fresh()->feedback_status);
        $this->assertSame('pending', $failed->fresh()->feedback_status);
        $this->assertSame('pending', $fresh->fresh()->feedback_status);
        $this->assertSame('failed', $exhausted->fresh()->feedback_status);
        $this->assertSame('failed', $exhaustedProcessing->fresh()->feedback_status);
    }

    public function test_corrected_provider_configuration_can_requeue_terminal_authentication_failure(): void
    {
        Queue::fake();
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);
        $category = Category::create(['title' => 'Technical']);
        $authentication = $this->makeReviewSession($user, $category, 'processing', 9);
        $authentication->forceFill([
            'feedback_failure_code' => 'provider_authentication',
            'feedback_started_at' => now()->subMinutes(6),
        ])->save();
        $unrelated = $this->makeReviewSession($user, $category, 'failed', 9);
        $unrelated->forceFill(['feedback_failure_code' => 'provider_timeout'])->save();
        $this->backdate($unrelated, 20);

        $this->artisan('feedback:requeue-stale')->assertSuccessful()
            ->expectsOutput('Requeued 0 provider feedback reviews.');
        Queue::assertNothingPushed();
        $this->assertSame('failed', $authentication->fresh()->feedback_status);
        $this->assertSame('provider_authentication', $authentication->fresh()->feedback_failure_code);

        $this->artisan('feedback:requeue-stale --reset-config-failures')->assertSuccessful()
            ->expectsOutput('Requeued 1 provider feedback reviews.');
        Queue::assertPushed(GenerateInterviewFeedback::class, 1);
        Queue::assertPushed(GenerateSessionProviderPreview::class, 1);
        $this->assertSame('pending', $authentication->fresh()->feedback_status);
        $this->assertSame(0, $authentication->fresh()->feedback_attempts);
        $this->assertSame('failed', $unrelated->fresh()->feedback_status);
    }

    public function test_operator_can_reset_terminal_review_failures_without_resetting_configuration_failures(): void
    {
        Queue::fake();
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);
        $category = Category::create(['title' => 'Technical']);
        $reviewSessions = collect([
            'provider_review_failed', 'provider_response_rejected',
            'provider_invalid_response', 'retry_limit_exceeded',
        ])->map(function (string $code) use ($user, $category): InterviewSession {
            $session = $this->makeReviewSession($user, $category, 'failed', 9);
            $session->forceFill(['feedback_failure_code' => $code])->save();
            return $session;
        });
        $configuration = $this->makeReviewSession($user, $category, 'failed', 9);
        $configuration->forceFill(['feedback_failure_code' => 'provider_authentication'])->save();
        $unknown = $this->makeReviewSession($user, $category, 'failed', 9);
        $unknown->forceFill(['feedback_failure_code' => 'future_failure_code'])->save();

        $this->artisan('feedback:requeue-stale')->assertSuccessful()
            ->expectsOutput('Requeued 0 provider feedback reviews.');
        Queue::assertNothingPushed();

        $this->artisan('feedback:requeue-stale --reset-review-failures --limit=2')->assertSuccessful()
            ->expectsOutput('Requeued 2 provider feedback reviews.');
        $this->artisan('feedback:requeue-stale --reset-review-failures --limit=2')->assertSuccessful()
            ->expectsOutput('Requeued 2 provider feedback reviews.');

        $queuedIds = Queue::pushed(GenerateInterviewFeedback::class)
            ->map(fn (GenerateInterviewFeedback $job): int => $job->sessionId)
            ->sort()->values()->all();
        $this->assertSame($reviewSessions->pluck('id')->sort()->values()->all(), $queuedIds);
        Queue::assertPushed(GenerateSessionProviderPreview::class, 4);
        foreach ($reviewSessions as $session) {
            $this->assertSame('pending', $session->fresh()->feedback_status);
            $this->assertSame(0, $session->fresh()->feedback_attempts);
            $this->assertNull($session->fresh()->feedback_failure_code);
        }
        $this->assertSame('failed', $configuration->fresh()->feedback_status);
        $this->assertSame('failed', $unknown->fresh()->feedback_status);
    }

    public function test_stale_verified_and_untracked_reports_are_requeued_once_without_touching_a_current_report(): void
    {
        Queue::fake();
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);
        $category = Category::create(['title' => 'Technical']);
        $stale = $this->makeReviewSession($user, $category, 'verified', 9);
        $current = $this->makeReviewSession($user, $category, 'verified', 1);
        $legacy = $this->makeReviewSession($user, $category, null, 0);
        $unknown = $this->makeReviewSession($user, $category, 'legacy', 0);

        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock) use ($current): void {
            $mock->shouldReceive('shouldRefreshWithProvider')
                ->andReturnUsing(fn (InterviewSession $session): bool => $session->id !== $current->id);
        });

        $this->artisan('feedback:requeue-stale')->assertSuccessful()
            ->expectsOutput('Requeued 3 provider feedback reviews.');

        $queuedIds = Queue::pushed(GenerateInterviewFeedback::class)
            ->map(fn (GenerateInterviewFeedback $job): int => $job->sessionId)
            ->sort()->values()->all();
        $this->assertSame(collect([$stale->id, $legacy->id, $unknown->id])->sort()->values()->all(), $queuedIds);
        Queue::assertPushed(GenerateSessionProviderPreview::class, 3);
        $this->assertSame('pending', $stale->fresh()->feedback_status);
        $this->assertSame(0, $stale->fresh()->feedback_attempts);
        $this->assertSame('pending', $legacy->fresh()->feedback_status);
        $this->assertSame('pending', $unknown->fresh()->feedback_status);
        $this->assertSame('verified', $current->fresh()->feedback_status);
        $this->assertSame(1, $current->fresh()->feedback_attempts);

        $this->artisan('feedback:requeue-stale')->assertSuccessful()
            ->expectsOutput('Requeued 0 provider feedback reviews.');
        Queue::assertPushed(GenerateInterviewFeedback::class, 3);
    }

    public function test_bounded_audit_reaches_stale_report_after_current_reports(): void
    {
        Queue::fake();
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);
        $category = Category::create(['title' => 'Technical']);
        for ($i = 0; $i < 100; $i++) {
            $this->makeReviewSession($user, $category, 'verified', 1);
        }
        $stale = $this->makeReviewSession($user, $category, 'verified', 1);
        $this->mock(DetailedFeedbackReviewService::class, function (MockInterface $mock) use ($stale): void {
            $mock->shouldReceive('shouldRefreshWithProvider')
                ->andReturnUsing(fn (InterviewSession $session): bool => $session->id === $stale->id);
        });

        $this->artisan('feedback:requeue-stale --limit=1')->assertSuccessful()
            ->expectsOutput('Requeued 0 provider feedback reviews.');
        Queue::assertNothingPushed();

        $this->artisan('feedback:requeue-stale --limit=1')->assertSuccessful()
            ->expectsOutput('Requeued 1 provider feedback reviews.');
        Queue::assertPushed(GenerateInterviewFeedback::class, 1);
        $this->assertSame('pending', $stale->fresh()->feedback_status);
    }

    private function makeReviewSession(User $user, Category $category, ?string $status, int $attempts): InterviewSession
    {
        return InterviewSession::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'difficulty' => 'medium',
            'target_position' => 'Database Developer',
            'status' => 'completed',
            'feedback_status' => $status,
            'feedback_attempts' => $attempts,
        ]);
    }

    private function backdate(InterviewSession $session, int $minutes): void
    {
        $session->timestamps = false;
        $session->forceFill(['updated_at' => now()->subMinutes($minutes)])->save();
        $session->timestamps = true;
    }
}
