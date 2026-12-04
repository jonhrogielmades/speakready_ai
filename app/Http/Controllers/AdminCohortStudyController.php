<?php

namespace App\Http\Controllers;

use App\Models\StudyCohort;
use App\Models\StudyEnrollment;
use App\Models\User;
use App\Services\CohortStudyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminCohortStudyController extends Controller
{
    public function index(): View
    {
        $cohorts = StudyCohort::query()->withCount('enrollments')->latest('id')->paginate(20);

        return $this->mobileView('admin.cohorts', compact('cohorts'));
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'graduation_year' => ['required', 'integer', 'between:2000,'.(now()->year + 10)],
            'target_position' => ['required', 'string', 'max:255'],
            'difficulty' => ['required', Rule::in(['easy', 'medium', 'hard'])],
            'question_count' => ['required', 'integer', Rule::in([1, 3, 5, 10, 15, 20, 25, 30])],
            'question_types' => ['required', 'array', 'min:1'],
            'question_types.*' => ['required', 'string', Rule::in(['Behavioral', 'Situational', 'Technical', 'Personal'])],
            'response_mode' => ['required', Rule::in(['voice', 'hybrid'])],
        ]);

        $types = array_values(array_unique($validated['question_types']));
        sort($types);
        $cohort = StudyCohort::create([
            'name' => $validated['name'],
            'graduation_year' => $validated['graduation_year'],
            'target_position' => $validated['target_position'],
            'difficulty' => $validated['difficulty'],
            'question_count' => $validated['question_count'],
            'question_types' => $types,
            'response_mode' => $validated['response_mode'],
            'created_by' => Auth::id(),
        ]);

        if ($request->expectsJson()) {
            return response()->json(['cohort_id' => $cohort->id], 201);
        }

        return redirect()->route('admin.cohorts.show', $cohort)->with('success', 'Cohort created. Enroll the graduating students before their pre-tests.');
    }

    public function show(Request $request, StudyCohort $cohort, CohortStudyService $study): View|JsonResponse
    {
        $report = $study->report($cohort);
        $enrollments = $cohort->enrollments()->with(['user', 'assessments'])->orderBy('id')->get();

        if ($request->expectsJson()) {
            return response()->json(['cohort' => $cohort, 'report' => $report]);
        }

        return $this->mobileView('admin.cohort-report', compact('cohort', 'report', 'enrollments'));
    }

    public function enroll(Request $request, StudyCohort $cohort): RedirectResponse|JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $user = User::query()->where('email', $validated['email'])->where('is_admin', false)->where('status', 'active')->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => 'Choose an active student account.']);
        }

        $enrollment = StudyEnrollment::firstOrCreate(['study_cohort_id' => $cohort->id, 'user_id' => $user->id]);

        if ($request->expectsJson()) {
            return response()->json(['enrollment_id' => $enrollment->id, 'created' => $enrollment->wasRecentlyCreated], $enrollment->wasRecentlyCreated ? 201 : 200);
        }

        return redirect()->route('admin.cohorts.show', $cohort)->with('success', $enrollment->wasRecentlyCreated ? 'Student enrolled.' : 'Student was already enrolled.');
    }
}
