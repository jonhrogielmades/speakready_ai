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

    public function test_another_user_reuses_a_complete_ai_question_bank_for_the_same_position_without_provider_calls(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $category = $this->category();
        $this->provider();
        $firstUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $secondUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $texts = $this->preparedQuestionTexts();
        $batchSizes = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($texts, &$batchSizes) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (! preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                return Http::response(['error' => 'unexpected provider request'], 503);
            }
            $batchSizes[] = (int) $match[1];

            return $this->providerResponse(json_encode(['questions' => array_slice($texts, 0, (int) $match[1])]));
        }]);

        $firstSession = $this->startPreparedForUser($firstUser, $category);
        $bank = Question::whereNull('interview_session_id')->where('category_id', $category->id)->orderBy('id')->get();
        $this->assertCount(10, $bank);
        $this->assertTrue($bank->every(fn (Question $question): bool =>
            $question->position_key === 'developer'
            && $question->target_position === 'Developer'
            && $question->language_code === 'en'
            && (bool) $question->is_reusable
            && $question->source_type === 'ai_generated'
        ));

        AiProvider::query()->update(['status' => 'inactive']);
        $secondSession = $this->startPreparedForUser($secondUser, $category, ['target_position' => '  developer  ']);
        $secondQuestions = Question::where('interview_session_id', $secondSession->id)->orderBy('id')->get();
        $this->assertSame([10], $batchSizes);
        $this->assertCount(11, $secondQuestions);
        $this->assertEqualsCanonicalizing($texts, $secondQuestions->skip(1)->pluck('question_text')->all());
        $this->assertTrue($secondQuestions->skip(1)->every(fn (Question $question): bool =>
            $question->source_type === 'ai_generated' && $question->ai_provider === 'openai'
        ));
        $this->assertSame(10, Question::whereNull('interview_session_id')->where('category_id', $category->id)->count());
        $this->assertNotSame(
            Question::where('interview_session_id', $firstSession->id)->orderBy('id')->skip(1)->firstOrFail()->id,
            $secondQuestions->get(1)->id
        );
    }

    public function test_partial_bank_coverage_generates_only_the_missing_role_questions(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $category = $this->category();
        $this->provider();
        $firstUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $secondUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $texts = array_slice($this->preparedQuestionTexts(), 0, 3);
        $batchSizes = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($texts, &$batchSizes) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (! preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                return Http::response(['error' => 'unexpected provider request'], 503);
            }
            $size = (int) $match[1];
            $batchSizes[] = $size;

            return $this->providerResponse(json_encode(['questions' => match ($size) {
                1 => [$texts[0]],
                2 => [$texts[1], $texts[2]],
                default => [],
            }]));
        }]);

        $this->startPreparedForUser($firstUser, $category, ['num_questions' => 1]);
        $secondSession = $this->startPreparedForUser($secondUser, $category, ['num_questions' => 3]);
        $prepared = Question::where('interview_session_id', $secondSession->id)->orderBy('id')->get()->skip(1);

        $this->assertSame([1, 2], $batchSizes);
        $this->assertCount(3, $prepared);
        $this->assertEqualsCanonicalizing($texts, $prepared->pluck('question_text')->all());
        $this->assertSame(3, Question::whereNull('interview_session_id')->where('category_id', $category->id)->count());
    }

    public function test_bank_questions_are_not_shared_with_a_different_position_in_the_same_job_category(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $category = $this->category();
        $this->provider();
        $firstUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $secondUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $developerQuestion = $this->preparedQuestionTexts()[0];
        $testerQuestion = 'How would you validate a QA Tester regression plan before a release?';
        $batchSizes = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($developerQuestion, $testerQuestion, &$batchSizes) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (! preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                return Http::response(['error' => 'unexpected provider request'], 503);
            }
            $batchSizes[] = (int) $match[1];
            $text = str_contains($prompt, "target position: 'QA Tester'") ? $testerQuestion : $developerQuestion;

            return $this->providerResponse(json_encode(['questions' => [$text]]));
        }]);

        $firstSession = $this->startPreparedForUser($firstUser, $category, ['num_questions' => 1]);
        $secondSession = $this->startPreparedForUser($secondUser, $category, [
            'num_questions' => 1,
            'target_position' => 'QA Tester',
        ]);
        $this->assertSame($firstSession->job_category, $secondSession->job_category);
        $this->assertSame([1, 1], $batchSizes);
        $this->assertSame(
            $testerQuestion,
            Question::where('interview_session_id', $secondSession->id)->orderBy('id')->skip(1)->firstOrFail()->question_text
        );
        $this->assertEqualsCanonicalizing(
            ['developer', 'qa tester'],
            Question::whereNull('interview_session_id')->pluck('position_key')->all()
        );
    }

    public function test_bank_reuse_requires_the_full_role_question_context(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $category = $this->category();
        $otherCategory = Category::create([
            'title' => 'Other Job Interview Bank',
            'description' => 'Separate question category',
            'status' => 'active',
            'type' => 'core',
        ]);
        $this->provider();
        $seedUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $texts = $this->preparedQuestionTexts();
        $batchSizes = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($texts, &$batchSizes) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (! preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                return Http::response(['error' => 'unexpected provider request'], 503);
            }
            $batchSizes[] = (int) $match[1];
            $text = count($batchSizes) === 1 ? $texts[0] : $texts[9];

            return $this->providerResponse(json_encode(['questions' => [$text]]));
        }]);

        $this->startPreparedForUser($seedUser, $category, ['num_questions' => 1]);
        $seed = Question::whereNull('interview_session_id')->firstOrFail();
        $this->assertTrue((bool) $seed->is_reusable);
        $baseline = $seed->only([
            'category_id', 'difficulty', 'type', 'status', 'industry', 'seniority',
            'source_name', 'source_type', 'ai_provider', 'target_position',
            'position_key', 'language_code', 'reuse_context_key', 'is_reusable',
        ]);
        $seed->delete();
        $mismatches = [
            ['category_id' => $otherCategory->id],
            ['position_key' => 'qa tester'],
            ['difficulty' => 'hard'],
            ['type' => 'Behavioral'],
            ['industry' => 'Healthcare'],
            ['seniority' => 'senior'],
            ['language_code' => 'fil'],
            ['is_reusable' => false],
        ];
        foreach ($mismatches as $index => $mismatch) {
            Question::create(array_merge($baseline, ['question_text' => $texts[$index + 1]], $mismatch));
        }

        $session = $this->startPreparedForUser($user, $category, ['num_questions' => 1]);

        $this->assertSame([1, 1], $batchSizes);
        $this->assertSame(
            $texts[9],
            Question::where('interview_session_id', $session->id)->orderBy('id')->skip(1)->firstOrFail()->question_text
        );
    }

    public static function personalizedQuestionContexts(): array
    {
        return [
            'resume' => [['resume_text' => 'Built a private inventory API for a capstone project.']],
            'job description' => [['job_description' => 'This specific opening requires maintaining a Kafka event pipeline.']],
        ];
    }

    #[DataProvider('personalizedQuestionContexts')]
    public function test_personalized_ai_bank_question_is_not_reused_for_another_user(array $context): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $category = $this->category();
        $this->provider();
        $firstUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $secondUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $texts = array_slice($this->preparedQuestionTexts(), 0, 2);
        $batchSizes = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($texts, &$batchSizes) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if (! preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match)) {
                return Http::response(['error' => 'unexpected provider request'], 503);
            }
            $batchSizes[] = (int) $match[1];

            return $this->providerResponse(json_encode(['questions' => [$texts[count($batchSizes) - 1]]]));
        }]);

        $this->startPreparedForUser($firstUser, $category, array_merge(['num_questions' => 1], $context));
        $personalizedBankQuestion = Question::whereNull('interview_session_id')->firstOrFail();
        $this->assertFalse((bool) $personalizedBankQuestion->is_reusable);
        $secondSession = $this->startPreparedForUser($secondUser, $category, ['num_questions' => 1]);

        $this->assertSame([1, 1], $batchSizes);
        $this->assertSame(
            $texts[1],
            Question::where('interview_session_id', $secondSession->id)->orderBy('id')->skip(1)->firstOrFail()->question_text
        );
        $this->assertSame(2, Question::whereNull('interview_session_id')->count());
    }

    private function startPreparedForUser(User $user, Category $category, array $overrides = []): InterviewSession
    {
        $this->actingAs($user)
            ->from(route('interview.setup'))
            ->post(route('interview.start'), array_merge($this->startPayload($category), $overrides))
            ->assertRedirect(route('interview.session'));

        return InterviewSession::where('user_id', $user->id)->sole();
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

    public function test_incomplete_set_caches_valid_partial_questions_and_next_start_generates_only_missing_slots(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();
        $generationRequests = 0;
        $phase = 'initial';
        $missingQuestions = array_slice($this->preparedQuestionTexts(), 1);
        $requestedCounts = [];

        Http::fake(['api.openai.com/*' => function ($request) use (&$generationRequests, &$phase, $missingQuestions, &$requestedCounts) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            if ($phase === 'retry') {
                preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match);
                $requestedCounts[] = (int) ($match[1] ?? 0);

                return $this->providerResponse(json_encode(['questions' => $missingQuestions]));
            }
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
        $this->assertDatabaseCount('questions', 1);
        $this->assertTrue((bool) Question::whereNull('interview_session_id')->sole()->is_reusable);

        $phase = 'retry';
        $secondUser = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $session = $this->startPreparedForUser($secondUser, $category);
        $this->assertSame([9], $requestedCounts);
        $this->assertCount(11, Question::where('interview_session_id', $session->id)->get());
        $this->assertSame(10, Question::whereNull('interview_session_id')->count());
    }

    public function test_short_first_provider_response_is_topped_up_before_the_interview_starts(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();
        $texts = array_slice($this->preparedQuestionTexts(), 0, 3);
        $requestedCounts = [];
        Http::fake(['api.openai.com/*' => function ($request) use ($texts, &$requestedCounts) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            preg_match('/Generate\s+(\d+)\s+mock interview questions/i', $prompt, $match);
            $requestedCounts[] = (int) ($match[1] ?? 0);

            return $this->providerResponse(json_encode(['questions' => count($requestedCounts) === 1
                ? [$texts[0]]
                : array_slice($texts, 1)]));
        }]);

        $session = $this->startPreparedForUser($user, $category, ['num_questions' => 3]);

        $this->assertSame([3, 2], $requestedCounts);
        $this->assertSame($texts, Question::where('interview_session_id', $session->id)->orderBy('id')->get()->skip(1)->pluck('question_text')->all());
        $this->assertSame(3, Question::whereNull('interview_session_id')->count());
    }

    public function test_an_unavailable_first_provider_uses_another_configured_provider_for_preparation(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();
        AiProvider::create([
            'name' => 'Groq',
            'api_endpoint' => 'https://api.groq.com/openai/v1',
            'api_key' => Crypt::encryptString('test-groq-key'),
            'status' => 'active',
        ]);
        $question = $this->preparedQuestionTexts()[0];
        $urls = [];
        Http::fake(function ($request) use ($question, &$urls) {
            $urls[] = $request->url();

            return str_contains($request->url(), 'api.openai.com')
                ? Http::response(['error' => ['message' => 'provider unavailable']], 503)
                : $this->providerResponse(json_encode(['questions' => [$question]]));
        });

        $session = $this->startPreparedForUser($user, $category, ['num_questions' => 1]);

        $this->assertTrue(collect($urls)->contains(fn (string $url): bool => str_contains($url, 'api.openai.com')));
        $this->assertTrue(collect($urls)->contains(fn (string $url): bool => str_contains($url, 'api.groq.com')));
        $this->assertSame('groq', Question::where('interview_session_id', $session->id)->orderBy('id')->skip(1)->firstOrFail()->ai_provider);
    }

    public function test_personalized_interview_prefers_fresh_ai_and_can_use_generic_bank_when_providers_go_offline(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $category = $this->category();
        $this->provider();
        $texts = array_slice($this->preparedQuestionTexts(), 0, 2);
        $requests = 0;
        Http::fake(['api.openai.com/*' => function () use ($texts, &$requests) {
            return $this->providerResponse(json_encode(['questions' => [$texts[$requests++]]]));
        }]);

        $this->startPreparedForUser(User::factory()->create(), $category, ['num_questions' => 1]);
        $personalized = $this->startPreparedForUser(User::factory()->create(), $category, [
            'num_questions' => 1,
            'resume_text' => 'I built a private inventory API during a capstone project.',
        ]);
        $this->assertSame($texts[1], Question::where('interview_session_id', $personalized->id)->orderBy('id')->skip(1)->firstOrFail()->question_text);

        AiProvider::query()->update(['status' => 'inactive']);
        foreach ([
            ['resume_text' => 'I completed an unrelated private project.'],
            ['job_description' => 'This specific opening uses a private pipeline.'],
        ] as $context) {
            $session = $this->startPreparedForUser(User::factory()->create(), $category, array_merge(['num_questions' => 1], $context));
            $this->assertSame($texts[0], Question::where('interview_session_id', $session->id)->orderBy('id')->skip(1)->firstOrFail()->question_text);
        }
        $this->assertSame(2, $requests);
    }

    public function test_natural_personal_question_wording_is_accepted_for_the_selected_role(): void
    {
        Setting::setVal('int_max_questions', 10, 'interview', 'integer');
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $this->provider();
        $question = 'What attracted you to the Developer role?';
        Http::fake(['api.openai.com/*' => fn () => $this->providerResponse(json_encode(['questions' => [$question]]))]);

        $session = $this->startPreparedForUser($user, $category, [
            'num_questions' => 1,
            'question_types' => ['Personal'],
        ]);

        $saved = Question::where('interview_session_id', $session->id)->orderBy('id')->skip(1)->firstOrFail();
        $this->assertSame($question, $saved->question_text);
        $this->assertSame('Personal', $saved->type);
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
