<?php

namespace App\Services;

use Throwable;

/**
 * Summarizes repeated, independent audio-to-feedback trials without retaining
 * the audio, transcript, or provider narrative in the result artifact.
 */
class AudioScoreStabilityService
{
    private const SCORE_FIELDS = [
        'score', 'clarity_score', 'relevance_score', 'grammar_score',
        'professionalism_score', 'star_method_score',
    ];

    public function run(int $runs, callable $trial): array
    {
        if ($runs < 2 || $runs > 50) {
            throw new \InvalidArgumentException('Runs must be between 2 and 50.');
        }

        $trials = [];
        for ($number = 1; $number <= $runs; $number++) {
            try {
                $result = $trial($number);
                if (! is_array($result)) {
                    throw new \UnexpectedValueException('Trial returned no result.');
                }
                $trials[] = $this->normalizeTrial($number, $result);
            } catch (Throwable $error) {
                $trials[] = [
                    'run' => $number,
                    'status' => 'failed',
                    'error_type' => $error::class,
                ];
            }
        }

        $successful = array_values(array_filter($trials, fn (array $row): bool => $row['status'] === 'success'));
        $transcriptHashes = array_values(array_unique(array_column($successful, 'transcript_sha256')));
        $scoreStats = [];
        foreach (self::SCORE_FIELDS as $field) {
            $values = array_values(array_filter(
                array_map(fn (array $row) => $row['scores'][$field] ?? null, $successful),
                'is_numeric'
            ));
            $scoreStats[$field] = $this->statistics($values);
        }

        return [
            'requested_runs' => $runs,
            'successful_runs' => count($successful),
            'failed_runs' => $runs - count($successful),
            'transcript_variants' => count($transcriptHashes),
            'same_transcript_on_successful_runs' => count($successful) > 1 && count($transcriptHashes) === 1,
            'interpretation' => count($successful) < 2
                ? 'Insufficient successful runs to measure score variance.'
                : (count($transcriptHashes) === 1
                    ? 'The same transcript was scored on successful runs; score spread measures provider feedback stability for this case.'
                    : 'Transcripts differed; score spread includes speech recognition changes and cannot be attributed to the feedback model alone.'),
            'score_statistics' => $scoreStats,
            'trials' => $trials,
        ];
    }

    private function normalizeTrial(int $number, array $result): array
    {
        $hash = (string) ($result['transcript_sha256'] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
            throw new \UnexpectedValueException('Trial has no valid transcript hash.');
        }

        $scores = [];
        foreach (self::SCORE_FIELDS as $field) {
            $value = $result['scores'][$field] ?? null;
            if ($value === null) {
                $scores[$field] = null;
                continue;
            }
            if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
                throw new \UnexpectedValueException('Trial returned an invalid score.');
            }
            $scores[$field] = round((float) $value, 2);
        }
        if ($scores['score'] === null) {
            throw new \UnexpectedValueException('Trial returned no overall score.');
        }

        return [
            'run' => $number,
            'status' => 'success',
            'transcript_sha256' => $hash,
            'transcription_provider' => mb_substr((string) ($result['transcription_provider'] ?? ''), 0, 40),
            'feedback_provider' => mb_substr((string) ($result['feedback_provider'] ?? ''), 0, 40),
            'elapsed_ms' => max(0, (int) ($result['elapsed_ms'] ?? 0)),
            'scores' => $scores,
        ];
    }

    private function statistics(array $values): ?array
    {
        $count = count($values);
        if ($count === 0) {
            return null;
        }

        $mean = array_sum($values) / $count;
        $sumSquares = array_sum(array_map(fn ($value) => ($value - $mean) ** 2, $values));
        $sampleVariance = $count > 1 ? $sumSquares / ($count - 1) : null;
        $sampleSd = $sampleVariance === null ? null : sqrt($sampleVariance);

        return [
            'n' => $count,
            'mean' => round($mean, 3),
            'min' => min($values),
            'max' => max($values),
            'range' => round(max($values) - min($values), 3),
            'sample_variance' => $sampleVariance === null ? null : round($sampleVariance, 3),
            'sample_standard_deviation' => $sampleSd === null ? null : round($sampleSd, 3),
        ];
    }
}
