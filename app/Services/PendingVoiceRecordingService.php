<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Short-lived private upload reuse; never accepts a client-provided filesystem path. */
class PendingVoiceRecordingService
{
    public const TTL_SECONDS = 1800;
    public const DIRECTORY = 'private/pending-voice';
    private const MAX_USER_BYTES = 64 * 1024 * 1024;
    private const MAX_USER_FILES = 12;

    public function store(UploadedFile $audio, int $userId, int $sessionId, int $questionId): string
    {
        $this->makeRoom($userId, (int) $audio->getSize());
        $id = (string) Str::uuid();
        $extension = strtolower($audio->getClientOriginalExtension());
        if (! in_array($extension, ['webm', 'wav', 'ogg', 'mp3', 'mp4', 'm4a'], true)) {
            $extension = 'webm';
        }
        $path = self::DIRECTORY.'/'.$userId.'/'.$id.'.'.$extension;
        $stream = fopen($audio->getRealPath(), 'rb');
        if ($stream === false) {
            throw new InvalidArgumentException('Recording could not be read.');
        }
        try {
            if (! Storage::disk('local')->put($path, $stream)) {
                throw new InvalidArgumentException('Recording could not be cached.');
            }
        } finally {
            fclose($stream);
        }

        return Crypt::encryptString(json_encode([
            'id' => $id, 'extension' => $extension, 'user_id' => $userId,
            'session_id' => $sessionId, 'question_id' => $questionId,
            'sha256' => hash_file('sha256', $audio->getRealPath()),
            'expires_at' => now()->timestamp + self::TTL_SECONDS,
        ], JSON_THROW_ON_ERROR));
    }

    public function resolve(string $token, int $userId, int $sessionId, int $questionId): UploadedFile
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($data)
                || ($data['user_id'] ?? null) !== $userId
                || ($data['session_id'] ?? null) !== $sessionId
                || ($data['question_id'] ?? null) !== $questionId
                || ! is_int($data['expires_at'] ?? null) || $data['expires_at'] <= now()->timestamp
                || ! Str::isUuid($data['id'] ?? '')
                || ! in_array($data['extension'] ?? '', ['webm', 'wav', 'ogg', 'mp3', 'mp4', 'm4a'], true)) {
                throw new InvalidArgumentException('Invalid recording reference.');
            }
            $path = Storage::disk('local')->path(self::DIRECTORY.'/'.$userId.'/'.$data['id'].'.'.$data['extension']);
            if (! is_file($path) || ! hash_equals((string) ($data['sha256'] ?? ''), hash_file('sha256', $path))) {
                throw new InvalidArgumentException('Recording reference is unavailable.');
            }

            // The bytes were originally validated as an HTTP upload by transcribe().
            return new UploadedFile($path, 'recording.'.$data['extension'], null, null, true);
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('Recording reference is invalid or expired.', 0, $error);
        }
    }

    public function prune(): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;
        foreach ($disk->allFiles(self::DIRECTORY) as $path) {
            if ($disk->lastModified($path) <= now()->timestamp - self::TTL_SECONDS && $disk->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function makeRoom(int $userId, int $incomingBytes): void
    {
        $disk = Storage::disk('local');
        $files = [];
        foreach ($disk->files(self::DIRECTORY.'/'.$userId) as $path) {
            $modified = $disk->lastModified($path);
            if ($modified <= now()->timestamp - self::TTL_SECONDS) {
                $disk->delete($path);
            } else {
                $files[] = ['path' => $path, 'modified' => $modified, 'size' => $disk->size($path)];
            }
        }
        usort($files, static fn (array $a, array $b): int => $a['modified'] <=> $b['modified']);
        $bytes = array_sum(array_column($files, 'size'));
        while ($files !== [] && (count($files) >= self::MAX_USER_FILES || $bytes + $incomingBytes > self::MAX_USER_BYTES)) {
            $oldest = array_shift($files);
            $disk->delete($oldest['path']);
            $bytes -= $oldest['size'];
        }
    }
}
