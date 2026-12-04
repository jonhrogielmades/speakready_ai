<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\Score;
use App\Models\StudyAssessment;
use App\Models\StudyCohort;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CohortStudyTest extends TestCase
{
    use RefreshDatabase;

    public function test_cohort_student_routes_enforce_terms_and_active_account_policy(): void
    {
        $termsPending = User::factory()->create([
            'is_admin' => false, 'status' => 'active', 'terms_accepted_at' => null, 'terms_version' => null,
        ]);
        $inactive = User::factory()->create(['is_admin' => false, 'status' => 'inactive']);

        $this->actingAs($termsPending)->getJson(route('cohort.index'))->assertStatus(409);
        $this->actingAs($inactive)->get(route('cohort.index'))->assertRedirect('/');
    }

    public function test_admin_enrolls_student_and_report_uses_only_a_valid_pair(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $student = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $unpaired = User::factory()->create(['is_admin' => false, 'status' => 'active']);

        $this->actingAs($student)->postJson(route('admin.cohorts.store'), $this->protocol())->assertRedirect(route('dashboard'));
        $this->actingAs($admin)->postJson(route('admin.cohorts.store'), $this->protocol())
            ->assertCreated()->assertJsonStructure(['cohort_id']);
        $cohort = StudyCohort::firstOrFail();

        $this->actingAs($admin)->postJson(route('admin.cohorts.enroll', $cohort), ['email' => $student->email])->assertCreated();
        $this->actingAs($admin)->postJson(route('admin.cohorts.enroll', $cohort), ['email' => $unpaired->email])->assertCreated();
        $this->actingAs($student)->get(route('cohort.index'))->assertOk()->assertSee($cohort->name);

        $pre = $this->completedVoiceSession($student, 1, 70, 2, 3, 100, 60);
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'pre', 'session_id' => $pre->id, 'self_reported_confidence' => 40,
        ])->assertCreated()->assertJsonPath('measurement.fillers_per_100_words', 2);

        $post = $this->completedVoiceSession($student, 2, 82, 1, 2, 120, 60);
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'post', 'session_id' => $post->id, 'self_reported_confidence' => 65,
        ])->assertCreated()->assertJsonPath('measurement.words_per_minute', 120);

        $this->actingAs($admin)->getJson(route('admin.cohorts.show', $cohort))
            ->assertOk()
            ->assertJsonPath('report.enrolled_count', 2)
            ->assertJsonPath('report.baseline_count', 1)
            ->assertJsonPath('report.post_count', 1)
            ->assertJsonPath('report.paired_count', 1)
            ->assertJsonPath('report.mean_confidence_delta', 25)
            ->assertJsonPath('report.mean_clarity_delta', 12)
            ->assertJsonPath('report.mean_wpm_delta', 20)
            ->assertJsonPath('report.mean_filler_rate_delta', -1.17);
        $this->actingAs($admin)->get(route('admin.cohorts.index'))->assertOk()->assertSee($cohort->name);
        $this->actingAs($admin)->get(route('admin.cohorts.show', $cohort))->assertOk()->assertSee('Paired summary');
        $this->actingAs($unpaired)->getJson(route('admin.cohorts.show', $cohort))->assertRedirect(route('dashboard'));
    }

    public function test_student_submission_rejects_invalid_or_unverified_inputs(): void
    {
        $student = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $other = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $cohort = StudyCohort::create([...$this->protocol(), 'created_by' => null]);
        $cohort->enrollments()->create(['user_id' => $student->id]);

        $valid = $this->completedVoiceSession($student, 1, 70, 2, 3, 100, 60);
        $foreign = $this->completedVoiceSession($other, 2, 70, 2, 3, 100, 60);

        $this->actingAs($other)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'pre', 'session_id' => $foreign->id, 'self_reported_confidence' => 50,
        ])->assertForbidden();
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'pre', 'session_id' => $foreign->id, 'self_reported_confidence' => 50,
        ])->assertForbidden();
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'pre', 'session_id' => $valid->id, 'self_reported_confidence' => 101,
        ])->assertUnprocessable()->assertJsonValidationErrors('self_reported_confidence');
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'post', 'session_id' => $valid->id, 'self_reported_confidence' => 50,
        ])->assertUnprocessable()->assertJsonValidationErrors('phase');

        $valid->update(['difficulty' => 'hard']);
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'pre', 'session_id' => $valid->id, 'self_reported_confidence' => 50,
        ])->assertUnprocessable()->assertJsonValidationErrors('session_id');
        $valid->update(['difficulty' => 'medium']);
        $valid->answers()->firstOrFail()->update(['voice_recording_transcription_status' => 'unverified']);
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'pre', 'session_id' => $valid->id, 'self_reported_confidence' => 50,
        ])->assertUnprocessable()->assertJsonValidationErrors('session_id');
        $this->assertSame(0, StudyAssessment::count());
    }

    public function test_post_test_rejects_changed_scoring_version_and_reused_session(): void
    {
        $student = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $cohort = StudyCohort::create([...$this->protocol(), 'created_by' => null]);
        $cohort->enrollments()->create(['user_id' => $student->id]);
        $pre = $this->completedVoiceSession($student, 1, 70, 2, 3, 100, 60);
        $post = $this->completedVoiceSession($student, 2, 80, 1, 2, 120, 60, 2);

        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'pre', 'session_id' => $pre->id, 'self_reported_confidence' => 40,
        ])->assertCreated();
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'post', 'session_id' => $pre->id, 'self_reported_confidence' => 50,
        ])->assertUnprocessable()->assertJsonValidationErrors('session_id');
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'post', 'session_id' => $post->id, 'self_reported_confidence' => 50,
        ])->assertUnprocessable()->assertJsonValidationErrors('session_id');
        $post->score->update(['score_version' => 1]);
        $this->actingAs($student)->postJson(route('cohort.assessments.store', $cohort), [
            'phase' => 'post', 'session_id' => $post->id, 'self_reported_confidence' => 50,
        ])->assertCreated();
    }

    /** @return array<string, mixed> */
    private function protocol(): array
    {
        return [
            'name' => '2026 graduating communication cohort',
            'graduation_year' => 2026,
            'target_position' => 'Customer Service Representative',
            'difficulty' => 'medium',
            'question_count' => 1,
            'question_types' => ['Behavioral'],
            'response_mode' => 'voice',
        ];
    }

    private function completedVoiceSession(User $user, int $minute, int $clarity, int $fillers, int $pauses, int $words, int $seconds, int $scoreVersion = 1): InterviewSession
    {
        $category = Category::firstOrCreate(['title' => 'Job Interview'], ['description' => 'Practice', 'status' => 'active', 'type' => 'core']);
        $session = InterviewSession::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'difficulty' => 'medium',
            'target_position' => 'Customer Service Representative',
            'num_questions' => 1,
            'question_types' => json_encode(['Behavioral']),
            'response_mode' => 'voice',
            'assessment_mode' => 'legacy',
            'score_eligible' => true,
            'status' => 'completed',
        ]);
        $session->forceFill(['created_at' => now()->addMinutes($minute), 'updated_at' => now()->addMinutes($minute)])->save();
        Score::create([
            'interview_session_id' => $session->id,
            'score_version' => $scoreVersion,
            'assessment_mode' => 'legacy',
            'clarity_score' => $clarity,
            'overall_readiness_score' => $clarity,
        ]);
        $question = Question::create([
            'category_id' => $category->id,
            'interview_session_id' => $session->id,
            'question_text' => 'Describe a time you helped a customer.',
            'difficulty' => 'medium',
            'type' => 'Behavioral',
        ]);
        InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => 'I helped a customer resolve a billing question.',
            'delivery_transcript' => str_repeat('example ', $words),
            'voice_duration' => $seconds,
            'wpm' => (int) round($words * 60 / $seconds),
            'filler_words_count' => $fillers,
            'pause_count' => $pauses,
            'response_mode' => 'voice',
            'voice_recording_transcription_status' => 'transcribed_verified',
            'observation_data' => ['delivery' => ['status' => 'measured', 'word_count' => $words, 'acoustic' => ['status' => 'measured']]],
        ]);

        return $session->fresh(['score', 'answers']);
    }
}
