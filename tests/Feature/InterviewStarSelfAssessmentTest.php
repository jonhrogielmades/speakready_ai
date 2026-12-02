<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InterviewStarSelfAssessmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_save_a_post_interview_star_checklist_but_another_user_cannot(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $category = Category::create(['title' => 'Job Interview', 'description' => 'Practice', 'status' => 'active', 'type' => 'core']);
        $session = InterviewSession::create([
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'difficulty' => 'medium',
            'target_position' => 'Software Engineer',
            'status' => 'completed',
        ]);
        $question = Question::create([
            'category_id' => $category->id,
            'interview_session_id' => $session->id,
            'question_text' => 'Tell me about a time you improved a software release.',
            'type' => 'Behavioral',
            'difficulty' => 'medium',
        ]);
        $answer = InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => 'During a release, I reviewed failing checks and fixed the deployment issue.',
        ]);

        $this->actingAs($owner)->post(route('interview.answer.starSelfAssessment', $answer), [
            'star_self_assessment' => ['situation' => '1', 'action' => '1'],
        ])->assertRedirect();
        $this->assertSame(['situation' => true, 'task' => false, 'action' => true, 'result' => false], $answer->fresh()->star_self_assessment);
        $this->actingAs($owner)
            ->view('shared.partials.interview-star-self-assessment', ['answer' => $answer->fresh()])
            ->assertSee('Situation: During')
            ->assertSee('Action: I reviewed');

        $this->actingAs($other)->post(route('interview.answer.starSelfAssessment', $answer), [
            'star_self_assessment' => ['result' => '1'],
        ])->assertForbidden();
        $this->assertFalse($answer->fresh()->star_self_assessment['result']);
    }
}
