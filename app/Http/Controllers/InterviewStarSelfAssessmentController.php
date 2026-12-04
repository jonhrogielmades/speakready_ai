<?php

namespace App\Http\Controllers;

use App\Models\InterviewAnswer;
use App\Services\QuestionIntentService;
use App\Services\StarSelfAssessmentService;
use App\Support\InterviewAnswerSchema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class InterviewStarSelfAssessmentController extends Controller
{
    public function update(Request $request, InterviewAnswer $answer): RedirectResponse
    {
        InterviewAnswerSchema::ensure();
        $answer->loadMissing(['interviewSession', 'question']);
        $session = $answer->interviewSession;

        abort_unless($session && (int) $session->user_id === (int) Auth::id(), 403);
        abort_unless($session->status === 'completed' && QuestionIntentService::starApplicable($answer->question), 422);

        $validated = $request->validate([
            'star_self_assessment' => ['nullable', 'array'],
            'star_self_assessment.situation' => ['nullable', 'boolean'],
            'star_self_assessment.task' => ['nullable', 'boolean'],
            'star_self_assessment.action' => ['nullable', 'boolean'],
            'star_self_assessment.result' => ['nullable', 'boolean'],
        ]);

        $answer->update([
            'star_self_assessment' => StarSelfAssessmentService::normalize((array) ($validated['star_self_assessment'] ?? [])),
        ]);

        return redirect()->back()->with('success', 'Your STAR self-assessment was saved.');
    }
}
