<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Deterministic, local measurements of an uploaded audio signal.
 * Energy is only a proxy for speech: noise and other speakers can affect it.
 */
final class AudioAcousticAnalysisService
{
    private const SAMPLE_RATE = 8000;
    private const MAX_SECONDS = 300;
    private const FRAME_SECONDS = 0.02;
    private const PAUSE_SECONDS = 0.30;

    /**
     * Use decoded fractional seconds for elapsed WPM only when they agree with
     * the server-verified, whole-second recording duration.
     */
    public static function elapsedPaceDurationSeconds(array $analysis, int $verifiedRoundedSeconds): float
    {
        if ($verifiedRoundedSeconds <= 0 || ($analysis['status'] ?? null) !== 'measured'
            || ! is_numeric($analysis['analyzed_seconds'] ?? null)) {
            return (float) $verifiedRoundedSeconds;
        }

        $decodedSeconds = (float) $analysis['analyzed_seconds'];
        if (! is_finite($decodedSeconds) || $decodedSeconds < 1.0
            || abs($decodedSeconds - $verifiedRoundedSeconds) > 0.55) {
            return (float) $verifiedRoundedSeconds;
        }

        return $decodedSeconds;
    }

    public function analyze(UploadedFile $audioFile, ?int $verifiedDurationSeconds = null): array
    {
        $path = $audioFile->getRealPath();
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            return $this->unavailable('audio_file_unreadable');
        }

        // A normal PCM WAV can be measured even where ffmpeg is not installed.
        $wave = $this->analyzeWaveFile($path, $verifiedDurationSeconds);
        if ($wave !== null) {
            return $wave;
        }

        $command = trim((string) config('services.local_speech.ffmpeg_command', 'ffmpeg'));
        if ($command === '') {
            return $this->unavailable('ffmpeg_not_configured');
        }

        // Decode at a bounded rate and length. Audio stays on the application server.
        $process = new Process([
            $command, '-nostdin', '-v', 'error', '-i', $path,
            '-map', '0:a:0', '-vn', '-ac', '1', '-ar', (string) self::SAMPLE_RATE,
            '-t', (string) self::MAX_SECONDS, '-f', 's16le', 'pipe:1',
        ]);
        $process->setTimeout(25);

        try {
            $process->run();
        } catch (Throwable) {
            return $this->unavailable('ffmpeg_unavailable');
        }

        if (! $process->isSuccessful()) {
            return $this->unavailable('audio_decode_failed');
        }

