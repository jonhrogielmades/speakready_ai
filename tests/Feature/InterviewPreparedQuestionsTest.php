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

class InterviewPreparedQuestionsTest extends TestCase
{
    use RefreshDatabase;

    public static function supportedQuestionCounts(): array
    {
        return [
            'one question' => [1],
            'three questions' => [3],
            'five questions' => [5],
            'ten questions' => [10],
        ];
    }

    #[DataProvider('supportedQuestionCounts')]
    public function test_each_selected_count_is_prepared_in_the_session_and_bank_before_the_first_answer(int $count): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();

        $questions = array_slice($this->preparedQuestionTexts(), 0, $count);
        $offset = 0;
        $batchSizes = [];
        $providerRequests = 0;
        Http::fake(['api.openai.com/*' => function ($request) use ($questions, &$offset, &$batchSizes, &$providerRequests) {
            $providerRequests++;
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                $size = (int) $match[1];
                $batchSizes[] = $size;
                $batch = array_slice($questions, $offset, $size);
                $offset += count($batch);

                return $this->providerResponse(json_encode(['questions' => $batch]));
            }

            return $this->providerResponse('Hi, nice to meet you. I will be your AI interviewer for the Developer interview. Tell me about yourself.');
        }]);

        $this->actingAs($user)
            ->from(route('interview.setup'))
            ->post(route('interview.start'), array_merge($this->startPayload($category), ['num_questions' => $count]))
            ->assertRedirect(route('interview.session'));

        $session = InterviewSession::where('user_id', $user->id)->sole();
        $sessionQuestions = Question::where('interview_session_id', $session->id)->orderBy('id')->get();
        $bank = Question::whereNull('interview_session_id')
            ->where('category_id', $category->id)
            ->where('source_type', 'ai_generated')
            ->orderBy('id')
            ->get();

        $this->assertCount($count + 1, $sessionQuestions);
        $this->assertSame('real_interview_opening', $sessionQuestions->first()->source_type);
        $this->assertSame('Hi, nice to meet you. I will be your AI interviewer for the Developer interview. Tell me about yourself.', $sessionQuestions->first()->question_text);
        $this->assertNull($sessionQuestions->first()->ai_provider);
        $this->assertSame($questions, $sessionQuestions->skip(1)->pluck('question_text')->all());
        $this->assertCount($count, $bank);
        $this->assertSame($questions, $bank->pluck('question_text')->all());
        $this->assertSame([$count], $batchSizes);

        $requestsBeforeAnswer = $providerRequests;
        Setting::setVal('int_follow_up', false, 'interview', 'boolean');
        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.chatReply'), [
                'session_id' => $session->id,
                'question_id' => $sessionQuestions->first()->id,
                'answer_text' => 'I spent my weekend learning to grow tomatoes in my garden.',
                'response_mode' => 'text',
            ])
            ->assertOk()
            ->assertJsonPath('next_question_id', $sessionQuestions->get(1)->id)
            ->assertJsonPath('next_question_text', $questions[0]);

        $this->assertSame($requestsBeforeAnswer, $providerRequests);
        $this->assertSame($count + 1, Question::where('interview_session_id', $session->id)->count());
        $this->assertSame($count, Question::whereNull('interview_session_id')->where('category_id', $category->id)->count());
    }

    public function test_selected_ten_questions_are_prepared_and_saved_to_the_admin_bank(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();

        $questions = $this->preparedQuestionTexts();
        $offset = 0;
        $batchSizes = [];
        $prompts = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($questions, &$offset, &$batchSizes, &$prompts) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            $prompts[] = $prompt;
            if (preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                $size = (int) $match[1];
                $batchSizes[] = $size;
                $batch = array_slice($questions, $offset, $size);
                $offset += count($batch);

                return $this->providerResponse(json_encode(['questions' => $batch]));
            }

            return $this->providerResponse('Hi, nice to meet you. I will be your AI interviewer for the Developer interview. Tell me about yourself.');
        }]);

        $this->actingAs($user)
            ->from(route('interview.setup'))
            ->post(route('interview.start'), $this->startPayload($category))
            ->assertRedirect(route('interview.session'));

        $session = InterviewSession::where('user_id', $user->id)->sole();
        $sessionQuestions = Question::where('interview_session_id', $session->id)->orderBy('id')->get();
        $opening = $sessionQuestions->first();
        $prepared = $sessionQuestions->skip(1)->values();
        $bank = Question::whereNull('interview_session_id')
            ->where('category_id', $category->id)
            ->where('source_type', 'ai_generated')
            ->orderBy('id')
            ->get();

        $this->assertCount(11, $sessionQuestions);
        $this->assertSame('real_interview_opening', $opening->source_type);
        $this->assertSame('Hi, nice to meet you. I will be your AI interviewer for the Developer interview. Tell me about yourself.', $opening->question_text);
        $this->assertNull($opening->ai_provider);
        $this->assertSame($questions, $prepared->pluck('question_text')->all());
        $this->assertSame($questions, $bank->pluck('question_text')->all());
        $this->assertTrue($prepared->every(fn (Question $question): bool => $question->type === 'Technical'
            && $question->source_type === 'ai_generated'
            && $question->ai_provider === 'openai'));
        $this->assertTrue($bank->every(fn (Question $question): bool => $question->ai_provider === 'openai'));
        $this->assertNotEmpty($batchSizes);
        $this->assertTrue(collect($batchSizes)->every(fn (int $size): bool => $size >= 1 && $size <= 10));
        $this->assertTrue(collect($prompts)->contains(fn (string $prompt): bool => str_contains($prompt, "target position: 'Developer'")));

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->get(route('interview.session'))
            ->assertOk()
            ->assertDontSee($questions[1], false);

        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.chatReply'), [
                'session_id' => $session->id,
                'question_id' => $prepared->get(1)->id,
                'answer_text' => 'I answered a future question before the introduction.',
                'response_mode' => 'text',
            ])
            ->assertStatus(409);
        $this->assertSame(0, InterviewAnswer::where('interview_session_id', $session->id)->count());

        $requestsBeforeAnswer = count($prompts);
        Setting::setVal('int_follow_up', false, 'interview', 'boolean');
        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id])
            ->postJson(route('interview.chatReply'), [
                'session_id' => $session->id,
                'question_id' => $opening->id,
                'answer_text' => 'My favorite color is blue, and I enjoy gardening on weekends.',
                'response_mode' => 'text',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('next_question_id', $prepared->first()->id)
            ->assertJsonPath('next_question_text', $questions[0]);

        $this->assertSame($requestsBeforeAnswer, count($prompts));
        $this->assertSame(11, Question::where('interview_session_id', $session->id)->count());
        $this->assertSame(10, Question::whereNull('interview_session_id')->where('category_id', $category->id)->count());
    }

    public function test_mixed_question_types_are_balanced_in_one_generation_batch_and_saved_with_their_types(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();

        $questions = [
            'How would you diagnose a slow database query in a Developer API?',
            'Tell me about a time you worked with another Developer to resolve an API requirement conflict?',
            'How would you test a Developer API change before deploying it to production?',
            'Describe a time you explained a software design tradeoff to your Developer team?',
            'How would you troubleshoot a deployment failure in a Developer workflow?',
            'Share a time you coordinated with a Developer teammate to finish a software release under a deadline?',
            'How would you validate sensitive user data handling in a Developer web application?',
            'Tell me about a time you learned from a code review in a Developer project?',
            'How would you diagnose an intermittent API timeout as a Developer?',
            'Describe a time you found and fixed a defect during a Developer team project?',
        ];
        $generationRequests = 0;
        $batchSizes = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($questions, &$generationRequests, &$batchSizes) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                $generationRequests++;
                $batchSizes[] = (int) $match[1];

                return $this->providerResponse(json_encode(['questions' => $questions]));
            }

            return $this->providerResponse('Hi, nice to meet you. I will be your AI interviewer for the Developer interview. Tell me about yourself.');
        }]);

        $this->actingAs($user)
            ->from(route('interview.setup'))
            ->post(route('interview.start'), array_merge($this->startPayload($category), [
                'question_types' => ['Technical', 'Behavioral'],
            ]))
            ->assertRedirect(route('interview.session'));

        $session = InterviewSession::where('user_id', $user->id)->sole();
        $sessionQuestions = Question::where('interview_session_id', $session->id)->orderBy('id')->get()->skip(1)->values();
        $bank = Question::whereNull('interview_session_id')
            ->where('category_id', $category->id)
            ->where('source_type', 'ai_generated')
            ->get();

        $this->assertSame(1, $generationRequests);
        $this->assertSame([10], $batchSizes);
        $this->assertCount(10, $sessionQuestions);
        $this->assertCount(10, $bank);
        $this->assertSame(5, $sessionQuestions->where('type', 'Technical')->count());
        $this->assertSame(5, $sessionQuestions->where('type', 'Behavioral')->count());
        $this->assertSame(5, $bank->where('type', 'Technical')->count());
        $this->assertSame(5, $bank->where('type', 'Behavioral')->count());
        $this->assertEqualsCanonicalizing($questions, $sessionQuestions->pluck('question_text')->all());
        $this->assertEqualsCanonicalizing(
            $sessionQuestions->mapWithKeys(fn (Question $question): array => [$question->question_text => $question->type])->all(),
            $bank->mapWithKeys(fn (Question $question): array => [$question->question_text => $question->type])->all()
        );
    }

    private function preparedQuestionTexts(): array
    {
        return [
            'How would you diagnose a slow database query in a Developer API?',
            'How would you test a Developer API change before deploying it to production?',
            'How would you troubleshoot a deployment failure in a Developer workflow?',
            'How would you validate sensitive user data handling in a Developer web application?',
            'How would you diagnose an intermittent API timeout as a Developer?',
            'How would you design and test a rollback plan for a Developer release?',
            'How would you verify a database migration before a Developer deployment?',
            'How would you monitor an API after a Developer feature release?',
            'How would you diagnose and fix a concurrency bug in a Developer service?',
            'How would you validate input and error handling in a Developer API?',
        ];
    }

    public function test_incomplete_and_unrelated_provider_questions_leave_no_partial_rows(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();
        $generationRequests = 0;

        Http::fake(['api.openai.com/*' => function ($request) use (&$generationRequests) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (str_contains($prompt, 'mock interview questions')) {
                $generationRequests++;
                return $this->providerResponse(json_encode(['questions' => [
                    'How would you diagnose a slow database query in a Developer API?',
                    'How would you inspect a lifeboat before sailing as a Developer?',
                ]]));
            }

            return $this->providerResponse('Hi, nice to meet you. I will be your AI interviewer for the Developer interview. Tell me about yourself.');
        }]);

        $this->actingAs($user)
            ->from(route('interview.setup'))
            ->post(route('interview.start'), $this->startPayload($category))
            ->assertRedirect(route('interview.setup'))
            ->assertSessionHasErrors('ai_provider');

        $this->assertGreaterThan(0, $generationRequests);
        $this->assertDatabaseCount('interview_sessions', 0);
        $this->assertDatabaseCount('questions', 0);
    }

    private function category(): Category
    {
        return Category::create([
            'title' => 'Job Interview',
            'description' => 'Job interview practice',
            'status' => 'active',
            'type' => 'core',
        ]);
    }

    private function provider(): void
    {
        AiProvider::create([
            'name' => 'OpenAI',
            'api_endpoint' => 'https://api.openai.com/v1/chat/completions/',
            'api_key' => Crypt::encryptString('test-openai-key'),
            'status' => 'active',
            'is_primary' => true,
        ]);
    }

    private function startPayload(Category $category): array
    {
        return [
            'category_id' => $category->id,
            'difficulty' => 'medium',
            'target_position' => 'Developer',
            'num_questions' => 10,
            'question_types' => ['Technical'],
            'response_mode' => 'text',
            'interviewer_avatar' => 'friendly_recruiter',
            'time_limit' => 0,
            'ai_provider' => 'openai',
        ];
    }

    private function providerResponse(string $content)
    {
        return Http::response(['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['content' => $content],
        ]]], 200);
    }
}
