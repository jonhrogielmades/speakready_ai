<?php

namespace Tests\Feature;

use App\Jobs\DeleteVoiceRecordings;
use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewReviewFeedback;
use App\Models\InterviewReviewInvite;
use App\Models\InterviewReviewVideo;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\User;
use App\Services\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InterviewHumanReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_video_is_only_available_to_owner_and_active_invited_reviewer(): void
    {
        Storage::fake('local');
        [$owner, $session, $question] = $this->completedAnswer();
        $reviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $stranger = User::factory()->create(['is_admin' => false, 'status' => 'active']);

        $this->actingAs($owner)->postJson(route('interview.human-review.video.upload', [$session, $question]), [
            'video' => $this->sampleVideo(),
            'duration_seconds' => 24,
        ])->assertOk()->assertJsonPath('saved', true);

        $video = InterviewReviewVideo::firstOrFail();
        $this->assertStringStartsWith('private/interview-review-videos/'.$session->id.'/', $video->path);
        $this->assertNull($video->recorded_at);
        Storage::disk('local')->assertExists($video->path);
        $this->actingAs($stranger)->get(route('interview.human-review.video', $video))->assertForbidden();
        $this->actingAs($owner)->get(route('interview.human-review.video', $video))->assertOk();

        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $reviewer->email,
            'reviewer_role' => 'peer',
        ])->assertRedirect();
        $invite = InterviewReviewInvite::firstOrFail();
        $this->actingAs($reviewer)->get(route('interview.human-review.video', $video))->assertOk();
        $this->actingAs($stranger)->get(route('interview.human-review.invite', $invite))->assertForbidden();

        $this->actingAs($owner)->post(route('interview.human-review.invite.revoke', $invite))->assertRedirect();
        $this->actingAs($reviewer)->get(route('interview.human-review.video', $video))->assertForbidden();
    }

    public function test_reviewer_can_save_rubric_and_video_timecodes_but_cannot_review_other_sessions(): void
    {
        Storage::fake('local');
        [$owner, $session, $question] = $this->completedAnswer();
        $reviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $other = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $this->actingAs($owner)->postJson(route('interview.human-review.video.upload', [$session, $question]), [
            'video' => $this->sampleVideo(), 'duration_seconds' => 24,
        ])->assertOk();
        $video = InterviewReviewVideo::firstOrFail();
        // Simulate duration measured by ffprobe; client-reported length is not authoritative.
        $video->update(['duration_seconds' => 24]);
        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $reviewer->email, 'reviewer_role' => 'instructor',
        ])->assertRedirect();
        $invite = InterviewReviewInvite::firstOrFail();
        $this->actingAs($reviewer)->get(route('interview.human-review.invite', $invite))
            ->assertOk()->assertSee('Describe a difficult project.');

        $payload = [
            'clarity_score' => 80, 'relevance_score' => 75,
            'professionalism_score' => 90, 'star_score' => 70,
            'overall_comment' => 'Give a more specific result.',
            'timecodes' => [['at_seconds' => 12, 'comment' => 'State the action here.']],
        ];
        $this->actingAs($other)->post(route('interview.human-review.feedback', [$invite, $video]), $payload)->assertForbidden();
        $this->actingAs($reviewer)->post(route('interview.human-review.feedback', [$invite, $video]), $payload)
            ->assertRedirect(route('interview.human-review.invite', $invite));
        $feedback = InterviewReviewFeedback::with('timecodes')->firstOrFail();
        $this->assertSame(80, $feedback->clarity_score);
        $this->assertSame(12, $feedback->timecodes->first()->at_seconds);
        $this->actingAs($owner)->get(route('interview.human-review.owner', $session))
            ->assertOk()->assertSee('State the action here.');

        $payload['timecodes'][0]['at_seconds'] = 25;
        $this->actingAs($reviewer)->post(route('interview.human-review.feedback', [$invite, $video]), $payload)
            ->assertSessionHasErrors('timecodes');
        $this->assertSame(12, $feedback->fresh()->timecodes->first()->at_seconds);
    }

    public function test_owner_and_invited_reviewer_see_video_beside_saved_transcript(): void
    {
        Storage::fake('local');
        [$owner, $session, $question] = $this->completedAnswer();
        InterviewAnswer::firstOrFail()->update(['delivery_transcript' => 'I explained the debugging steps aloud.']);
        $reviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);

        $this->actingAs($owner)->postJson(route('interview.human-review.video.upload', [$session, $question]), [
            'video' => $this->sampleVideo(),
        ])->assertOk();
        $this->actingAs($owner)->get(route('interview.human-review.owner', $session))
            ->assertOk()
            ->assertSee('aria-label="Saved answer transcript"', false)
            ->assertSee('col-lg-7', false)
            ->assertSee('I explained the debugging steps aloud.');

        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $reviewer->email,
            'reviewer_role' => 'peer',
        ])->assertRedirect();
        $this->actingAs($reviewer)->get(route('interview.human-review.invite', InterviewReviewInvite::firstOrFail()))
            ->assertOk()
            ->assertSee('aria-label="Saved answer transcript"', false)
            ->assertSee('col-lg-7', false)
            ->assertSee('I explained the debugging steps aloud.');
    }

    public function test_deleting_a_session_or_account_queues_review_video_file_cleanup(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$owner, $session, $question] = $this->completedAnswer();
        $this->actingAs($owner)->postJson(route('interview.human-review.video.upload', [$session, $question]), [
            'video' => $this->sampleVideo(), 'duration_seconds' => 8,
        ])->assertOk();
        $path = InterviewReviewVideo::firstOrFail()->path;

        $this->actingAs($owner)->delete(route('user.sessions.destroy', $session))->assertRedirect();
        Queue::assertPushed(DeleteVoiceRecordings::class, fn (DeleteVoiceRecordings $job) =>
            collect($job->recordings)->contains(fn ($file) => $file['path'] === $path)
        );

        [$owner2, $session2, $question2] = $this->completedAnswer();
        $this->actingAs($owner2)->postJson(route('interview.human-review.video.upload', [$session2, $question2]), [
            'video' => $this->sampleVideo(), 'duration_seconds' => 8,
        ])->assertOk();
        $path2 = InterviewReviewVideo::firstOrFail()->path;
        app(AccountDeletionService::class)->permanentlyDelete($owner2);
        Queue::assertPushed(DeleteVoiceRecordings::class, fn (DeleteVoiceRecordings $job) =>
            collect($job->recordings)->contains(fn ($file) => $file['path'] === $path2)
        );
    }

    private function completedAnswer(): array
    {
        $owner = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Human Review Test', 'description' => 'Interview practice',
            'status' => 'active', 'type' => 'core',
        ]);
        $session = InterviewSession::create([
            'user_id' => $owner->id, 'category_id' => $category->id,
            'difficulty' => 'medium', 'target_position' => 'Developer',
            'num_questions' => 1, 'response_mode' => 'text', 'status' => 'completed',
        ]);
        $question = Question::create([
            'category_id' => $category->id, 'interview_session_id' => $session->id,
            'question_text' => 'Describe a difficult project.',
            'difficulty' => 'medium', 'status' => 'active',
        ]);
        InterviewAnswer::create([
            'interview_session_id' => $session->id, 'question_id' => $question->id,
            'answer_text' => 'I debugged an issue and documented the result.',
            'response_mode' => 'text', 'is_skipped' => false,
        ]);

        return [$owner, $session, $question];
    }

    private function sampleVideo(): UploadedFile
    {
        return UploadedFile::fake()->create('answer.mp4', 1, 'video/mp4');
    }
}
