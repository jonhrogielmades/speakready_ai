<?php

namespace Tests\Feature;

use App\Exceptions\AiFeedbackProviderFailureException;
use App\Services\AIService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GroqPreparedSummaryRegressionTest extends TestCase
{
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        foreach ([
            'GROQ_API_KEY' => 'groq_test_token',
            'GROQ_API_URL' => 'https://api.groq.com/openai/v1',
            'GROQ_MODEL' => 'openai/gpt-oss-120b',
        ] as $key => $value) {
            $this->originalEnv[$key] = getenv($key);
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function test_groq_summary_prompt_does_not_offer_the_prepared_numeric_score_as_answer_evidence(): void
    {
        Http::fakeSequence()->push($this->groqResponse(['session_feedback' => $this->validSummary()]));

        $review = $this->generateSummary();

        $this->assertSame('groq', $review['_provider_key']);
        $this->assertTrue($review['_strict_validation_passed']);
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');

            return data_get($request->data(), 'response_format.json_schema.name') === 'interview_session_feedback'
                && data_get($request->data(), 'response_format.json_schema.strict') === true
                && data_get($request->data(), 'model') === 'openai/gpt-oss-120b'
                && ! array_key_exists('reasoning_effort', $request->data())
                && ($request->data()['max_completion_tokens'] ?? $request->data()['max_tokens'] ?? null) === 2048
                && str_contains($prompt, 'For strengths, start with one short contiguous candidate_answer quote')
                && str_contains($prompt, 'For overall_feedback, write one paragraph of 5 to 10 complete sentences')
                && str_contains($prompt, 'candidate_answer is the only evidence of past actions and results')
                && str_contains($prompt, '"candidate_answer":"'.$this->savedAnswer().'"')
                && ! str_contains($prompt, '"answer_alignment":')
                && ! str_contains($prompt, '"score":92');
        });
    }

    public function test_groq_first_summary_correction_asks_for_exact_excerpts_and_accepts_grounded_fields(): void
    {
        $initial = $this->validSummary();
        $initial['strengths'] = 'The candidate verified the order status and expedited delivery.';
        $initial['overall_feedback'] = str_replace(
            'These are stated actions and an observed reaction.',
            'The candidate showed empathy and verified the order status to speed up delivery.',
            $initial['overall_feedback']
        );
        $valid = $this->validSummary();

        Http::fakeSequence()
            ->push($this->groqResponse(['session_feedback' => $initial]))
            ->push($this->groqResponse([
                'strengths' => $valid['strengths'],
                'overall_feedback' => $valid['overall_feedback'],
            ]));

        $review = $this->generateSummary();

        $this->assertSame('groq', $review['_provider_key']);
        $this->assertSame($valid['strengths'], $review['session_feedback']['strengths']);
        $this->assertSame($valid['overall_feedback'], $review['session_feedback']['overall_feedback']);
        Http::assertSentCount(2);
        $correction = Http::recorded()->last()[0]->data();
        $this->assertSame(
            ['strengths', 'overall_feedback'],
            data_get($correction, 'response_format.json_schema.schema.required')
        );
        $prompt = (string) data_get($correction, 'messages.1.content', '');
        $this->assertStringContainsString('copy a contiguous candidate_answer excerpt verbatim', $prompt);
        $this->assertStringContainsString('Never call an action already stated in candidate_answer an unreported detail.', $prompt);
        $this->assertStringContainsString('Do not infer empathy, verification, or faster delivery', $prompt);
        $this->assertStringContainsString($this->savedAnswer(), $prompt);
    }

    public function test_groq_correction_retries_a_transient_rate_limit_and_keeps_fabricated_score_rejected(): void
    {
        $invalid = $this->validSummary();
        $invalid['overall_feedback'] = str_replace(
            'These are stated actions and an observed reaction.',
            'The response scored 92, indicating strong alignment with the question.',
            $invalid['overall_feedback']
        );
        $rejected = [];

        Http::fakeSequence()
            ->push($this->groqResponse(['session_feedback' => $invalid]))
            ->push(['error' => ['message' => 'Temporary rate limit']], 429, ['Retry-After' => '0'])
            ->push($this->groqResponse(['overall_feedback' => $this->validSummary()['overall_feedback']]));

        $review = $this->generateSummary(function (?array $candidate, array $errors) use (&$rejected): void {
            $rejected = $errors;
        });

        $this->assertContains('session_feedback.overall_feedback contains unsupported numbers.', $rejected);
        $this->assertSame($this->validSummary()['overall_feedback'], $review['session_feedback']['overall_feedback']);
        $this->assertSame('groq', $review['_provider_key']);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request): bool =>
            data_get($request->data(), 'response_format.json_schema.name') === 'interview_session_feedback_correction'
            && data_get($request->data(), 'response_format.json_schema.schema.required') === ['overall_feedback']);
        $corrections = Http::recorded(fn ($request): bool =>
            data_get($request->data(), 'response_format.json_schema.name') === 'interview_session_feedback_correction');
        $this->assertCount(2, $corrections);
        foreach ($corrections as [$request]) {
            $this->assertSame('openai/gpt-oss-120b', data_get($request->data(), 'model'));
            $this->assertArrayNotHasKey('reasoning_effort', $request->data());
            $this->assertSame(1400, $request->data()['max_completion_tokens'] ?? $request->data()['max_tokens'] ?? null);
            $this->assertTrue(data_get($request->data(), 'response_format.json_schema.strict'));
        }
    }

    public function test_groq_retries_a_semantically_invalid_partial_summary_correction(): void
    {
        $initial = $this->validSummary();
        $initial['overall_feedback'] = str_replace(
            'These are stated actions and an observed reaction.',
            'The response scored 92, indicating strong alignment with the question.',
            $initial['overall_feedback']
        );
        $firstCorrection = str_replace(
            'These are stated actions and an observed reaction.',
            'The response scored 91, indicating strong alignment with the question.',
            $this->validSummary()['overall_feedback']
        );
        $rejections = [];

        Http::fakeSequence()
            ->push($this->groqResponse(['session_feedback' => $initial]))
            ->push($this->groqResponse(['overall_feedback' => $firstCorrection]))
            ->push($this->groqResponse(['overall_feedback' => $this->validSummary()['overall_feedback']]));

        $review = $this->generateSummary(function (?array $candidate, array $errors) use (&$rejections): void {
            $rejections[] = $errors;
        });

        $this->assertCount(2, $rejections);
        foreach ($rejections as $errors) {
            $this->assertContains('session_feedback.overall_feedback contains unsupported numbers.', $errors);
        }
        $this->assertSame($this->validSummary()['overall_feedback'], $review['session_feedback']['overall_feedback']);
        $this->assertSame('groq', $review['_provider_key']);
        Http::assertSentCount(3);
        $corrections = Http::recorded(fn ($request): bool =>
            data_get($request->data(), 'response_format.json_schema.name') === 'interview_session_feedback_correction');
        $this->assertCount(2, $corrections);
        $this->assertStringContainsString(
            'Correct only these still-invalid session feedback fields: overall_feedback.',
            (string) data_get($corrections->last()[0]->data(), 'messages.1.content', '')
        );
        $this->assertStringContainsString(
            'Never call an action already stated in candidate_answer an unreported detail.',
            (string) data_get($corrections->last()[0]->data(), 'messages.1.content', '')
        );
        $this->assertSame(
            ['overall_feedback'],
            data_get($corrections->last()[0]->data(), 'response_format.json_schema.schema.required')
        );
    }

    public function test_groq_second_correction_recovers_from_unclassified_strict_schema_400_in_json_object_mode(): void
    {
        $invalid = $this->validSummary();
        $invalid['overall_feedback'] = str_replace(
            'These are stated actions and an observed reaction.',
            'The response scored 92, indicating strong alignment with the question.',
            $invalid['overall_feedback']
        );
        $stillInvalid = str_replace('scored 92', 'scored 91', $invalid['overall_feedback']);

        Http::fakeSequence()
            ->push($this->groqResponse(['session_feedback' => $invalid]))
            ->push($this->groqResponse(['overall_feedback' => $stillInvalid]))
            ->push(['error' => [
                'type' => 'invalid_request_error',
                'message' => 'The request could not be completed.',
            ]], 400)
            ->push($this->groqResponse(['overall_feedback' => $this->validSummary()['overall_feedback']]));

        $review = $this->generateSummary();

        $this->assertSame('groq', $review['_provider_key']);
        $this->assertSame($this->validSummary()['overall_feedback'], $review['session_feedback']['overall_feedback']);
        Http::assertSentCount(4);
        $requests = Http::recorded()->map(fn (array $entry): array => $entry[0]->data())->all();
        $this->assertSame('interview_session_feedback', data_get($requests[0], 'response_format.json_schema.name'));
        $this->assertSame('interview_session_feedback_correction', data_get($requests[1], 'response_format.json_schema.name'));
        $this->assertSame('interview_session_feedback_correction', data_get($requests[2], 'response_format.json_schema.name'));
        $this->assertSame('json_object', data_get($requests[3], 'response_format.type'));
    }

    public function test_groq_does_not_retry_an_explicit_invalid_parameter_400_as_json_object(): void
    {
        $invalid = $this->validSummary();
        $invalid['overall_feedback'] = str_replace(
            'These are stated actions and an observed reaction.',
            'The response scored 92, indicating strong alignment with the question.',
            $invalid['overall_feedback']
        );
        $stillInvalid = str_replace('scored 92', 'scored 91', $invalid['overall_feedback']);

        Http::fakeSequence()
            ->push($this->groqResponse(['session_feedback' => $invalid]))
            ->push($this->groqResponse(['overall_feedback' => $stillInvalid]))
            ->push(['error' => [
                'type' => 'invalid_request_error',
                'param' => 'max_tokens',
                'message' => 'The request could not be completed.',
            ]], 400);

        try {
            $this->generateSummary();
            $this->fail('An explicit invalid parameter must not switch response modes.');
        } catch (AiFeedbackProviderFailureException $error) {
            $this->assertSame([400], $error->httpStatuses()['groq'] ?? []);
        }

        Http::assertSentCount(3);
    }

    public function test_groq_summary_accepts_an_apology_paraphrase_but_rejects_an_invented_refund(): void
    {
        $answers = [[
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => $this->savedAnswer(),
            'is_skipped' => false,
        ]];
        $method = new \ReflectionMethod(AIService::class, 'sessionFeedbackValidationErrors');
        $summary = $this->validSummary();
        $summary['strengths'] = '"I listened to an upset customer, apologized for the delivery delay" fits the question about handling a difficult customer because it shows the candidate directly listened to the upset customer and offered an apology.';

        $this->assertSame([], $method->invoke(null, $summary, $answers, true));

        $summary['strengths'] = str_replace('offered an apology', 'offered a refund', $summary['strengths']);
        $this->assertContains(
            'session_feedback.strengths contains unsupported employer, tool, or outcome claims.',
            $method->invoke(null, $summary, $answers, true)
        );
    }

    public function test_groq_summary_accepts_the_live_question_framing_but_rejects_an_invented_resolution(): void
    {
        $answers = [[
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => $this->savedAnswer(),
            'is_skipped' => false,
        ]];
        $method = new \ReflectionMethod(AIService::class, 'sessionFeedbackValidationErrors');
        $summary = $this->validSummary();
        $summary['strengths'] = '"I listened to an upset customer, apologized for the delivery delay" fits the question about handling a difficult customer because it shows the candidate listened to the upset customer and apologized, directly addressing the situation.';

        $this->assertSame([], $method->invoke(null, $summary, $answers, true));

        $summary['strengths'] = str_replace(
            'and apologized, directly addressing the situation',
            'and resolved the complaint, directly addressing the situation',
            $summary['strengths']
        );
        $this->assertContains(
            'session_feedback.strengths contains unsupported employer, tool, or outcome claims.',
            $method->invoke(null, $summary, $answers, true)
        );
    }

    public function test_summary_sentence_count_handles_exact_excerpts_with_periods_inside_quotes(): void
    {
        $answers = [[
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => $this->savedAnswer(),
            'is_skipped' => false,
        ]];
        $method = new \ReflectionMethod(AIService::class, 'sessionFeedbackValidationErrors');
        $summary = $this->validSummary();
        $summary['overall_feedback'] = 'The question asked about handling a difficult customer. "I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team." "The customer received the item the next day and thanked us for the update." The result was that the customer received the item the next day. One unreported detail is that the candidate apologized for the delivery delay. Please explain that detail in a future answer if known.';

        $this->assertNotContains(
            'session_feedback.overall_feedback must contain 5 to 10 complete sentences.',
            $method->invoke(null, $summary, $answers, true)
        );

        $summary['overall_feedback'] = 'The question asked about handling a difficult customer. "I listened to an upset customer." The answer states that the customer received the item. A future answer could explain what the order-status check showed.';
        $this->assertContains(
            'session_feedback.overall_feedback must contain 5 to 10 complete sentences.',
            $method->invoke(null, $summary, $answers, true)
        );
    }

    public function test_groq_stops_after_one_optional_prose_repair_and_keeps_verified_provider_core(): void
    {
        $question = 'How would you diagnose a slow database query?';
        $saved = 'I inspected the query plan, compared row estimates, and verified index usage before changing the query.';
        $evidence = 'I inspected the query plan, compared row estimates, and verified index usage';
        $answer = ['id' => 1, 'question' => $question, 'question_type' => 'Technical',
            'answer' => $saved, 'is_skipped' => false];
        $item = [
            'id' => 1, 'score' => 82, 'clarity_score' => 80, 'relevance_score' => 86,
            'grammar_score' => 82, 'professionalism_score' => 80,
            'star_applicable' => false, 'star_method_score' => 0,
            'evidence_quotes' => [$evidence], 'question_focus' => $question,
            'answer_alignment' => 'directly_addressed', 'missing_criteria' => [],
            'ai_feedback' => 'For "'.$question.'", you stated "'.$evidence.'", which directly supports a relevant database query approach. This helps the interviewer assess the database query diagnosis.',
            'better_sample_answer' => $evidence.'. I would keep those same diagnostic steps and connect them to the role requirement. I would add the true final result after confirming it.',
            'follow_up_question' => 'How did you resolve the database query?',
            'coaching' => [
                'keep' => 'Keep the detail "'.$evidence.'" for "'.$question.'".',
                'improve' => 'Add the final database query result or check for "'.$question.'".',
                'impact' => 'You resolved the database query.',
                'next_try' => 'Answer "'.$question.'" by linking the database query steps to the verified result.',
                'next_attempt_steps' => [
                    'Start with the database query symptom you would check first.',
                    'Use "'.$evidence.'" as support.',
                ],
                'success_check' => 'The retry links the database query diagnosis to a verified result.',
            ],
        ];
        $validAiFeedback = $item['ai_feedback'];
        $item['ai_feedback'] = 'For "'.$question.'", you stated "'.$evidence.'", which directly supports a relevant database query approach.';
        Http::fakeSequence()
            ->push($this->groqResponse(['per_question_feedback' => [$item]]))
            ->push($this->groqResponse([
                'ai_feedback' => $validAiFeedback,
                'follow_up_question' => $item['follow_up_question'],
                'coaching' => ['impact' => $item['coaching']['impact']],
            ]));

        $review = AIService::generateFeedback(
            ['target_position' => 'Database Developer', 'difficulty' => 'Medium', 'target_language' => 'en'],
            [$answer], 'groq', true, false,
            ['module' => 'feedback_smoke', 'require_provider_narratives' => true,
                'answer_only_completion' => true, 'max_attempts' => 2,
                'http_attempts' => 1, 'retry_delay_ms' => 0, 'deadline_seconds' => 60]
        );

        $this->assertSame('groq', $review['_provider_key']);
        $this->assertSame('ai_provider', data_get($review, 'per_question_feedback.0.answer_review_source'));
        $this->assertSame('verified', data_get($review, 'per_question_feedback.0.feedback_quality.status'));
        $this->assertSame($validAiFeedback, data_get($review, 'per_question_feedback.0.ai_feedback'));
        $this->assertSame(['follow_up_question', 'provider_coaching'],
            data_get($review, 'per_question_feedback.0.provider_optional_narratives_suppressed'));
        Http::assertSentCount(2);
        $firstPrompt = (string) data_get(Http::recorded()->first()[0]->data(), 'messages.1.content', '');
        $this->assertStringContainsString('For this first Groq answer review', $firstPrompt);
        $this->assertStringContainsString('explain what that quote helps the interviewer understand', $firstPrompt);
        $this->assertStringContainsString('A STAR guide is a scoring requirement', $firstPrompt);
        $correctionPrompt = (string) data_get(Http::recorded()->last()[0]->data(), 'messages.1.content', '');
        $this->assertSame(['ai_feedback'], data_get(Http::recorded()->last()[0]->data(), 'response_format.json_schema.schema.required'));
        $this->assertStringContainsString('For ai_feedback, write four short sentences', $correctionPrompt);
        $this->assertStringContainsString('Outside the exact quote, do not list or paraphrase past actions', $correctionPrompt);
        $this->assertStringContainsString("'thanked us' must never become 'thanked you'", $correctionPrompt);
    }

    public function test_groq_accepts_verified_core_on_the_first_call_when_only_optional_prose_fails(): void
    {
        $question = 'How would you diagnose a slow database query?';
        $saved = 'I inspected the query plan, compared row estimates, and verified index usage before changing the query.';
        $evidence = 'I inspected the query plan, compared row estimates, and verified index usage';
        $answer = ['id' => 1, 'question' => $question, 'question_type' => 'Technical',
            'answer' => $saved, 'is_skipped' => false];
        $item = [
            'id' => 1, 'score' => 82, 'clarity_score' => 80, 'relevance_score' => 86,
            'grammar_score' => 82, 'professionalism_score' => 80,
            'star_applicable' => false, 'star_method_score' => 0,
            'evidence_quotes' => [$evidence], 'question_focus' => $question,
            'answer_alignment' => 'directly_addressed', 'missing_criteria' => [],
            'ai_feedback' => 'For "'.$question.'", you stated "'.$evidence.'", which directly supports a relevant database query approach. This helps the interviewer assess the database query diagnosis.',
            'better_sample_answer' => $evidence.'. I would keep those same diagnostic steps and connect them to the role requirement. I would add the true final result after confirming it.',
            'follow_up_question' => 'How did you resolve the database query?',
            'coaching' => [
                'keep' => 'Keep the detail "'.$evidence.'" for "'.$question.'".',
                'improve' => 'Add the final database query result or check for "'.$question.'".',
                'impact' => 'You resolved the database query.',
                'next_try' => 'Answer "'.$question.'" by linking the database query steps to the verified result.',
                'next_attempt_steps' => [
                    'Start with the database query symptom you would check first.',
                    'Use "'.$evidence.'" as support.',
                ],
                'success_check' => 'The retry links the database query diagnosis to a verified result.',
            ],
        ];
        Http::fakeSequence()->push($this->groqResponse(['per_question_feedback' => [$item]]));

        $review = AIService::generateFeedback(
            ['target_position' => 'Database Developer', 'difficulty' => 'Medium', 'target_language' => 'en'],
            [$answer], 'groq', true, false,
            ['module' => 'feedback_smoke', 'require_provider_narratives' => true,
                'answer_only_completion' => true, 'max_attempts' => 2,
                'http_attempts' => 1, 'retry_delay_ms' => 0, 'deadline_seconds' => 60]
        );

        $this->assertSame('groq', $review['_provider_key']);
        $this->assertSame('ai_provider', data_get($review, 'per_question_feedback.0.answer_review_source'));
        $this->assertSame('verified', data_get($review, 'per_question_feedback.0.feedback_quality.status'));
        $this->assertSame($item['ai_feedback'], data_get($review, 'per_question_feedback.0.ai_feedback'));
        $this->assertSame(['follow_up_question', 'provider_coaching'],
            data_get($review, 'per_question_feedback.0.provider_optional_narratives_suppressed'));
        Http::assertSentCount(1);
    }

    public function test_groq_answer_feedback_accepts_saved_actions_and_preserves_recipients(): void
    {
        $answer = ['question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => $this->savedAnswer(), 'is_skipped' => false];
        $unsupported = new \ReflectionMethod(AIService::class, 'providerVisibleTextHasUnsupportedSpecificClaims');
        $impact = new \ReflectionMethod(AIService::class, 'feedbackExplainsImpact');
        $liveText = 'Your answer fits the question by describing a concrete difficult-customer incident and your response. "I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team." The actions you took were listened, apologized, checked, coordinated. In future responses, include what the order status check revealed, and note: what did the check of the order status involve?';
        $groundedText = 'Your answer addresses the question about handling a difficult customer. "I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team." This quote helps the interviewer understand the response to the delivery delay. In a future answer, explain what the order-status check showed if you know it.';

        $this->assertFalse($unsupported->invoke(null, $liveText, $answer));
        $this->assertTrue($unsupported->invoke(null, 'The customer received the item and thanked you.', $answer));
        $this->assertFalse($unsupported->invoke(null, $groundedText, $answer));
        $this->assertTrue($impact->invoke(null, $groundedText, $answer['answer'], $answer['question']));
    }

    public function test_groq_accepts_exact_quoted_actions_with_meta_took_but_rejects_invented_resolution(): void
    {
        $answer = ['question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => $this->savedAnswer(), 'is_skipped' => false];
        $quote = '"I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team."';
        $unsupported = new \ReflectionMethod(AIService::class, 'providerVisibleTextHasUnsupportedSpecificClaims');

        $this->assertFalse($unsupported->invoke(null, $quote.' This shows the specific actions you took during the situation.', $answer));
        $this->assertTrue($unsupported->invoke(null, 'This shows the specific actions you took during the situation.', $answer));
        $this->assertTrue($unsupported->invoke(null, $quote.' You took steps to resolve the issue.', $answer));
    }

    public function test_groq_accepts_a_missing_reason_for_stated_actions_without_accepting_an_invented_resolution(): void
    {
        $answer = ['question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => $this->savedAnswer(), 'is_skipped' => false];
        $unsupported = new \ReflectionMethod(AIService::class, 'providerVisibleTextHasUnsupportedSpecificClaims');
        $liveText = 'Your answer directly addresses the question by describing how you handled a difficult customer. You say, "I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team." This shows the actions you took, but the answer does not explain why you chose those actions, so adding that reasoning would improve the response.';

        $this->assertFalse($unsupported->invoke(null, $liveText, $answer));
        $this->assertTrue($unsupported->invoke(null,
            'This shows the actions you took, but the answer does not explain why you resolved the issue.', $answer));
        $this->assertTrue($unsupported->invoke(null,
            'This shows the actions you took, but the answer does not explain why you chose those actions to resolve the issue.', $answer));
        $this->assertTrue($unsupported->invoke(null,
            'The customer received the item and thanked you.', $answer));
    }

    private function generateSummary(?callable $rejectedObserver = null): array
    {
        return AIService::generatePreparedReviewSummary(
            ['target_position' => 'Customer Service Representative', 'difficulty' => 'Medium', 'target_language' => 'en'],
            [[
                'id' => 1,
                'question' => 'Tell me about a time you handled a difficult customer.',
                'question_type' => 'behavioral',
                'answer' => $this->savedAnswer(),
                'is_skipped' => false,
            ]],
            [[
                'id' => 1,
                '_prepared_provider_key' => 'groq',
                'evaluation_source' => 'ai_evidence_validated',
                'answer_review_source' => 'ai_provider',
                'provider_narratives_verified' => true,
                'feedback_quality' => [
                    'status' => 'verified', 'checks_passed' => 10, 'checks_total' => 10,
                    'completeness_percent' => 100, 'reliability_percent' => 90,
                ],
                'score' => 92,
                'clarity_score' => 92,
                'relevance_score' => 92,
                'grammar_score' => 92,
                'professionalism_score' => 92,
                'star_applicable' => true,
                'star_method_score' => 75,
                'answer_alignment' => 'directly_addressed',
                'evidence_quotes' => ['I listened to an upset customer'],
                'missing_criteria' => [],
                'ai_feedback' => 'The answer names listening, apologizing, checking the order status, and coordinating with the delivery team.',
            ]],
            30,
            rejectedResponseObserver: $rejectedObserver,
            onlyProvider: 'groq'
        );
    }

    private function savedAnswer(): string
    {
        return 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.';
    }

    private function validSummary(): array
    {
        return [
            'overall_summary' => 'The saved answer describes listening to an upset customer, apologizing for the delivery delay, checking the order status, and coordinating with the delivery team. It states that the customer received the item the next day and thanked us for the update.',
            'strengths' => 'The answer gives a specific sequence, including "I listened to an upset customer, apologized for the delivery delay, checked the order status". These actions directly address the difficult-customer question.',
            'weaknesses' => 'The answer does not say what the order-status check showed or what coordination with the delivery team involved.',
            'improvement_suggestions' => 'Keep the saved sequence of listening, apologizing, checking, and coordinating. If known, add what the order-status check showed.',
            'overall_feedback' => 'The saved answer describes listening to an upset customer and apologizing for the delivery delay. It says the candidate checked the order status and coordinated with the delivery team. The customer received the item the next day and thanked us for the update. These are stated actions and an observed reaction. The answer does not say what the order-status check showed. A future answer could add that finding if the candidate knows it.',
        ];
    }

    private function groqResponse(array $payload): array
    {
        return ['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['content' => json_encode($payload)],
        ]]];
    }
}
