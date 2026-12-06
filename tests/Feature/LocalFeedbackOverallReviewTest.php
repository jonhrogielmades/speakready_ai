<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Feedback;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\InterviewSessionProviderPreview;
use App\Models\Question;
use App\Models\Score;
use App\Models\User;
use App\Services\ProviderSessionPreviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocalFeedbackOverallReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_pending_and_failed_reviews_show_saved_answers_without_local_or_stale_provider_prose(): void
    {
        [$user, $session] = $this->fixture();
        Feedback::create([
            'interview_session_id' => $session->id,
            'strengths' => 'Stale provider strength must stay hidden.',
            'weaknesses' => 'Stale provider weakness must stay hidden.',
            'improvement_suggestions' => 'Stale provider suggestion must stay hidden.',
            'coaching_summary' => ['overall_summary' => 'Stale provider summary must stay hidden.'],
        ]);

        foreach (['pending', 'failed'] as $status) {
            $session->update(['feedback_status' => $status]);
            foreach (['desktop', 'mobile'] as $device) {
                $response = $this->actingAs($user)
                    ->withHeader('User-Agent', $device === 'mobile'
                        ? 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148'
                        : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124.0.0.0 Safari/537.36')
                    ->get(route('user.review', $session));

                $response->assertOk()
                    ->assertDontSee('Overall Feedback Preview')
                    ->assertDontSee('Overall Answer Summary')
                    ->assertDontSee('Local estimate')
                    ->assertDontSee('Local feedback preview')
                    ->assertSee('query plan')
                    ->assertDontSee('Stale provider summary must stay hidden.')
                    ->assertDontSee('Stale provider strength must stay hidden.')
                    ->assertSee('<title>AI Feedback Review</title>', false);
            }
        }

        Http::assertNothingSent();
    }

    public function test_pending_review_shows_current_saved_answer_after_an_edit_without_local_summary(): void
    {
        [$user, $session, $answer] = $this->fixture();
        $this->actingAs($user)->get(route('user.review', $session))
            ->assertOk()
            ->assertSee('inspected the query plan');

        $answer->update([
            'answer_text' => 'I compared the index statistics and checked row estimates before changing the database query.',
        ]);

        $this->actingAs($user)->get(route('user.review', $session))
            ->assertOk()
            ->assertDontSee('Overall Feedback Preview')
            ->assertSee('index statistics')
            ->assertDontSee('inspected the query plan');

        Http::assertNothingSent();
    }

    public function test_viewing_pending_review_does_not_generate_local_feedback_preview(): void
    {
        [$user, $session, $answer] = $this->fixture();
        $this->actingAs($user)->get(route('user.review', $session))
            ->assertOk()
            ->assertDontSee('Overall Feedback Preview')
            ->assertDontSee('Local feedback preview');
        $this->assertDatabaseMissing('interview_session_local_feedback_previews', ['interview_session_id' => $session->id]);

        $answer->update(['answer_text' => 'I compared index statistics and row estimates before changing the query.']);
        $this->actingAs($user)->get(route('user.review', $session))
            ->assertOk()
            ->assertDontSee('Overall Feedback Preview')
            ->assertSee('index statistics');
        $this->assertDatabaseMissing('interview_session_local_feedback_previews', ['interview_session_id' => $session->id]);
        Http::assertNothingSent();
    }

    public function test_current_provider_summary_is_visible_while_stale_provider_summary_is_hidden(): void
    {
        [$user, $session, $answer] = $this->fixture();
        $overallFeedback = 'Your saved answer describes diagnosing a slow database query by inspecting the query plan, comparing row estimates, and verifying index usage. '
            .'Those checks show a structured approach to the performance problem. '
            .'The response stays focused on the database developer task. '
            .'It does not state what the query plan revealed. '
            .'It also does not report a verified result after the checks. '
            .'Without that result, the interviewer cannot tell whether the approach resolved the issue. '
            .'In a future answer, connect these checks to a result you can verify if one is available.';
        InterviewSessionProviderPreview::create([
            'interview_session_id' => $session->id,
            'provider_key' => 'openai',
            'input_fingerprint' => app(ProviderSessionPreviewService::class)->inputFingerprint($session),
            'session_feedback' => [
                'overall_summary' => 'Across the database query answer, the response used specific database query details. The next focus is to add the final result.',
                'overall_feedback' => $overallFeedback,
                'strengths' => 'The AI review used saved answer details such as "I inspected the query plan, compared row estimates, and verified index usage" to identify what worked.',
                'weaknesses' => 'The database query answer could add the final result from the same work.',
                'improvement_suggestions' => 'Keep the database query steps and add the outcome only if it is true.',
            ],
        ]);

        foreach (['pending', 'failed'] as $status) {
            $session->update(['feedback_status' => $status]);
            $this->actingAs($user)->get(route('user.review', $session))
                ->assertOk()
                ->assertSee('AI provider session review')
                ->assertSee('AI Feedback Review')
                ->assertSee('<span>Overall Feedback</span>', false)
                ->assertSee($overallFeedback)
                ->assertDontSee('Local estimate')
                ->assertDontSee('Across the database query answer, the response used specific database query details.')
                ->assertDontSee('Overall Feedback Preview');
        }

        $answer->update([
            'answer_text' => 'I compared the index statistics and checked row estimates before changing the database query.',
        ]);

        $this->actingAs($user)->get(route('user.review', $session))
            ->assertOk()
            ->assertDontSee('Overall Feedback Preview')
            ->assertDontSee('<span>Overall Feedback</span>', false)
            ->assertSee('index statistics')
            ->assertDontSee($overallFeedback)
            ->assertDontSee('Across the database query answer, the response used specific database query details.');

        Http::assertNothingSent();
    }

    public function test_feedback_center_hides_stale_provider_score_without_creating_a_local_estimate(): void
    {
        [$user, $session] = $this->fixture();
        Score::create([
            'interview_session_id' => $session->id,
            'overall_readiness_score' => 99,
            'readiness_band' => 'Excellent',
        ]);
        $session->update(['feedback_status' => 'failed']);

        foreach (['desktop', 'mobile'] as $device) {
            $response = $this->actingAs($user)
                ->withHeader('User-Agent', $device === 'mobile'
                    ? 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148'
                    : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124.0.0.0 Safari/537.36')
                ->get(route('user.feedback'));

            $response->assertOk()
                ->assertDontSee('Local estimate')
                ->assertSee('Retry AI review')
                ->assertViewHas('feedbackSummary', fn ($summary): bool => $summary
                    && $summary->overall === null
                    && $summary->score_source === 'pending');
            $this->assertDatabaseMissing('interview_session_local_feedback_previews', ['interview_session_id' => $session->id]);
        }

        Http::assertNothingSent();
    }

    public function test_progress_history_hides_stale_score_and_uses_status_action_until_provider_review_is_ready(): void
    {
        [$user, $session] = $this->fixture();
        Score::create([
            'interview_session_id' => $session->id,
            'overall_readiness_score' => 99,
            'readiness_band' => 'Excellent',
        ]);
        $session->update(['feedback_status' => 'pending']);

        $this->actingAs($user)->get(route('user.progress'))
            ->assertOk()
            ->assertSee('Check AI progress')
            ->assertDontSee('<span class="history-score-value">99%</span>', false);

        Http::assertNothingSent();
    }

    /** @return array{User, InterviewSession, InterviewAnswer} */
    private function fixture(): array
    {
        $user = User::factory()->create(['status' => 'active', 'is_admin' => false]);
        $category = Category::create(['title' => 'Technical']);
        $session = InterviewSession::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'difficulty' => 'medium',
            'target_position' => 'Database Developer',
            'num_questions' => 1,
            'response_mode' => 'text',
            'status' => 'completed',
            'feedback_status' => 'pending',
        ]);
        $question = Question::create([
            'category_id' => $category->id,
            'interview_session_id' => $session->id,
            'question_text' => 'How would you diagnose a slow database query?',
            'type' => 'Technical',
            'difficulty' => 'medium',
            'status' => 'active',
        ]);
        $answer = InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => 'I inspected the query plan, compared row estimates, and verified index usage before changing the query.',
            'response_mode' => 'text',
        ]);

        return [$user, $session, $answer];
    }
}
