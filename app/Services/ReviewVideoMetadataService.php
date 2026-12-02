<?php

namespace App\Services;

use Symfony\Component\Process\Process;

final class ReviewVideoMetadataService
{
    public function durationSeconds(string $absolutePath): ?int
    {
        $binary = trim((string) config('services.review_video.ffprobe_binary', 'ffprobe'));
        if ($binary === '' || ! is_file($absolutePath)) {
            return null;
        }

        try {
            $process = new Process([
                $binary, '-v', 'error', '-show_entries', 'format=duration',
                '-of', 'default=noprint_wrappers=1:nokey=1', $absolutePath,
            ]);
            $process->setTimeout(8);
            $process->run();
            if (! $process->isSuccessful()) {
                return null;
            }

            $duration = trim($process->getOutput());
            if (! is_numeric($duration) || (float) $duration <= 0 || (float) $duration > 3600) {
                return null;
            }

            return max(1, (int) ceil((float) $duration));
        } catch (\Throwable) {
            return null;
        }
    }
}
