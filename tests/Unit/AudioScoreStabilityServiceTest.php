<?php

namespace Tests\Unit;

use App\Services\AudioScoreStabilityService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AudioScoreStabilityServiceTest extends TestCase
{
    public function test_ten_identical_transcripts_produce_a_reproducible_score_variance_report(): void
    {
        $calls = 0;
        $report = (new AudioScoreStabilityService)->run(10, function (int $run) use (&$calls): array {
            $calls++;

            return [
                'transcript_sha256' => hash('sha256', 'same transcript'),
                'transcription_provider' => 'test-asr',
                'feedback_provider' => 'test-provider',
                'scores' => ['score' => $run <= 5 ? 80 : 90, 'clarity_score' => 85],
            ];
        });

        $this->assertSame(10, $calls);
        $this->assertSame(10, $report['successful_runs']);
        $this->assertSame(0, $report['failed_runs']);
        $this->assertTrue($report['same_transcript_on_successful_runs']);
        $this->assertSame(85.0, $report['score_statistics']['score']['mean']);
        $this->assertSame(10.0, $report['score_statistics']['score']['range']);
        $this->assertEqualsWithDelta(27.778, $report['score_statistics']['score']['sample_variance'], 0.001);
        $this->assertEqualsWithDelta(5.27, $report['score_statistics']['score']['sample_standard_deviation'], 0.01);
        $this->assertArrayNotHasKey('transcript', $report['trials'][0]);
    }

    public function test_changed_asr_and_failed_trials_are_reported_without_misattributing_variance_to_the_llm(): void
    {
        $report = (new AudioScoreStabilityService)->run(3, function (int $run): array {
            if ($run === 3) {
                throw new RuntimeException('Private audio text should not be copied into the report.');
            }

            return [
                'transcript_sha256' => hash('sha256', 'transcript '.$run),
                'scores' => ['score' => $run === 1 ? 70 : 80],
            ];
        });

        $this->assertSame(2, $report['successful_runs']);
        $this->assertSame(1, $report['failed_runs']);
        $this->assertSame(2, $report['transcript_variants']);
        $this->assertFalse($report['same_transcript_on_successful_runs']);
        $this->assertStringContainsString('cannot be attributed', $report['interpretation']);
        $this->assertStringNotContainsString('Private audio text', json_encode($report));
    }
}
