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
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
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
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $this->actingAs($admin)->post(route('admin.review-instructors.verify', $reviewer), [
            'affiliation' => 'Campus Career Center',
            'verification_basis' => 'Confirmed through the official staff directory.',
            'verification_confirmed' => '1',
        ])->assertRedirect(route('admin.review-instructors.index'));
        $reviewer->refresh();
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
        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $reviewer->email, 'reviewer_role' => 'peer',
        ])->assertSessionHasErrors('reviewer_role');
        $this->assertSame('instructor', $invite->fresh()->reviewer_role);

        $payload['timecodes'][0]['at_seconds'] = 25;
        $this->actingAs($reviewer)->post(route('interview.human-review.feedback', [$invite, $video]), $payload)
            ->assertSessionHasErrors('timecodes');
        $this->assertSame(12, $feedback->fresh()->timecodes->first()->at_seconds);
    }

    public function test_only_an_admin_can_verify_an_instructor_and_unverified_users_cannot_receive_instructor_invitations(): void
    {
        Storage::fake('local');
        [$owner, $session, $question] = $this->completedAnswer();
        $reviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $this->actingAs($owner)->postJson(route('interview.human-review.video.upload', [$session, $question]), [
            'video' => $this->sampleVideo(), 'duration_seconds' => 12,
        ])->assertOk();

        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $reviewer->email, 'reviewer_role' => 'instructor',
        ])->assertSessionHasErrors('reviewer_email');
        $this->assertDatabaseCount('interview_review_invites', 0);
        $this->actingAs($owner)->post(route('admin.review-instructors.verify', $reviewer), [
            'affiliation' => 'Campus Career Center',
            'verification_basis' => 'I checked the university staff directory.',
            'verification_confirmed' => '1',
        ])->assertRedirect(route('dashboard'));
        $this->assertFalse($reviewer->fresh()->isVerifiedInstructor());

        $this->actingAs($admin)->post(route('admin.review-instructors.verify', $reviewer), [
            'affiliation' => 'Campus Career Center',
            'verification_basis' => 'I checked the university staff directory.',
        ])->assertSessionHasErrors('verification_confirmed');
        $this->assertFalse($reviewer->fresh()->isVerifiedInstructor());
        $this->actingAs($admin)->get(route('admin.review-instructors.index'))->assertOk()->assertSee($reviewer->email);
        $this->actingAs($admin)->post(route('admin.review-instructors.verify', $reviewer), [
            'affiliation' => 'Campus Career Center',
            'verification_basis' => 'I checked the university staff directory.',
            'verification_confirmed' => '1',
        ])->assertRedirect(route('admin.review-instructors.index'));
        $this->assertTrue($reviewer->fresh()->isVerifiedInstructor());
        $this->assertSame($admin->id, $reviewer->fresh()->instructor_verified_by_user_id);

        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $reviewer->email, 'reviewer_role' => 'instructor',
        ])->assertRedirect();
        $this->assertDatabaseHas('interview_review_invites', [
            'reviewer_user_id' => $reviewer->id, 'reviewer_role' => 'instructor', 'revoked_at' => null,
        ]);
    }

    public function test_revoking_instructor_verification_removes_video_and_feedback_access_but_preserves_peer_access(): void
    {
        Storage::fake('local');
        [$owner, $session, $question] = $this->completedAnswer();
        $reviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $peer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $this->actingAs($owner)->postJson(route('interview.human-review.video.upload', [$session, $question]), [
            'video' => $this->sampleVideo(), 'duration_seconds' => 12,
        ])->assertOk();
        $video = InterviewReviewVideo::firstOrFail();
        $this->actingAs($admin)->post(route('admin.review-instructors.verify', $reviewer), [
            'affiliation' => 'Campus Career Center',
            'verification_basis' => 'Confirmed through the official staff directory.',
            'verification_confirmed' => '1',
        ])->assertRedirect();
        $reviewer->refresh();
        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $reviewer->email, 'reviewer_role' => 'instructor',
        ])->assertRedirect();
        $this->actingAs($owner)->post(route('interview.human-review.invite.store', $session), [
            'reviewer_email' => $peer->email, 'reviewer_role' => 'peer',
        ])->assertRedirect();
        $instructorInvite = InterviewReviewInvite::where('reviewer_user_id', $reviewer->id)->firstOrFail();
        $peerInvite = InterviewReviewInvite::where('reviewer_user_id', $peer->id)->firstOrFail();
        $this->actingAs($reviewer)->get(route('interview.human-review.video', $video))->assertOk();

        $this->actingAs($admin)->post(route('admin.review-instructors.revoke', $reviewer))->assertRedirect();
        $this->assertNotNull($instructorInvite->fresh()->revoked_at);
        $this->assertNull($peerInvite->fresh()->revoked_at);
        $this->actingAs($reviewer)->get(route('interview.human-review.video', $video))->assertForbidden();
        $this->actingAs($reviewer)->get(route('interview.human-review.invite', $instructorInvite))->assertForbidden();
        $this->actingAs($reviewer)->post(route('interview.human-review.feedback', [$instructorInvite, $video]), [
            'clarity_score' => 80, 'relevance_score' => 80, 'professionalism_score' => 80,
        ])->assertForbidden();
        $this->actingAs($peer)->get(route('interview.human-review.video', $video))->assertOk();
        $this->actingAs($peer)->get(route('interview.human-review.invite', $peerInvite))->assertOk();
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

    public function test_partially_applied_review_migration_preserves_existing_video_on_retry(): void
    {
        [, $session] = $this->completedAnswer();
        $answer = InterviewAnswer::where('interview_session_id', $session->id)->firstOrFail();
        $video = InterviewReviewVideo::create([
            'interview_session_id' => $session->id,
            'interview_answer_id' => $answer->id,
            'disk' => 'local',
            'path' => 'private/existing-review-video.mp4',
            'mime_type' => 'video/mp4',
            'byte_size' => 123,
        ]);

        // A database can retain earlier CREATE TABLE results when the migration fails later.
        Schema::dropIfExists('interview_review_timecodes');
        Schema::dropIfExists('interview_review_feedback');
        Schema::dropIfExists('interview_review_invites');

        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_02_000000_create_interview_human_reviews.php';
        $migration->up();
        $migration->up();

        foreach (['interview_review_videos', 'interview_review_invites', 'interview_review_feedback', 'interview_review_timecodes'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' should exist after retry');
        }
        $this->assertSame('private/existing-review-video.mp4', $video->fresh()->path);
        $this->assertSame(1, InterviewReviewVideo::count());
    }

    public function test_instructor_verification_migration_can_resume_after_partial_column_creation(): void
    {
        $reviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $reviewer->instructor_affiliation = 'Campus Career Center';
        $reviewer->save();

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('instructor_verification_revoked_by_user_id'));
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_03_000002_add_instructor_verification_to_users.php';
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn('users', 'instructor_verification_revoked_by_user_id'));
        $this->assertSame('Campus Career Center', $reviewer->fresh()->instructor_affiliation);
    }

    public function test_review_invitation_inbox_renders_empty_and_active_states_on_desktop_and_mobile(): void
    {
        $reviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $otherReviewer = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $userAgents = [
            'desktop' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
            'mobile' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148',
        ];

        foreach ($userAgents as $layout => $userAgent) {
            $this->actingAs($reviewer)
                ->withHeader('User-Agent', $userAgent)
                ->get(route('interview.human-review.inbox'))
                ->assertOk()
                ->assertViewIs($layout.'.user.human-review-inbox')
                ->assertSee('No active review invitations')
                ->assertSee('review-invitations-empty');
        }

        [$owner, $session] = $this->completedAnswer();
        $invite = InterviewReviewInvite::create([
            'interview_session_id' => $session->id,
            'reviewer_user_id' => $reviewer->id,
            'invited_by_user_id' => $owner->id,
            'reviewer_role' => 'peer',
        ]);
        $otherInvite = InterviewReviewInvite::create([
            'interview_session_id' => $session->id,
            'reviewer_user_id' => $otherReviewer->id,
            'invited_by_user_id' => $owner->id,
            'reviewer_role' => 'peer',
        ]);

        foreach ($userAgents as $layout => $userAgent) {
            $this->actingAs($reviewer)
                ->withHeader('User-Agent', $userAgent)
                ->get(route('interview.human-review.inbox'))
                ->assertOk()
                ->assertViewIs($layout.'.user.human-review-inbox')
                ->assertSee($owner->name)
                ->assertSee('Peer reviewer')
                ->assertSee('Open review')
                ->assertSee(route('interview.human-review.invite', $invite), false)
                ->assertDontSee(route('interview.human-review.invite', $otherInvite), false)
                ->assertDontSee('No active review invitations');
        }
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
