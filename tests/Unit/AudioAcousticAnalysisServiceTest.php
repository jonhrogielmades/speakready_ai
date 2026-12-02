<?php

namespace Tests\Unit;

use App\Http\Controllers\InterviewController;
use App\Services\AudioAcousticAnalysisService;
use App\Services\EvidenceBasedCoachingService;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class AudioAcousticAnalysisServiceTest extends TestCase
{
    public function test_local_pcm_analysis_detects_a_pause_pitch_and_volume_without_ai(): void
    {
        $analysis = (new AudioAcousticAnalysisService)->analyzePcm(
            $this->tone(180, 1.0).$this->silence(0.6).$this->tone(180, 1.0),
            8000,
            3
        );

        $this->assertSame('measured', $analysis['status']);
        $this->assertSame('local_pcm_energy_autocorrelation', $analysis['source']);
        $this->assertSame(1, $analysis['pause_count']);
        $this->assertGreaterThanOrEqual(0.58, $analysis['pause_seconds']);
        $this->assertSame('measured', $analysis['pitch_status']);
        $this->assertGreaterThan(160, $analysis['pitch_median_hz']);
        $this->assertLessThan(200, $analysis['pitch_median_hz']);
        $this->assertIsFloat($analysis['volume_variation_db']);
    }

    public function test_silent_audio_does_not_produce_acoustic_claims(): void
    {
        $analysis = (new AudioAcousticAnalysisService)->analyzePcm($this->silence(1.0));

        $this->assertSame('not_measured', $analysis['status']);
        $this->assertSame('no_usable_audio_energy', $analysis['reason']);
    }

    public function test_local_pitch_and_volume_profile_captures_higher_voice_and_modulation(): void
    {
        $analysis = (new AudioAcousticAnalysisService)->analyzePcm(
            $this->tone(180, 1.0, 8000, 6000).$this->tone(400, 1.0, 8000, 18000),
            8000,
            2
        );

        $this->assertSame('measured', $analysis['pitch_status']);
        $this->assertGreaterThan(150, $analysis['pitch_variation_hz']);
        $this->assertGreaterThan(7, $analysis['volume_variation_db']);

        $higherVoice = (new AudioAcousticAnalysisService)->analyzePcm($this->tone(400, 1.0));
        $this->assertGreaterThan(380, $higherVoice['pitch_median_hz']);
        $this->assertLessThan(420, $higherVoice['pitch_median_hz']);
    }

    public function test_pcm_wave_upload_uses_the_local_fallback_decoder(): void
    {
        $pcm = $this->tone(180, 1.0).$this->silence(0.6).$this->tone(180, 1.0);
        $format = pack('vvVVvv', 1, 1, 8000, 16000, 2, 16);
        $chunks = 'WAVE'.'fmt '.pack('V', strlen($format)).$format.'data'.pack('V', strlen($pcm)).$pcm;
        $path = tempnam(sys_get_temp_dir(), 'sr-wave-');
        file_put_contents($path, 'RIFF'.pack('V', strlen($chunks)).$chunks);

        try {
            $upload = new UploadedFile($path, 'answer.wav', 'audio/wav', null, true);
            $analysis = (new AudioAcousticAnalysisService)->analyze($upload, 3);
            $this->assertSame('measured', $analysis['status']);
            $this->assertSame(1, $analysis['pause_count']);
        } finally {
            @unlink($path);
        }
    }

    public function test_feedback_uses_server_acoustic_pause_count_and_labels_both_paces(): void
    {
        $analysis = (new AudioAcousticAnalysisService)->analyzePcm(
            $this->tone(180, 1.0).$this->silence(0.6).$this->tone(180, 1.0),
            8000,
            3
        );
        $service = new EvidenceBasedCoachingService;
        $transcript = 'I organized the queue and finished the review with a clear result.';
        $metrics = [
            'response_mode' => 'voice',
            'voice_duration' => 3,
            'pause_count' => 99,
            'acoustic_analysis' => $analysis,
        ];
        $observation = $service->normalizeObservationData([], $transcript, $metrics, false);

        $this->assertSame(1, $observation['delivery']['pause_count']);
        $this->assertNotNull($observation['delivery']['pause_adjusted_wpm']);
        $feedback = $service->forAnswer($transcript, null, $metrics, $observation);
        $this->assertSame(1, $feedback['delivery']['evidence']['pause_count']);
        $this->assertArrayHasKey('pitch_median_hz', $feedback['delivery']['evidence']);
        $this->assertStringContainsString('elapsed speaking pace', $feedback['delivery']['observation']);
        $this->assertStringContainsString('pace excluding those pauses', $feedback['delivery']['observation']);
    }

    public function test_partial_audio_does_not_extrapolate_a_pause_adjusted_pace(): void
    {
        $analysis = (new AudioAcousticAnalysisService)->analyzePcm($this->tone(180, 2.0), 8000, 10);
        $observation = (new EvidenceBasedCoachingService)->normalizeObservationData(
            [],
            'I organized the queue and completed the review.',
            ['response_mode' => 'voice', 'voice_duration' => 10, 'acoustic_analysis' => $analysis],
            false
        );

        $this->assertSame('partial', $analysis['status']);
        $this->assertNull($observation['delivery']['pause_adjusted_wpm']);
    }

    public function test_persisted_pause_count_comes_from_server_audio_not_client_claim(): void
    {
        $method = new ReflectionMethod(InterviewController::class, 'deliveryMetricsFrom');
        $controller = new InterviewController;
        $input = [
            'response_mode' => 'voice',
            '_voice_duration_verified' => true,
            'voice_duration' => 10,
            'pause_count' => 99,
            '_acoustic_analysis' => ['status' => 'measured', 'pause_count' => 2],
        ];

        $measured = $method->invoke($controller, $input, 'I completed a clear result.');
        $unmeasured = $method->invoke($controller, array_diff_key($input, ['_acoustic_analysis' => true]), 'I completed a clear result.');
        $this->assertSame(2, $measured['pause_count']);
        $this->assertSame(0, $unmeasured['pause_count']);
    }

    public function test_elapsed_wpm_uses_verified_fractional_audio_duration(): void
    {
        $analysis = (new AudioAcousticAnalysisService)->analyzePcm($this->tone(180, 2.5), 8000, 3);
        $transcript = 'one two three four five six seven eight';
        $observation = (new EvidenceBasedCoachingService)->normalizeObservationData(
            [],
            $transcript,
            ['response_mode' => 'voice', 'voice_duration' => 3, 'acoustic_analysis' => $analysis],
            false
        );

        $this->assertSame(2.5, $observation['delivery']['pace_duration_seconds']);
        $this->assertSame(192, $observation['delivery']['wpm']);

        $method = new ReflectionMethod(InterviewController::class, 'deliveryMetricsFrom');
        $persisted = $method->invoke(new InterviewController, [
            'response_mode' => 'voice',
            '_voice_duration_verified' => true,
            'voice_duration' => 3,
            '_acoustic_analysis' => $analysis,
        ], $transcript);
        $this->assertSame(192, $persisted['wpm']);
    }

    public function test_fractional_duration_is_rejected_for_partial_or_inconsistent_audio(): void
    {
        $this->assertSame(3.0, AudioAcousticAnalysisService::elapsedPaceDurationSeconds([
            'status' => 'partial', 'analyzed_seconds' => 2.5,
        ], 3));
        $this->assertSame(3.0, AudioAcousticAnalysisService::elapsedPaceDurationSeconds([
            'status' => 'measured', 'analyzed_seconds' => 2.2,
        ], 3));
    }

    private function tone(int $hertz, float $seconds, int $sampleRate = 8000, int $amplitude = 12000): string
    {
        $pcm = '';
        $sampleCount = (int) round($seconds * $sampleRate);
        for ($index = 0; $index < $sampleCount; $index++) {
            $signed = (int) round($amplitude * sin(2 * M_PI * $hertz * $index / $sampleRate));
            $pcm .= pack('v', $signed < 0 ? $signed + 65536 : $signed);
        }

        return $pcm;
    }

    private function silence(float $seconds, int $sampleRate = 8000): string
    {
        return str_repeat("\0\0", (int) round($seconds * $sampleRate));
    }
}
