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
        $this->assertContains('During', $review['keyword_tags']['situation']);
        $this->assertContains('assigned', $review['keyword_tags']['task']);
        $this->assertContains('I reviewed', $review['keyword_tags']['action']);
        $this->assertSame([], $review['keyword_tags']['result']);
        $this->assertArrayNotHasKey('score', $review);
    }

    public function test_it_tags_transcript_cues_but_does_not_treat_hypothetical_results_as_evidence(): void
    {
        $review = StarSelfAssessmentService::review(
            ['situation' => true, 'task' => true, 'action' => true, 'result' => true],
            'During my internship, my task was to reduce wait times. I reviewed the queue and resolved the backlog. As a result, response time improved by 20%.'
        );

        $this->assertSame([], $review['needs_evidence']);
        $this->assertContains('task', $review['keyword_tags']['task']);
        $this->assertContains('I reviewed', $review['keyword_tags']['action']);
        $this->assertContains('improved', $review['keyword_tags']['result']);
        $this->assertArrayNotHasKey('score', $review);

        $hypothetical = StarSelfAssessmentService::review(
            ['result' => true],
            'I reviewed the queue. If I had more time, response time would improve.'
        );

        $this->assertSame(['result'], $hypothetical['needs_evidence']);
        $this->assertSame([], $hypothetical['keyword_tags']['result']);
    }
}
