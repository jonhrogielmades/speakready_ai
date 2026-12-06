<?php

namespace Tests\Feature;

use App\Jobs\GenerateInterviewFeedback;
use App\Models\InterviewSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReviewStatusPresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unstarted_or_stale_review_is_shown_as_pending_while_recovery_can_run(): void
    {
        Queue::fake();
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);

        foreach ([null, 'verified'] as $savedStatus) {
            $session = InterviewSession::create([
                'user_id' => $user->id,
                'difficulty' => 'medium',
                'target_position' => 'Software Engineer',
                'status' => 'completed',
                'feedback_status' => $savedStatus,
            ]);

            $this->actingAs($user)->get(route('user.review', $session))
                ->assertOk()
                ->assertSee('data-review-status="pending"', false)
                ->assertSee('AI provider analysis is in progress.');

            $this->actingAs($user)->getJson(route('user.review.status', $session))
                ->assertOk()
                ->assertJsonPath('status', 'pending');

            if ($savedStatus === null) {
                Queue::assertNothingPushed();
                continue;
            }

            $this->assertSame('pending', $session->fresh()->feedback_status);
            Queue::assertPushed(GenerateInterviewFeedback::class, fn (GenerateInterviewFeedback $job): bool =>
                $job->sessionId === $session->id && $job->userId === $user->id);
            Queue::assertPushed(GenerateInterviewFeedback::class, 1);

            $this->actingAs($user)->get(route('user.review', $session))->assertOk();
            Queue::assertPushed(GenerateInterviewFeedback::class, 1);
        }
    }
}
