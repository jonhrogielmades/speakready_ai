<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\User;
use App\Services\PendingVoiceRecordingService;
use App\Services\VoiceTranscriptionProofService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InterviewVoiceReferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_answer_can_reuse_a_verified_transcription_recording_without_reupload(): void
    {
        Storage::fake('local');
        [$user, $session, $question] = $this->interview();
        $transcript = 'I tested the rollout with the team and fixed the issue.';
        $pcm = str_repeat("\0\0", 8_000);
        $wave = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8_000, 16_000, 2, 16).'data'.pack('V', strlen($pcm)).$pcm;
        $audio = UploadedFile::fake()->createWithContent('answer.wav', $wave)->mimeType('audio/wav');
        $proof = app(VoiceTranscriptionProofService::class)->issue($user->id, $session->id, $question->id, $audio, $transcript, 'openai');
        $reference = app(PendingVoiceRecordingService::class)->store($audio, $user->id, $session->id, $question->id);

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->post(route('interview.answer'), [
                'session_id' => $session->id,
                'question_id' => $question->id,
                'response_mode' => 'voice',
                'speech_transcript' => $transcript,
                'voice_recording_transcription_status' => 'transcribed',
                'voice_transcription_proof' => $proof,
                'voice_recording_reference' => $reference,
                'voice_recording_duration_seconds' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $answer = InterviewAnswer::where('interview_session_id', $session->id)->where('question_id', $question->id)->firstOrFail();
        $this->assertSame($transcript, $answer->delivery_transcript);
        $this->assertSame('transcribed_verified', $answer->voice_recording_transcription_status);
    }

    public function test_invalid_recording_reference_returns_a_retryable_error_without_saving_answer(): void
    {
        [$user, $session, $question] = $this->interview();

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.answer'), [
                'session_id' => $session->id,
                'question_id' => $question->id,
                'speech_transcript' => 'A draft answer.',
                'voice_recording_reference' => 'invalid-reference',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'recording_reference_invalid');

        $this->assertDatabaseCount('interview_answers', 0);
    }

    private function interview(): array
    {
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Job Interview', 'description' => 'Interview practice', 'status' => 'active', 'type' => 'core',
        ]);
        $session = InterviewSession::create([
            'user_id' => $user->id, 'category_id' => $category->id, 'difficulty' => 'medium',
            'target_position' => 'Developer', 'num_questions' => 1, 'coach_focus_mode' => 'balanced',
            'response_mode' => 'voice', 'status' => 'in_progress',
        ]);
        $question = Question::create([
            'category_id' => $category->id, 'interview_session_id' => $session->id,
            'question_text' => 'Describe a difficult project.', 'difficulty' => 'medium', 'status' => 'active',
        ]);

        return [$user, $session, $question];
    }
}
