<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\Category;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InterviewAdaptivePreparedQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE_QUESTIONS = [
        'How would you diagnose a slow database query in a Developer API?',
        'How would you test a Developer API change before deployment?',
        'How would you verify error handling in a Developer web application?',
    ];

    private const ANSWER = 'I built an inventory API in PHP, tested its endpoints, and reduced validation errors by checking malformed requests.';

    private const ADAPTIVE_QUESTION = 'How did you verify the inventory API handled malformed requests before deploying it as a Developer?';

    private const FINAL_ADAPTIVE_QUESTION = 'Thanks for sharing. This is the final question: How did you verify the inventory API handled malformed requests before deploying it as a Developer?';

    public function test_valid_answer_grounded_ai_follow_up_uses_the_next_prepared_slot_and_is_bank_saved(): void
    {
        $chatPrompts = [];
        [$user, $session, $opening, $next] = $this->startPreparedInterview(
            fn (string $prompt): string => self::ADAPTIVE_QUESTION,
            $chatPrompts
        );
        $payload = $this->answerPayload($session, $opening);

        $first = $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id, 'active_interview_provider' => 'openai'])
            ->postJson(route('interview.chatReply'), $payload)
            ->assertOk()
            ->assertJsonPath('next_question_id', $next->id)
            ->assertJsonPath('next_question_text', self::ADAPTIVE_QUESTION)
            ->assertJsonPath('source_type', 'ai_generated')
            ->assertJsonPath('ai_provider', 'openai');

        $this->assertCount(1, $chatPrompts);
        $this->assertStringContainsString('inventory API', $chatPrompts[0]);
        $this->assertSame(self::ADAPTIVE_QUESTION, Question::findOrFail($next->id)->question_text);
        $this->assertSame('AI-generated answer-based interview question', Question::findOrFail($next->id)->source_name);
        $this->assertSame(4, Question::where('interview_session_id', $session->id)->count());
        $this->assertSame(4, Question::whereNull('interview_session_id')->count());
        $this->assertDatabaseHas('questions', [
            'interview_session_id' => null,
            'question_text' => self::ROLE_QUESTIONS[0],
            'source_type' => 'ai_generated',
        ]);
        $this->assertDatabaseHas('questions', [
            'interview_session_id' => null,
            'question_text' => self::ADAPTIVE_QUESTION,
            'source_type' => 'ai_generated',
            'ai_provider' => 'openai',
            'source_name' => 'AI-generated answer-based interview question',
        ]);
        $this->assertSame(1, InterviewAnswer::where('interview_session_id', $session->id)->whereNull('retry_of_answer_id')->count());

        $second = $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.chatReply'), array_merge($payload, ['resume_saved_answer' => true]))
            ->assertOk();
        $this->assertSame($first->json('next_question_id'), $second->json('next_question_id'));
        $this->assertSame($first->json('next_question_text'), $second->json('next_question_text'));
        $this->assertCount(1, $chatPrompts);
        $this->assertSame(4, Question::where('interview_session_id', $session->id)->count());
        $this->assertSame(4, Question::whereNull('interview_session_id')->count());
        $this->assertSame(1, InterviewAnswer::where('interview_session_id', $session->id)->whereNull('retry_of_answer_id')->count());
    }

    public static function rejectedAdaptiveReplies(): array
    {
        return [
            'provider unavailable' => [null],
            'unrelated provider question' => ['How would you inspect a lifeboat before sailing as a Developer?'],
        ];
    }

    public function test_one_selected_question_can_become_an_answer_based_final_question(): void
    {
        $chatPrompts = [];
        [$user, $session, $opening, $next] = $this->startPreparedInterview(
            fn (string $prompt): string => self::FINAL_ADAPTIVE_QUESTION,
            $chatPrompts,
            1
        );

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id, 'active_interview_provider' => 'openai'])
            ->postJson(route('interview.chatReply'), $this->answerPayload($session, $opening))
            ->assertOk()
            ->assertJsonPath('next_question_id', $next->id)
            ->assertJsonPath('next_question_text', self::FINAL_ADAPTIVE_QUESTION);

        $this->assertCount(1, $chatPrompts);
        $this->assertStringContainsString('FINAL question', $chatPrompts[0]);
        $this->assertSame(2, Question::where('interview_session_id', $session->id)->count());
        $this->assertSame(2, Question::whereNull('interview_session_id')->count());
        $this->assertDatabaseHas('questions', [
            'interview_session_id' => null,
            'question_text' => self::FINAL_ADAPTIVE_QUESTION,
            'source_name' => 'AI-generated answer-based interview question',
        ]);
    }

    public function test_short_meaningful_answer_still_gets_an_ai_follow_up(): void
    {
        $chatPrompts = [];
        $followUp = 'How would you test the Python pipelines you built as a Developer?';
        [$user, $session, $opening, $next] = $this->startPreparedInterview(
            fn (string $prompt): string => $followUp,
            $chatPrompts
        );
        $payload = $this->answerPayload($session, $opening);
        $payload['answer_text'] = 'I built Python pipelines.';

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id, 'active_interview_provider' => 'openai'])
            ->postJson(route('interview.chatReply'), $payload)
            ->assertOk()
            ->assertJsonPath('next_question_id', $next->id)
            ->assertJsonPath('next_question_text', $followUp);

        $this->assertCount(1, $chatPrompts);
        $this->assertStringContainsString('Python pipelines', $chatPrompts[0]);
        $this->assertSame($followUp, Question::findOrFail($next->id)->question_text);
    }

    public function test_short_meaningful_answer_does_not_accept_an_unrelated_ai_question(): void
    {
        $chatPrompts = [];
        [$user, $session, $opening, $next] = $this->startPreparedInterview(
            fn (string $prompt): string => 'How would you test OAuth authentication in a Developer API?',
            $chatPrompts
        );
        $payload = $this->answerPayload($session, $opening);
        $payload['answer_text'] = 'I built Python pipelines.';

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id, 'active_interview_provider' => 'openai'])
            ->postJson(route('interview.chatReply'), $payload)
            ->assertOk()
            ->assertJsonPath('next_question_id', $next->id)
            ->assertJsonPath('next_question_text', self::ROLE_QUESTIONS[0]);

        $this->assertNotEmpty($chatPrompts);
        $this->assertSame(self::ROLE_QUESTIONS[0], Question::findOrFail($next->id)->question_text);
        $this->assertSame(3, Question::whereNull('interview_session_id')->count());
        $this->assertSame(0, Question::where('interview_session_id', $session->id)
            ->whereIn('source_type', ['local_question_fallback', 'local_follow_up_fallback', 'validated_local_follow_up'])
            ->count());
    }

    public function test_autosave_does_not_reveal_prepared_question_while_answer_follow_up_is_pending(): void
    {
        $chatPrompts = [];
        [$user, $session, $opening, $next] = $this->startPreparedInterview(
            fn (string $prompt): string => self::ADAPTIVE_QUESTION,
            $chatPrompts
        );

        // chatReply saves the answer before it asks the provider. Model that
        // pending interval by persisting the answer without advancing the turn.
        InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $opening->id,
            'answer_text' => self::ANSWER,
            'response_mode' => 'text',
            'score' => 0,
        ]);

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.saveState'), [
                'current_question_index' => 1,
                'session_state' => json_encode(['has_started' => true, 'currentQIdx' => 1]),
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(0, InterviewSession::findOrFail($session->id)->current_question_index);
        $this->assertSessionViewsShowRevealedQuestions($user, $session, [$opening->id], 0);

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.chatReply'), $this->answerPayload($session, $next))
            ->assertStatus(409);
        $this->assertSame(1, InterviewAnswer::where('interview_session_id', $session->id)->count());

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id, 'active_interview_provider' => 'openai'])
            ->postJson(route('interview.chatReply'), array_merge(
                $this->answerPayload($session, $opening),
                ['resume_saved_answer' => true]
            ))
            ->assertOk()
            ->assertJsonPath('next_question_id', $next->id)
            ->assertJsonPath('next_question_text', self::ROLE_QUESTIONS[0]);

        $this->assertSame(1, InterviewSession::findOrFail($session->id)->current_question_index);
        $this->assertCount(0, $chatPrompts);
        $this->assertSame(1, InterviewAnswer::where('interview_session_id', $session->id)->count());

        // The browser may have saved its old index while chatReply was in
        // flight. On resume the server's revealed turn must take precedence.
        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.saveState'), [
                'current_question_index' => 0,
                'session_state' => json_encode(['has_started' => true, 'currentQIdx' => 0]),
            ])
            ->assertOk();
        $this->assertSame(1, InterviewSession::findOrFail($session->id)->current_question_index);
        $this->assertSessionViewsShowRevealedQuestions($user, $session, [$opening->id, $next->id], 1);
    }

    #[DataProvider('rejectedAdaptiveReplies')]
    public function test_failed_or_unreliable_ai_follow_up_uses_the_saved_role_question_without_local_backup(?string $reply): void
    {
        $chatPrompts = [];
        [$user, $session, $opening, $next] = $this->startPreparedInterview(
            fn (string $prompt): ?string => $reply,
            $chatPrompts
        );

        $payload = $this->answerPayload($session, $opening);
        $first = $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id, 'active_interview_provider' => 'openai'])
            ->postJson(route('interview.chatReply'), $payload)
            ->assertOk()
            ->assertJsonPath('next_question_id', $next->id)
            ->assertJsonPath('next_question_text', self::ROLE_QUESTIONS[0])
            ->assertJsonPath('source_type', 'ai_generated')
            ->assertJsonPath('ai_provider', 'openai');

        $this->assertNotEmpty($chatPrompts);
        $this->assertSame(self::ROLE_QUESTIONS[0], Question::findOrFail($next->id)->question_text);
        $this->assertSame(4, Question::where('interview_session_id', $session->id)->count());
        $this->assertSame(3, Question::whereNull('interview_session_id')->count());
        $this->assertSame(0, Question::where('interview_session_id', $session->id)
            ->whereIn('source_type', ['local_question_fallback', 'local_follow_up_fallback', 'validated_local_follow_up'])
            ->count());
        $this->assertSame(1, InterviewAnswer::where('interview_session_id', $session->id)->whereNull('retry_of_answer_id')->count());

        $providerRequestsAfterFailure = count($chatPrompts);
        $second = $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.chatReply'), array_merge($payload, ['resume_saved_answer' => true]))
            ->assertOk();
        $this->assertSame($first->json('next_question_id'), $second->json('next_question_id'));
        $this->assertSame($first->json('next_question_text'), $second->json('next_question_text'));
        $this->assertSame($providerRequestsAfterFailure, count($chatPrompts));
    }

    private function startPreparedInterview(callable $adaptiveReply, array &$chatPrompts, int $count = 3): array
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        Setting::setVal('int_follow_up', true, 'interview', 'boolean');
        config([
            'services.interview_follow_up.max_retries' => 1,
            'services.interview_follow_up.max_providers' => 1,
            'services.interview_follow_up.http_attempts' => 1,
        ]);
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Job Interview',
            'description' => 'Job interview practice',
            'status' => 'active',
            'type' => 'core',
        ]);
        AiProvider::create([
            'name' => 'OpenAI',
            'api_endpoint' => 'https://api.openai.com/v1/chat/completions/',
            'api_key' => Crypt::encryptString('test-openai-key'),
            'status' => 'active',
            'is_primary' => true,
        ]);
        $this->fakeProvider($adaptiveReply, $chatPrompts);

        $this->actingAs($user)
            ->from(route('interview.setup'))
            ->post(route('interview.start'), [
                'category_id' => $category->id,
                'difficulty' => 'medium',
                'target_position' => 'Developer',
                'num_questions' => $count,
                'question_types' => ['Technical'],
                'response_mode' => 'text',
                'interviewer_avatar' => 'friendly_recruiter',
                'time_limit' => 0,
                'ai_provider' => 'openai',
            ])
            ->assertRedirect(route('interview.session'));

        $session = InterviewSession::where('user_id', $user->id)->sole();
        $questions = Question::where('interview_session_id', $session->id)->orderBy('id')->get();
        $this->assertCount($count + 1, $questions);
        $this->assertSame(array_slice(self::ROLE_QUESTIONS, 0, $count), $questions->skip(1)->pluck('question_text')->all());

        return [$user, $session, $questions->get(0), $questions->get(1)];
    }

    private function fakeProvider(callable $adaptiveReply, array &$chatPrompts): void
    {
        Http::fake(['api.openai.com/*' => function ($request) use ($adaptiveReply, &$chatPrompts) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                return $this->providerResponse(json_encode(['questions' => array_slice(self::ROLE_QUESTIONS, 0, (int) $match[1])]));
            }
            if (str_contains($prompt, 'Create ONE spoken opening introduction')) {
                return $this->providerResponse('Hi, nice to meet you. I will be your AI interviewer for the Developer interview. No need to be perfect; answer naturally. Tell me about yourself.');
            }
            $chatPrompts[] = $prompt;
            $reply = $adaptiveReply($prompt);

            return $reply === null
                ? Http::response(['error' => 'provider unavailable'], 503)
                : $this->providerResponse($reply);
        }]);
    }

    private function answerPayload(InterviewSession $session, Question $question): array
    {
        return [
            'session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => self::ANSWER,
            'response_mode' => 'text',
        ];
    }

    private function assertSessionViewsShowRevealedQuestions(User $user, InterviewSession $session, array $questionIds, int $currentIndex): void
    {
        foreach ([
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126 Safari/537.36',
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Mobile Safari/537.36',
        ] as $userAgent) {
            $response = $this->actingAs($user)
                ->withSession(['active_interview_id' => $session->id])
                ->withHeader('User-Agent', $userAgent)
                ->get(route('interview.session'))
                ->assertOk();
            $html = $response->getContent();
            $this->assertSame(1, preg_match('/const initialQuestions = (\[.*?\]);\s*let questions =/s', $html, $initialMatch));
            $initialQuestions = json_decode($initialMatch[1], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($questionIds, array_column($initialQuestions, 'id'));
            $this->assertSame(1, preg_match('/const savedSessionState = (\{.*?\});\s*const initialQuestions =/s', $html, $savedMatch));
            $savedState = json_decode($savedMatch[1], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($currentIndex, $savedState['currentQIdx']);
        }
    }

    private function providerResponse(string $content)
    {
        return Http::response(['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['content' => $content],
        ]]], 200);
    }
}
