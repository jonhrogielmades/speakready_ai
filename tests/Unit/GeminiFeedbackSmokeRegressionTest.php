<?php

namespace Tests\Unit;

use App\Services\AIService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiFeedbackSmokeRegressionTest extends TestCase
{
    private array $originalEnvironment = [];

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $key => $value) {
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

    private function savedAnswers(): array
    {
        return [[
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'behavioral',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'is_skipped' => false,
            'expected_guide' => 'Explain the situation, your action, and result.',
            'mapped_skills' => ['customer service', 'communication'],
        ]];
    }

    private function correctedGeminiSummary(): array
    {
        return [
            'overall_summary' => 'The candidate described how they listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. They stated that the customer received the item the next day and thanked us for the update.',
            'strengths' => "Your response addresses the question of handling a difficult customer when you note that 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team.' This excerpt fits the interview question by directly detailing your actions when dealing with the upset customer.",
            'weaknesses' => 'The saved answer did not state what details the delivery team provided about the delivery delay. This omission presents an evidence limit regarding the specific information exchanged during the coordination.',
            'improvement_suggestions' => 'In your next answer, explain what details the delivery team provided about the delivery delay if you know it. Consider whether you asked the team for specific timing updates during the coordination.',
            'overall_feedback' => 'This interview evaluated your ability to handle a difficult customer through a behavioral question. You described listening to an upset customer, apologizing for the delivery delay, checking the order status, and coordinating with our delivery team. The customer received the item the next day and thanked us for the update, which serves as an observed reaction. Whether any follow-up occurred after the customer thanked us remains unspecified in your response. For future practice, you might want to specify what details the delivery team provided about the delivery delay. Including such details in conditional practice can help clarify operational communications without implying unstated achievements. Maintaining exact alignment with your reported actions ensures accurate reflection of your customer service experience.',
        ];
    }

    public function test_gemini_smoke_summary_accepts_prompt_framing_and_saved_answer_facts(): void
    {
        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable(
            $this->correctedGeminiSummary(),
            $this->savedAnswers(),
            true
        ));
    }

    public function test_gemini_smoke_summary_still_rejects_an_invented_outcome(): void
    {
        $summary = $this->correctedGeminiSummary();
        $summary['overall_feedback'] .= ' The candidate earned a promotion at Google.';

        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable(
            $summary,
            $this->savedAnswers(),
            true
        ));
    }

    public function test_gemini_answer_feedback_keeps_the_boundary_after_an_exact_quote(): void
    {
        $answer = $this->savedAnswers()[0];
        $validator = new \ReflectionMethod(AIService::class, 'providerVisibleTextHasUnsupportedSpecificClaims');
        $feedback = "Your answer directly addresses the question about handling a difficult customer. You noted that 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team.' This highlights your initial communication actions. Consider whether you shared a specific follow-up message with the customer.";

        $this->assertFalse($validator->invoke(null, $feedback, $answer));

        $invented = $feedback.' You earned a promotion for this customer interaction.';
        $this->assertTrue($validator->invoke(null, $invented, $answer));
    }

    public function test_an_apology_to_a_supervisor_does_not_support_an_apology_to_the_customer(): void
    {
        $answers = [[
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => 'The customer was upset about the delay. I apologized to my supervisor for forgetting to notify them. I checked the order status.',
        ]];
        $validator = new \ReflectionMethod(AIService::class, 'sessionFeedbackHasUnsupportedSpecificClaims');

        $this->assertTrue($validator->invoke(
            null,
            'The candidate offered an apology to the customer.',
            $answers
        ));
        $this->assertFalse($validator->invoke(
            null,
            'The candidate offered an apology to the supervisor.',
            $answers
        ));
    }

    public function test_an_unstated_resolution_can_be_named_as_an_evidence_limit(): void
    {
        $validator = new \ReflectionMethod(AIService::class, 'sessionFeedbackHasUnsupportedSpecificClaims');
        $answers = $this->savedAnswers();

        $this->assertFalse($validator->invoke(null, 'No resolution was stated in the saved answer.', $answers));
        $this->assertFalse($validator->invoke(null, 'The answer leaves the resolution unclear.', $answers));
        $this->assertTrue($validator->invoke(null, 'The candidate reached a resolution.', $answers));
    }

    public function test_gemini_retries_a_transient_503_during_summary_correction(): void
    {
        foreach ([
            'GEMINI_API_KEY' => 'gemini_test_token',
            'GEMINI_API_URL' => 'https://generativelanguage.googleapis.com/v1beta',
            'GEMINI_MODEL' => 'gemini-test',
            'AI_LIVE_TESTS' => 'false',
        ] as $key => $value) {
            $this->originalEnvironment[$key] = getenv($key);
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        Http::preventStrayRequests();
        $summary = $this->correctedGeminiSummary();
        $initial = $summary;
        $initial['strengths'] = 'The candidate resolved the issue.';
        $response = static fn (array $body): array => [
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => json_encode($body)]]],
            ]],
        ];
        Http::fakeSequence()
            ->push($response(['session_feedback' => $initial]))
            ->push(['error' => ['message' => 'Temporary provider outage']], 503, ['Retry-After' => '0'])
            ->push($response(['strengths' => $summary['strengths']]));

        $prepared = [
            'id' => 1,
            '_prepared_provider_key' => 'gemini',
            'evaluation_source' => 'ai_evidence_validated',
            'answer_review_source' => 'ai_provider',
            'provider_narratives_verified' => true,
            'feedback_quality' => [
                'status' => 'verified',
                'completeness_percent' => 100,
                'checks_passed' => 10,
                'checks_total' => 10,
            ],
            'score' => 88,
            'clarity_score' => 88,
            'relevance_score' => 90,
            'grammar_score' => 88,
            'professionalism_score' => 88,
            'star_applicable' => true,
            'star_method_score' => 100,
            'evidence_quotes' => ['I listened to an upset customer'],
            'question_focus' => $this->savedAnswers()[0]['question'],
            'answer_alignment' => 'directly_addressed',
            'missing_criteria' => [],
            'better_sample_answer' => '',
        ];

        $review = AIService::generatePreparedReviewSummary(
            ['target_position' => 'Customer Service Representative', 'difficulty' => 'Medium'],
            $this->savedAnswers(),
            [$prepared],
            30,
            onlyProvider: 'gemini'
        );

        $this->assertSame('gemini', $review['_provider_key']);
        $this->assertSame($summary['strengths'], $review['session_feedback']['strengths']);
        Http::assertSentCount(3);
        $requests = collect(Http::recorded())->map(fn (array $entry) => $entry[0]);
        $this->assertTrue($requests->every(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com')));
        $this->assertStringContainsString(
            'Correct only these rejected session summary fields: strengths',
            (string) data_get($requests[1]->data(), 'contents.0.parts.0.text', '')
        );
    }

    public function test_latest_gemini_initial_summary_accepts_exact_quote_and_question_framing(): void
    {
        $summary = $this->correctedGeminiSummary();
        $summary['strengths'] = 'The candidate directly addressed the customer support question by stating, "I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team." This excerpt fits the interview question about a difficult customer because it details the initial actions taken.';
        $summary['overall_feedback'] = 'This single saved response provides direct insight into how the candidate handled a difficult customer service scenario. The candidate explicitly stated that they listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. Furthermore, the response noted that the customer received the item the next day and thanked us for the update. Because the session contains only a single saved answer, there is a clear evidence limit regarding broader customer support capabilities. In future responses, the candidate should continue to provide specific actions while ensuring complete operational details are included. Therefore, a practical next focus is practicing responses that cover additional support interactions to build a more comprehensive profile.';

        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($summary, $this->savedAnswers(), true));

        $summary['overall_feedback'] .= ' The candidate explicitly stated that they earned a promotion.';
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($summary, $this->savedAnswers(), true));
    }

    public function test_latest_gemini_corrected_overall_feedback_accepts_stated_facts_and_follow_up_limit(): void
    {
        $summary = $this->correctedGeminiSummary();
        $summary['overall_feedback'] = 'The response addresses the question regarding a difficult customer by describing specific steps taken during the interaction. The candidate states that "I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team." It remains to be seen whether any follow-up occurred. The saved answer notes that the customer received the item the next day. Furthermore, the customer thanked us for the update. Future practice might incorporate additional details regarding the communication process.';

        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($summary, $this->savedAnswers(), true));

        $summary['overall_feedback'] .= ' The candidate earned a promotion from this customer interaction.';
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($summary, $this->savedAnswers(), true));
    }

    public function test_gemini_weakness_separates_saved_answer_evidence_limit_from_stated_coordination(): void
    {
        $summary = $this->correctedGeminiSummary();
        $summary['weaknesses'] = 'While the candidate noted that they coordinated with our delivery team, the saved answer did not state the specific communication details used during that coordination. This represents a minor evidence limit regarding internal processes.';

        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($summary, $this->savedAnswers(), true));

        $validator = new \ReflectionMethod(AIService::class, 'sessionFeedbackHasUnsupportedSpecificClaims');
        $this->assertTrue($validator->invoke(
            null,
            'While the candidate noted that they coordinated with our delivery team, the saved answer did not state what else occurred, and the candidate earned a promotion.',
            $this->savedAnswers()
        ));
    }
}
