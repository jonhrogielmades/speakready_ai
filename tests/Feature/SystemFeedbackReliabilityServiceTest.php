<?php

namespace Tests\Feature;

use App\Models\AiProviderLog;
use App\Services\SystemFeedbackReliabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemFeedbackReliabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_real_feedback_provider_attempts_and_failures(): void
    {
        foreach (['success', 'repaired', 'rejected'] as $status) {
            AiProviderLog::create([
                'module' => 'feedback_generation',
                'endpoint' => 'openai',
                'status' => $status,
            ]);
        }
        AiProviderLog::create([
            'module' => 'question_generation',
            'endpoint' => 'openai',
            'status' => 'success',
        ]);

        $snapshot = app(SystemFeedbackReliabilityService::class)->snapshot();

        $this->assertSame(67, $snapshot->score);
        $this->assertTrue($snapshot->measured);
        $this->assertSame('2/3 successful feedback requests · last 30 days', $snapshot->coverage_label);
    }

    public function test_it_distinguishes_no_requests_from_measured_failures(): void
    {
        $unmeasured = app(SystemFeedbackReliabilityService::class)->snapshot();
        $this->assertNull($unmeasured->score);
        $this->assertFalse($unmeasured->measured);

        AiProviderLog::create([
            'module' => 'feedback_generation',
            'endpoint' => 'gemini',
            'status' => 'failed',
        ]);

        $failed = app(SystemFeedbackReliabilityService::class)->snapshot();
        $this->assertSame(0, $failed->score);
        $this->assertTrue($failed->measured);
        $this->assertSame('0/1 successful feedback requests · last 30 days', $failed->coverage_label);
    }
}