        return $this->analyzePcm($process->getOutput(), self::SAMPLE_RATE, $verifiedDurationSeconds);
    }

    private function analyzeWaveFile(string $path, ?int $verifiedDurationSeconds): ?array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $header = fread($handle, 12);
        fclose($handle);
        if (! is_string($header) || strlen($header) < 12
            || substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 4) !== 'WAVE') {
            return null;
        }
        $contents = @file_get_contents($path);
        if (! is_string($contents) || strlen($contents) < 44) {
            return null;
        }

        $format = $channels = $sampleRate = $bitsPerSample = null;
        $dataOffset = $dataLength = null;
        for ($offset = 12, $length = strlen($contents); $offset + 8 <= $length;) {
            $chunkId = substr($contents, $offset, 4);
            $chunkLength = unpack('V', substr($contents, $offset + 4, 4))[1];
            $chunkStart = $offset + 8;
            if ($chunkStart + $chunkLength > $length) {
                break;
            }
            if ($chunkId === 'fmt ' && $chunkLength >= 16) {
                $format = unpack('v', substr($contents, $chunkStart, 2))[1];
                $channels = unpack('v', substr($contents, $chunkStart + 2, 2))[1];
                $sampleRate = unpack('V', substr($contents, $chunkStart + 4, 4))[1];
                $bitsPerSample = unpack('v', substr($contents, $chunkStart + 14, 2))[1];
            } elseif ($chunkId === 'data') {
                $dataOffset = $chunkStart;
                $dataLength = $chunkLength;
            }
            $offset = $chunkStart + $chunkLength + ($chunkLength % 2);
        }

        if ($format !== 1 || ! in_array($channels, [1, 2], true) || $bitsPerSample !== 16
            || ! is_int($sampleRate) || $sampleRate < 4000 || $sampleRate > 48000
            || $dataOffset === null || $dataLength === null) {
            return null;
        }

        $frameBytes = $channels * 2;
        $sourceFrames = min(intdiv($dataLength, $frameBytes), $sampleRate * self::MAX_SECONDS);
        if ($sourceFrames < (int) ($sampleRate * 0.3)) {
            return $this->unavailable('audio_too_short');
        }
        if ($sampleRate === self::SAMPLE_RATE && $channels === 1) {
            return $this->analyzePcm(
                substr($contents, $dataOffset, $sourceFrames * $frameBytes),
                self::SAMPLE_RATE,
                $verifiedDurationSeconds
            );
        }

        $outputFrames = (int) floor($sourceFrames * self::SAMPLE_RATE / $sampleRate);
        $pcm = '';
        for ($index = 0; $index < $outputFrames; $index++) {
            $sourceIndex = (int) floor($index * $sampleRate / self::SAMPLE_RATE);
            $sourceOffset = $dataOffset + $sourceIndex * $frameBytes;
            $left = unpack('v', substr($contents, $sourceOffset, 2))[1];
            $signed = $left >= 32768 ? $left - 65536 : $left;
            if ($channels === 2) {
                $right = unpack('v', substr($contents, $sourceOffset + 2, 2))[1];
                $signed = (int) round(($signed + ($right >= 32768 ? $right - 65536 : $right)) / 2);
            }
            $pcm .= pack('v', $signed < 0 ? $signed + 65536 : $signed);
        }

        return $this->analyzePcm($pcm, self::SAMPLE_RATE, $verifiedDurationSeconds);
    }

    /** Analyze little-endian, signed 16-bit mono PCM. Public for deterministic tests. */
    public function analyzePcm(string $pcm, int $sampleRate = self::SAMPLE_RATE, ?int $verifiedDurationSeconds = null): array
    {
        if ($sampleRate < 4000 || $sampleRate > 48000) {
            return $this->unavailable('unsupported_sample_rate');
        }

        $frameSamples = max(1, (int) round($sampleRate * self::FRAME_SECONDS));
        $frameBytes = $frameSamples * 2;
        $frameCount = intdiv(strlen($pcm), $frameBytes);
        if ($frameCount < 15) {
            return $this->unavailable('audio_too_short');
        }

        $energies = [];
        for ($frame = 0; $frame < $frameCount; $frame++) {
            $samples = unpack('v*', substr($pcm, $frame * $frameBytes, $frameBytes));
            $sumSquares = 0.0;
            foreach ($samples as $sample) {
                $signed = $sample >= 32768 ? $sample - 65536 : $sample;
                $normalized = $signed / 32768;
                $sumSquares += $normalized * $normalized;
            }
            $energies[] = sqrt($sumSquares / $frameSamples);
        }

        $sortedEnergies = $energies;
        sort($sortedEnergies, SORT_NUMERIC);
        $floor = $this->percentile($sortedEnergies, 0.20);
        $high = $this->percentile($sortedEnergies, 0.90);
        if ($high < 0.004) {
            return $this->unavailable('no_usable_audio_energy');
        }

        $threshold = max(0.004, min($high * 0.8, $floor + max(0.003, ($high - $floor) * 0.25)));
        if ($floor >= 0.01 && $floor >= $high * 0.20) {
            // When quiet speech fills the low-energy quantile, keep it in the
            // pitch and volume profile instead of calling it silence.
            $threshold = min($threshold, $floor * 0.8);
        }
        $active = array_map(static fn (float $energy): bool => $energy >= $threshold, $energies);

        // Fill brief gaps inside an utterance; longer silent runs remain pauses.
        $lastActive = null;
        for ($frame = 0; $frame < $frameCount; $frame++) {
            if (! $active[$frame]) {
                continue;
            }
            if ($lastActive !== null && $frame - $lastActive <= 5) {
                for ($gap = $lastActive + 1; $gap < $frame; $gap++) {
                    $active[$gap] = true;
                }
            }
            $lastActive = $frame;
        }

        $firstActive = array_search(true, $active, true);
        if ($firstActive === false || $lastActive === null) {
            return $this->unavailable('no_speech_energy_detected');
        }

        $pauseFrames = max(1, (int) ceil(self::PAUSE_SECONDS / self::FRAME_SECONDS));
        $pauseCount = 0;
        $longPauseFrames = 0;
        $silentRun = 0;
        $activeEnergiesDb = [];
        for ($frame = $firstActive; $frame <= $lastActive; $frame++) {
            if (! $active[$frame]) {
                $silentRun++;
                continue;
            }
            if ($silentRun >= $pauseFrames) {
                $pauseCount++;
                $longPauseFrames += $silentRun;
            }
            $silentRun = 0;
            $activeEnergiesDb[] = 20 * log10(max(0.000001, $energies[$frame]));
        }

        $spanSeconds = ($lastActive - $firstActive + 1) * self::FRAME_SECONDS;
        $pauseAdjustedSeconds = max(self::FRAME_SECONDS, $spanSeconds - $longPauseFrames * self::FRAME_SECONDS);
        $analyzedSeconds = $frameCount * self::FRAME_SECONDS;
        $partial = ($verifiedDurationSeconds !== null && $verifiedDurationSeconds > $analyzedSeconds + 1)
            || $analyzedSeconds >= self::MAX_SECONDS - self::FRAME_SECONDS;

        sort($activeEnergiesDb, SORT_NUMERIC);
        $pitchSamples = [];
        $pitchStep = max(5, (int) ceil($frameCount / 500));
        for ($frame = $firstActive; $frame <= $lastActive; $frame += $pitchStep) {
            if (! $active[$frame] || $energies[$frame] < $threshold) {
                continue;
            }
            $pitch = $this->estimatePitch($pcm, $frame * $frameBytes, $sampleRate);
            if ($pitch !== null) {
                $pitchSamples[] = $pitch;
            }
        }
        sort($pitchSamples, SORT_NUMERIC);
        $pitchMeasured = count($pitchSamples) >= 5;

        return [
            'status' => $partial ? 'partial' : 'measured',
            'source' => 'local_pcm_energy_autocorrelation',
            'sample_rate_hz' => $sampleRate,
            'analyzed_seconds' => round($analyzedSeconds, 2),
            'speech_span_seconds' => round($spanSeconds, 2),
            'pause_adjusted_seconds' => round($pauseAdjustedSeconds, 2),
            'pause_count' => $pauseCount,
            'pause_seconds' => round($longPauseFrames * self::FRAME_SECONDS, 2),
            'pause_threshold_ms' => (int) round(self::PAUSE_SECONDS * 1000),
            'energy_threshold_rms' => round($threshold, 5),
            'volume_median_dbfs' => round($this->percentile($activeEnergiesDb, 0.5), 1),
            'volume_variation_db' => round($this->percentile($activeEnergiesDb, 0.9) - $this->percentile($activeEnergiesDb, 0.1), 1),
            'pitch_status' => $pitchMeasured ? 'measured' : 'not_measured',
            'pitch_median_hz' => $pitchMeasured ? round($this->percentile($pitchSamples, 0.5), 1) : null,
            'pitch_variation_hz' => $pitchMeasured ? round($this->percentile($pitchSamples, 0.9) - $this->percentile($pitchSamples, 0.1), 1) : null,
            'pitch_sample_count' => count($pitchSamples),
            'limitation' => $partial
                ? 'Only the first five minutes were analyzed. Audio energy can include noise or other speakers, and pitch is estimated only from periodic frames.'
                : 'Audio energy can include noise or other speakers. Pitch is estimated only from periodic frames; these signals do not measure confidence or emotion.',
        ];
    }

    private function estimatePitch(string $pcm, int $offset, int $sampleRate): ?float
    {
        $windowSamples = (int) round($sampleRate * 0.04);
        if (strlen($pcm) - $offset < $windowSamples * 2) {
            return null;
        }
        $raw = unpack('v*', substr($pcm, $offset, $windowSamples * 2));
        $samples = [];
        foreach ($raw as $value) {
            $samples[] = ($value >= 32768 ? $value - 65536 : $value) / 32768;
        }
        $mean = array_sum($samples) / $windowSamples;
        foreach ($samples as &$value) {
            $value -= $mean;
        }
        unset($value);

        $bestCorrelation = 0.0;
        $bestLag = null;
        // Include higher and lower adult voice fundamentals. A narrower band
        // can mistake a higher voice for its octave-lower autocorrelation peak.
        $minLag = (int) floor($sampleRate / 500);
        $maxLag = min($windowSamples - 2, (int) ceil($sampleRate / 70));
        for ($lag = $minLag; $lag <= $maxLag; $lag++) {
            $dot = $left = $right = 0.0;
            for ($index = 0; $index < $windowSamples - $lag; $index++) {
                $a = $samples[$index];
                $b = $samples[$index + $lag];
                $dot += $a * $b;
                $left += $a * $a;
                $right += $b * $b;
            }
            $correlation = $dot / sqrt(max(0.000000001, $left * $right));
            if ($correlation > $bestCorrelation + 0.015) {
                $bestCorrelation = $correlation;
                $bestLag = $lag;
            }
        }

        return $bestLag !== null && $bestCorrelation >= 0.72
            ? $sampleRate / $bestLag
            : null;
    }

    /** @param array<int, float> $sorted */
    private function percentile(array $sorted, float $fraction): float
    {
        if ($sorted === []) {
            return 0.0;
        }
        $position = (count($sorted) - 1) * $fraction;
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        return $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($position - $lower);
    }

    private function unavailable(string $reason): array
    {
        return [
            'status' => 'not_measured',
            'source' => 'local_pcm_energy_autocorrelation',
            'reason' => $reason,
            'limitation' => 'Local acoustic measurements were unavailable for this recording.',
        ];
    }
}
