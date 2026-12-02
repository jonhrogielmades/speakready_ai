<?php

namespace App\Http\Controllers;

use App\Models\InterviewAnswer;
use App\Models\InterviewReviewFeedback;
use App\Models\InterviewReviewInvite;
use App\Models\InterviewReviewVideo;
use App\Models\InterviewSession;
use App\Models\User;
use App\Services\ReviewVideoMetadataService;
use App\Services\VoiceRecordingCleanupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InterviewHumanReviewController extends Controller
{
    private const MAX_VIDEO_KILOBYTES = 51200;

    public function ownerDashboard(InterviewSession $session)
    {
        $this->assertOwner($session);

        $session->load([
            'answers.question',
        ]);
        $videos = InterviewReviewVideo::with(['feedback.reviewer', 'feedback.timecodes'])
            ->where('interview_session_id', $session->id)
            ->get()
            ->keyBy('interview_answer_id');
        $invites = InterviewReviewInvite::with('reviewer')
            ->where('interview_session_id', $session->id)
            ->orderByDesc('id')
            ->get();

        return $this->mobileView('user.human-review', compact('session', 'videos', 'invites'));
    }

    public function uploadVideo(
        Request $request,
        InterviewSession $session,
        int $question,
        ReviewVideoMetadataService $metadata
    )
    {
        $this->assertOwner($session);
        abort_unless(in_array($session->status, ['in_progress', 'completed', 'ended'], true), 409);

        $validated = $request->validate([
            'video' => ['required', 'file', 'max:'.self::MAX_VIDEO_KILOBYTES, 'mimetypes:video/webm,video/mp4,video/quicktime'],
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:3600'],
            'recorded_at' => ['nullable', 'date'],
            'answer_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $answerQuery = InterviewAnswer::where('interview_session_id', $session->id)
            ->where('question_id', $question)
            ->where('is_skipped', false);
        $answerId = $validated['answer_id'] ?? null;
        $answer = $answerId === null
            ? $answerQuery->latest('id')->firstOrFail()
            : $answerQuery->whereKey($answerId)->firstOrFail();

        if (InterviewReviewVideo::where('interview_answer_id', $answer->id)->exists()) {
            return $request->expectsJson()
                ? response()->json(['message' => 'A review video is already saved for this answer.'], 409)
                : back()->withErrors(['video' => 'A review video is already saved for this answer.']);
        }

        $file = $validated['video'];
        $mime = $file->getMimeType();
        $extension = match ($mime) {
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            default => 'webm',
        };
        $path = $file->storeAs(
            'private/interview-review-videos/'.$session->id,
            Str::uuid().'.'.$extension,
            'local'
        );

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['video' => 'The video could not be saved.']);
        }

        try {
            $measuredDuration = $metadata->durationSeconds(Storage::disk('local')->path($path));
            $video = InterviewReviewVideo::create([
                'interview_session_id' => $session->id,
                'interview_answer_id' => $answer->id,
                'disk' => 'local',
                'path' => $path,
                'mime_type' => $mime,
                'byte_size' => (int) $file->getSize(),
                'duration_seconds' => $measuredDuration,
                'reported_duration_seconds' => $validated['duration_seconds'] ?? null,
                'recorded_at' => $validated['recorded_at'] ?? null,
            ]);
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        return $request->expectsJson()
            ? response()->json(['saved' => true, 'video_id' => $video->id])
            : redirect()->route('interview.human-review.owner', $session)->with('success', 'Review video saved.');
    }

    public function deleteVideo(
        InterviewReviewVideo $video,
        VoiceRecordingCleanupService $recordingCleanup
    ) {
        $this->assertOwner($video->session);
        $file = ['disk' => $video->disk, 'path' => $video->path];
        $sessionId = $video->interview_session_id;
        $video->delete();
        $recordingCleanup->delete([$file], 'review_video_deleted');

        return redirect()->route('interview.human-review.owner', $sessionId)
            ->with('success', 'Review video and its feedback deleted.');
    }

    public function invite(Request $request, InterviewSession $session)
    {
        $this->assertOwner($session);
        abort_unless(in_array($session->status, ['completed', 'ended'], true), 409);
        abort_unless(InterviewReviewVideo::where('interview_session_id', $session->id)->exists(), 409);

        $validated = $request->validate([
            'reviewer_email' => ['required', 'email', 'max:255'],
            'reviewer_role' => ['required', 'in:peer,instructor'],
        ]);
        $email = mb_strtolower(trim($validated['reviewer_email']));
        $matches = User::whereRaw('LOWER(email) = ?', [$email])
            ->where('is_admin', false)
            ->whereNotIn('status', ['inactive', 'suspended'])
            ->limit(2)
            ->get();

        if ($matches->count() !== 1 || (int) $matches->first()->id === (int) Auth::id()) {
            throw ValidationException::withMessages([
                'reviewer_email' => 'Enter the unique email address of another active SpeakReady user.',
            ]);
        }

        $reviewer = $matches->first();
        if ($validated['reviewer_role'] === 'instructor' && ! $reviewer->isVerifiedInstructor()) {
            throw ValidationException::withMessages([
                'reviewer_email' => 'This account has not been verified as an instructor by an administrator. Invite them as a peer or ask an administrator to verify their credentials.',
            ]);
        }
        $existingInvite = InterviewReviewInvite::where('interview_session_id', $session->id)
            ->where('reviewer_user_id', $reviewer->id)
            ->first();
        if ($existingInvite && $existingInvite->reviewer_role !== $validated['reviewer_role'] && $existingInvite->feedback()->exists()) {
            throw ValidationException::withMessages([
                'reviewer_role' => 'The reviewer role cannot be changed after feedback has been submitted.',
            ]);
        }
        InterviewReviewInvite::updateOrCreate(
            ['interview_session_id' => $session->id, 'reviewer_user_id' => $reviewer->id],
            ['invited_by_user_id' => Auth::id(), 'reviewer_role' => $validated['reviewer_role'], 'revoked_at' => null]
        );

        return redirect()->route('interview.human-review.owner', $session)
            ->with('success', 'Review invitation saved. The reviewer can open it from Review invitations after signing in.');
    }

    public function revoke(InterviewReviewInvite $invite)
    {
        $this->assertOwner($invite->session);
        $invite->update(['revoked_at' => now()]);

        return redirect()->route('interview.human-review.owner', $invite->interview_session_id)
            ->with('success', 'Reviewer access revoked.');
    }

    public function inbox()
    {
        $invites = InterviewReviewInvite::with('session.user')
            ->where('reviewer_user_id', Auth::id())
            ->whereNull('revoked_at')
            ->when(! Auth::user()->isVerifiedInstructor(), fn ($query) => $query->where('reviewer_role', 'peer'))
            ->orderByDesc('created_at')
            ->get();

        return $this->mobileView('user.human-review-inbox', compact('invites'));
    }

    public function reviewInvite(InterviewReviewInvite $invite)
    {
        $this->assertReviewer($invite);
        $invite->load('session.user');
        $videos = InterviewReviewVideo::with(['answer.question', 'feedback' => function ($query) use ($invite): void {
            $query->where('invite_id', $invite->id)->with('timecodes');
        }])
            ->where('interview_session_id', $invite->interview_session_id)
            ->orderBy('id')
            ->get();

        return $this->mobileView('user.human-review-invite', compact('invite', 'videos'));
    }

    public function storeFeedback(Request $request, InterviewReviewInvite $invite, InterviewReviewVideo $video)
    {
        $this->assertReviewer($invite);
        abort_unless((int) $video->interview_session_id === (int) $invite->interview_session_id, 404);

        $validated = $request->validate([
            'clarity_score' => ['required', 'integer', 'min:0', 'max:100'],
            'relevance_score' => ['required', 'integer', 'min:0', 'max:100'],
            'professionalism_score' => ['required', 'integer', 'min:0', 'max:100'],
            'star_score' => ['nullable', 'integer', 'min:0', 'max:100'],
            'overall_comment' => ['nullable', 'string', 'max:4000'],
            'timecodes' => ['nullable', 'array', 'max:20'],
            'timecodes.*.at_seconds' => ['required', 'integer', 'min:0', 'max:3600'],
            'timecodes.*.comment' => ['required', 'string', 'max:1000'],
        ]);

        foreach ($validated['timecodes'] ?? [] as $cue) {
            if ($video->duration_seconds !== null && $cue['at_seconds'] > $video->duration_seconds) {
                throw ValidationException::withMessages(['timecodes' => 'A feedback time must fall within the video duration.']);
            }
        }

        DB::transaction(function () use ($invite, $video, $validated): void {
            $feedback = InterviewReviewFeedback::updateOrCreate(
                ['review_video_id' => $video->id, 'invite_id' => $invite->id],
                [
                    'reviewer_user_id' => Auth::id(),
                    'clarity_score' => $validated['clarity_score'],
                    'relevance_score' => $validated['relevance_score'],
                    'professionalism_score' => $validated['professionalism_score'],
                    'star_score' => $validated['star_score'] ?? null,
                    'overall_comment' => $validated['overall_comment'] ?? null,
                    'submitted_at' => now(),
                ]
            );

            $feedback->timecodes()->delete();
            foreach ($validated['timecodes'] ?? [] as $cue) {
                $feedback->timecodes()->create($cue);
            }
        });

        return redirect()->route('interview.human-review.invite', $invite)
            ->with('success', 'Your rubric grades and time-coded feedback were saved.');
    }

    public function streamVideo(InterviewReviewVideo $video)
    {
        $owner = (int) $video->session?->user_id === (int) Auth::id();
        $reviewer = InterviewReviewInvite::where('interview_session_id', $video->interview_session_id)
            ->where('reviewer_user_id', Auth::id())
            ->whereNull('revoked_at')
            ->when(! Auth::user()->isVerifiedInstructor(), fn ($query) => $query->where('reviewer_role', 'peer'))
            ->exists();
        abort_unless($owner || $reviewer, 403);
        abort_unless(
            $video->disk === 'local'
            && str_starts_with($video->path, 'private/interview-review-videos/'.$video->interview_session_id.'/')
            && ! str_contains($video->path, '..')
            && ! str_contains($video->path, '\\')
            && in_array($video->mime_type, ['video/webm', 'video/mp4', 'video/quicktime'], true),
            404
        );
        $storage = Storage::disk('local');
        abort_unless($storage->exists($video->path), 404);

        return response()->file($storage->path($video->path), [
            'Content-Type' => $video->mime_type,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertOwner(InterviewSession $session): void
    {
        abort_unless((int) $session->user_id === (int) Auth::id(), 403);
    }

    private function assertReviewer(InterviewReviewInvite $invite): void
    {
        abort_unless(
            (int) $invite->reviewer_user_id === (int) Auth::id()
                && $invite->revoked_at === null
                && ($invite->reviewer_role === 'peer' || Auth::user()->isVerifiedInstructor()),
            403
        );
    }
}
