<?php

namespace Tests\Feature;

use App\Services\DetailedFeedbackReviewService;
use ReflectionMethod;
use Tests\TestCase;

class ProviderSummaryUnicodePersistenceTest extends TestCase
{
    public function test_saved_summary_construction_preserves_validated_wide_character_text(): void
    {
        $summary = 'The support handoff answer describes the candidate action. '
            .str_repeat('界', 340)
            .' The candidate documented missed approvals and confirmed the final handoff with a supervisor.';

        $this->assertLessThanOrEqual(700, mb_strlen($summary));
        $this->assertGreaterThan(700, mb_strwidth($summary));

        $method = new ReflectionMethod(DetailedFeedbackReviewService::class, 'sessionCoachingSummary');
        $saved = $method->invoke(
            $this->app->make(DetailedFeedbackReviewService::class),
            collect(),
            ['overall_summary' => $summary],
            ['review_policy_version' => 1],
            []
        );

        $this->assertSame($summary, $saved['overall_summary']);
        $this->assertSame('ai_provider_validated', $saved['overall_summary_source']);
    }
}
