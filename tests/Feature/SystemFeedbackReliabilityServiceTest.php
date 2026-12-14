<?php

namespace Tests\Feature;

use App\Models\AiProviderLog;
use App\Models\Category;
use App\Models\GameLevel;
use App\Models\InterviewSession;
use App\Models\User;
use App\Services\SystemFeedbackReliabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemFeedbackReliabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_final_feedback_delivery_per_interview_instead_of_provider_attempts(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        for ($i = 0; $i < 8; $i++) {
            $this->createSession($user, 'verified');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->createSession($user, 'failed');
        }

        $this->createSession($user, 'pending');
        $this->createSession($user, 'processing');
        $this->createSession($user, 'verified', now()->subDays(31));
        $this->createSession($user, 'verified', null, ['status' => 'pending']);

        $category = Category::create([
            'title' => 'Technical', 'description' => 'Technical questions',
            'status' => 'active', 'type' => 'core',
        ]);
        $level = GameLevel::create([
            'category_id' => $category->id,
            'level_number' => 1,
            'title' => 'Practice game',
        ]);
        $this->createSession($user, 'verified', null, ['game_level_id' => $level->id]);

        foreach (['failed', 'rejected', 'rejected'] as $status) {
            AiProviderLog::create([
                'module' => 'feedback_generation',
                'endpoint' => 'openai',
                'status' => $status,
            ]);
        }

        $snapshot = app(SystemFeedbackReliabilityService::class)->snapshot();

        $this->assertSame(80, $snapshot->score);
        $this->assertTrue($snapshot->measured);
        $this->assertSame('8/10 completed interviews received verified AI feedback · last 30 days', $snapshot->coverage_label);
        $this->assertStringContainsString('Each interview counts once', $snapshot->description);
    }

    public function test_it_distinguishes_no_final_outcomes_from_measured_failures(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $this->createSession($user, 'pending');

        $unmeasured = app(SystemFeedbackReliabilityService::class)->snapshot();
        $this->assertNull($unmeasured->score);
        $this->assertFalse($unmeasured->measured);

        $this->createSession($user, 'failed');
        $failed = app(SystemFeedbackReliabilityService::class)->snapshot();
        $this->assertSame(0, $failed->score);
        $this->assertTrue($failed->measured);
        $this->assertSame('0/1 completed interviews received verified AI feedback · last 30 days', $failed->coverage_label);
    }

    public function test_it_does_not_force_a_measured_rate_into_the_requested_range(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $this->createSession($user, 'verified');

        $snapshot = app(SystemFeedbackReliabilityService::class)->snapshot();

        $this->assertSame(100, $snapshot->score);
        $this->assertSame('1/1 completed interviews received verified AI feedback · last 30 days', $snapshot->coverage_label);
    }

    private function createSession(User $user, string $feedbackStatus, $createdAt = null, array $overrides = []): InterviewSession
    {
        $session = InterviewSession::create(array_merge([
            'user_id' => $user->id,
            'status' => 'completed',
            'feedback_status' => $feedbackStatus,
        ], $overrides));

        if ($createdAt) {
            $session->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
        }

        return $session;
    }
}
