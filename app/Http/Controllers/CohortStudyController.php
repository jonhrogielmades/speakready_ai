<?php

namespace App\Http\Controllers;

use App\Models\InterviewSession;
use App\Models\StudyAssessment;
use App\Models\StudyCohort;
use App\Models\StudyEnrollment;
use App\Services\CohortStudyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CohortStudyController extends Controller
{
    public function index(): View
    {
        $enrollments = StudyEnrollment::query()
            ->where('user_id', Auth::id())
            ->with(['cohort', 'assessments'])
            ->latest('id')
            ->get();
        $sessions = InterviewSession::query()
            ->where('user_id', Auth::id())
            ->where('status', 'completed')
            ->with('score')
            ->latest('id')
            ->limit(50)
            ->get();

        return $this->mobileView('user.cohort-study', compact('enrollments', 'sessions'));
    }

    public function storeAssessment(Request $request, StudyCohort $cohort, CohortStudyService $study): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'phase' => ['required', Rule::in(['pre', 'post'])],
            'session_id' => ['required', 'integer', Rule::exists('interview_sessions', 'id')],
            'self_reported_confidence' => ['required', 'integer', 'between:0,100'],
        ]);

        $assessment = DB::transaction(function () use ($cohort, $study, $validated): StudyAssessment {
            $enrollment = StudyEnrollment::query()
                ->where('study_cohort_id', $cohort->id)
                ->where('user_id', Auth::id())
                ->lockForUpdate()
                ->first();
            abort_unless($enrollment !== null, 403);

            $phase = $validated['phase'];
            $baseline = $enrollment->assessments()->where('phase', 'pre')->first();
            if ($enrollment->assessments()->where('phase', $phase)->exists()) {
                throw ValidationException::withMessages(['phase' => 'This phase was already submitted and is locked.']);
            }
            if ($phase === 'post' && ! $baseline) {
                throw ValidationException::withMessages(['phase' => 'Submit the pre-test before the post-test.']);
            }

            $session = InterviewSession::query()
                ->whereKey($validated['session_id'])
                ->where('user_id', Auth::id())
                ->first();
            abort_unless($session !== null, 403);

            if ($session->created_at->lt($enrollment->created_at)) {
                throw ValidationException::withMessages(['session_id' => 'Use an interview started after cohort enrollment.']);
            }
            if (StudyAssessment::query()->where('interview_session_id', $session->id)->exists()) {
                throw ValidationException::withMessages(['session_id' => 'This interview has already been used for a study assessment.']);
            }
            if ($baseline) {
                $preSession = $baseline->session;
                if ($session->created_at->lt($preSession->created_at)
                    || ($session->created_at->equalTo($preSession->created_at) && $session->id <= $preSession->id)) {
                    throw ValidationException::withMessages(['session_id' => 'The post-test interview must come after the pre-test interview.']);
                }
            }

            $measurement = $study->snapshot($cohort, $session, $baseline);

            return StudyAssessment::create([
                'study_enrollment_id' => $enrollment->id,
                'phase' => $phase,
                'interview_session_id' => $session->id,
                'self_reported_confidence' => $validated['self_reported_confidence'],
                'score_version' => (int) $session->score->score_version,
                'assessment_mode' => $session->assessment_mode,
                'measurement' => $measurement,
                'captured_at' => now(),
            ]);
        });

        if ($request->expectsJson()) {
            return response()->json(['assessment_id' => $assessment->id, 'phase' => $assessment->phase, 'measurement' => $assessment->measurement], 201);
        }

        return redirect()->route('cohort.index')->with('success', strtoupper($assessment->phase).' assessment saved. Your study result is a practice measure.');
    }
}
