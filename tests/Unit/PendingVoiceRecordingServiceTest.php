<?php

namespace Tests\Unit;

use App\Services\PendingVoiceRecordingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class PendingVoiceRecordingServiceTest extends TestCase
{
    public function test_private_reference_reuses_identical_bytes_and_rejects_other_scopes(): void
    {
        Storage::fake('local');
        $service = new PendingVoiceRecordingService;
        $token = $service->store(UploadedFile::fake()->createWithContent('answer.webm', 'original recording bytes'), 4, 8, 12);
        $file = $service->resolve($token, 4, 8, 12);
        $this->assertSame('original recording bytes', file_get_contents($file->getRealPath()));
        foreach ([[5, 8, 12], [4, 9, 12], [4, 8, 13]] as $scope) {
            try {
                $service->resolve($token, ...$scope);
                $this->fail('A different user, session or question cannot reuse the recording.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Recording reference is invalid or expired.', $exception->getMessage());
            }
        }
    }

    public function test_expired_and_tampered_references_are_rejected(): void
    {
        Storage::fake('local');
        $service = new PendingVoiceRecordingService;
        $token = $service->store(UploadedFile::fake()->createWithContent('answer.webm', 'bytes'), 4, 8, 12);
        $path = $service->resolve($token, 4, 8, 12)->getRealPath();
        file_put_contents($path, 'changed');
        try { $service->resolve($token, 4, 8, 12); $this->fail('Changed bytes must be rejected.'); }
        catch (InvalidArgumentException) { $this->assertTrue(true); }
        file_put_contents($path, 'bytes');
        $this->travel(31)->minutes();
        $this->expectException(InvalidArgumentException::class);
        $service->resolve($token, 4, 8, 12);
    }

    public function test_pruning_deletes_expired_files_without_touching_fresh_audio(): void
    {
        Storage::fake('local');
        $service = new PendingVoiceRecordingService;
        $token = $service->store(UploadedFile::fake()->createWithContent('answer.webm', 'old bytes'), 4, 8, 12);
        $path = $service->resolve($token, 4, 8, 12)->getRealPath();
        $service->store(UploadedFile::fake()->createWithContent('answer.webm', 'new bytes'), 4, 8, 13);
        touch($path, now()->timestamp - 1900);
        clearstatcache();
        $this->assertSame(1, $service->prune());
        $this->assertCount(1, Storage::disk('local')->allFiles(PendingVoiceRecordingService::DIRECTORY));
    }

    public function test_cache_caps_pending_files_per_user(): void
    {
        Storage::fake('local');
        $service = new PendingVoiceRecordingService;
        for ($i = 1; $i <= 15; $i++) {
            $service->store(UploadedFile::fake()->createWithContent('answer.webm', 'bytes'), 4, 8, $i);
        }
        $this->assertCount(12, Storage::disk('local')->allFiles(PendingVoiceRecordingService::DIRECTORY.'/4'));
    }
}
