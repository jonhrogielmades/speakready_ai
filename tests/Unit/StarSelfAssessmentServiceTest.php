<?php

namespace Tests\Unit;

use App\Services\StarSelfAssessmentService;
use PHPUnit\Framework\TestCase;

class StarSelfAssessmentServiceTest extends TestCase
{
    public function test_student_checklist_highlights_claims_without_transcript_keyword_cues(): void
    {
        $review = StarSelfAssessmentService::review(
            ['situation' => '1', 'task' => '1', 'action' => '1', 'result' => '1'],
            'During my internship, I was assigned the ticket queue. I reviewed the requests and documented common errors.'
        );

        $this->assertSame(['result'], $review['needs_evidence']);
        $this->assertTrue($review['selected']['action']);
        $this->assertFalse($review['keyword_cues']['result']);
        $this->assertArrayNotHasKey('score', $review);
    }
}
