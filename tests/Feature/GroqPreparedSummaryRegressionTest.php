<?php

namespace Tests\Feature;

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
                && str_contains($prompt, '"candidate_answer":"'.$this->savedAnswer().'"')
                && ! str_contains($prompt, '"score":92');
        });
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
        $this->assertSame(
            ['overall_feedback'],
            data_get($corrections->last()[0]->data(), 'response_format.json_schema.schema.required')
        );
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
