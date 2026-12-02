<?php

namespace App\Http\Controllers;

use App\Helpers\ActivityLogger;
use App\Models\InterviewReviewInvite;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminInstructorVerificationController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:160']]);
        $search = trim($validated['search'] ?? '');
        $users = User::query()
            ->where('is_admin', false)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%')
                        ->orWhere('instructor_affiliation', 'like', '%'.$search.'%');
                });
            })
            ->orderByDesc('instructor_verified_at')
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return $this->mobileView('admin.review-instructors', compact('users', 'search'));
    }

    public function verify(Request $request, User $user)
    {
        abort_if((bool) $user->is_admin || $user->trashed(), 404);
        $validated = $request->validate([
            'affiliation' => ['required', 'string', 'min:3', 'max:160'],
            'verification_basis' => ['required', 'string', 'min:10', 'max:1000'],
            'verification_confirmed' => ['accepted'],
        ]);
        if ($user->status !== 'active') {
            throw ValidationException::withMessages(['user' => 'Only active users can be verified as instructors.']);
        }
        if ($user->isVerifiedInstructor()) {
            throw ValidationException::withMessages(['user' => 'This user is already a verified instructor.']);
        }

        $user->instructor_affiliation = trim($validated['affiliation']);
        $user->instructor_verification_basis = trim($validated['verification_basis']);
        $user->instructor_verified_at = now();
        $user->instructor_verified_by_user_id = Auth::id();
        $user->instructor_verification_revoked_at = null;
        $user->instructor_verification_revoked_by_user_id = null;
        $user->save();

        ActivityLogger::log(Auth::user(), 'instructor_verified',
            'Verified instructor account '.$user->id.' after independent credential review.',
            $request->ip(), false);

        return redirect()->route('admin.review-instructors.index')
            ->with('success', $user->name.' can now be invited as a verified instructor.');
    }

    public function revoke(Request $request, User $user)
    {
        abort_if((bool) $user->is_admin || $user->trashed(), 404);
        if ($user->instructor_verified_at === null || $user->instructor_verification_revoked_at !== null) {
            throw ValidationException::withMessages(['user' => 'This user does not have an active instructor verification.']);
        }

        DB::transaction(function () use ($user): void {
            $revokedAt = now();
            $user->instructor_verification_revoked_at = $revokedAt;
            $user->instructor_verification_revoked_by_user_id = Auth::id();
            $user->save();

            InterviewReviewInvite::where('reviewer_user_id', $user->id)
                ->where('reviewer_role', 'instructor')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $revokedAt]);
        });

        ActivityLogger::log(Auth::user(), 'instructor_verification_revoked',
            'Revoked instructor verification and active instructor invitations for account '.$user->id.'.',
            $request->ip(), false);

        return redirect()->route('admin.review-instructors.index')
            ->with('success', $user->name.' no longer has instructor access.');
    }
}
