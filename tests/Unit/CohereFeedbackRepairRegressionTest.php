<?php

namespace Tests\Unit;

use App\Exceptions\AiFeedbackProviderFailureException;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CohereFeedbackRepairRegressionTest extends TestCase
{
    use RefreshDatabase;

    private array $originalEnvValues = [];

    protected function tearDown(): void
    {
        foreach ($this->originalEnvValues as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function test_cohere_rewrites_the_whole_coaching_object_after_a_broad_coaching_rejection(): void
    {
        $method = new \ReflectionMethod(AIService::class, 'answerOnlyRepairableFields');
        $fields = $method->invoke(null, [
            'Feedback ID 1 has an invalid better_sample_answer.',
            'Feedback ID 1 has invalid visible coaching text.',
            "Feedback ID 1 coaching.keep asserts an action or outcome not stated in the answer; use the candidate's exact verbs.",
        ], [
            'coaching' => [
                'keep' => 'The customer was satisfied.',
                'next_try' => 'Explain how you prioritized the order.',
            ],
        ], true);

        $this->assertContains('better_sample_answer', $fields);
        $this->assertContains('coaching', $fields);
        $this->assertNotContains('coaching.keep', $fields);
    }

    public function test_follow_up_rejects_a_prioritization_premise_but_accepts_a_grounded_check(): void
    {
        $method = new \ReflectionMethod(AIService::class, 'providerFollowUpQuestionIsValid');
        $answer = [
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
        ];

        $this->assertFalse($method->invoke(
            null,
            'What specific steps did you take to ensure the delivery team prioritized this order?',
            $answer
        ));
        $this->assertFalse($method->invoke(
            null,
            'What specific steps did you take to ensure the delivery team could fulfill the next-day delivery?',
            $answer
        ));
        $this->assertTrue($method->invoke(
            null,
            'What did the order-status check show?',
            $answer
        ));
    }

    public function test_received_item_does_not_confirm_resolution_unless_the_answer_says_so(): void
    {
        $method = new \ReflectionMethod(AIService::class, 'providerVisibleTextHasUnsupportedSpecificClaims');
        $answer = [
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
        ];
        $claim = 'The result "The customer received the item the next day" confirms resolution.';

        $this->assertTrue($method->invoke(null, $claim, $answer));

        $answer['answer'] .= ' The resolution was confirmed.';
        $this->assertFalse($method->invoke(null, $claim, $answer));
    }

    public function test_cohere_repairs_provider_feedback_when_rejected_coaching_masks_a_missing_impact(): void
    {
        foreach ([
            'COHERE_API_KEY' => 'cohere_test_token',
            'COHERE_API_URL' => 'https://api.cohere.com',
            'COHERE_MODEL' => 'command-a-plus-05-2026',
            'AI_LIVE_TESTS' => 'false',
        ] as $key => $value) {
            $this->setEnvValue($key, $value);
        }

        $answer = [
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'behavioral',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'is_skipped' => false,
            'expected_guide' => 'Explain the situation, your action, and result.',
            'mapped_skills' => ['customer service', 'communication'],
        ];
        $unsupportedFeedback = 'I listened to an upset customer ("I listened to an upset customer"). This helped the customer feel heard and understood. To further improve, you could provide more specific details about the customer\'s issue and how you addressed it.';
        $groundedFeedback = 'You directly answered the difficult-customer question with "I listened to an upset customer". The saved order-status check helps the interviewer understand your response to the delivery delay. In your next answer, explain what the order-status check showed, if you know it.';
        $coaching = [
            'keep' => 'Keep the detail about listening to an upset customer.',
            'improve' => 'Explain what the order-status check showed, if you know it.',
            'impact' => 'The customer was satisfied with the resolution.',
            'next_try' => 'In your next answer, explain what the order-status check showed, if you know it.',
            'next_attempt_steps' => [
                'Describe the delivery delay briefly.',
                'Explain what the order-status check showed, if you know it.',
            ],
            'success_check' => 'If you know it, confirm the customer\'s satisfaction and ensure the issue is completely resolved.',
        ];
        $rejected = ['per_question_feedback' => [[
            'id' => 1,
            'score' => 88,
            'clarity_score' => 88,
            'relevance_score' => 90,
            'grammar_score' => 88,
            'professionalism_score' => 88,
            'star_applicable' => true,
            'star_method_score' => 100,
            'evidence_quotes' => ['I listened to an upset customer'],
            'question_focus' => $answer['question'],
            'answer_alignment' => 'directly_addressed',
            'missing_criteria' => [],
            'insufficient_data' => false,
            'confidence_level' => 'medium',
            'ai_feedback' => $unsupportedFeedback,
            'better_sample_answer' => 'I listened to an upset customer, apologized for the delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'follow_up_question' => 'What specific steps did you take to coordinate with the delivery team?',
            'coaching' => $coaching,
        ]]];
        $validation = new \ReflectionMethod(AIService::class, 'feedbackResponseValidationErrors');
        $errors = $validation->invoke(null, $rejected, [$answer], false, true, false);
        $this->assertContains('Feedback ID 1 ai_feedback lacks a supported interviewer-impact explanation.', $errors);
        $this->assertContains('Feedback ID 1 contains unsupported employer, tool, or outcome claims.', $errors);

        $calls = 0;
        Http::fake(function () use (&$calls, $rejected, $unsupportedFeedback, $groundedFeedback, $coaching) {
            $calls++;
            $payload = match (true) {
                $calls === 1 => $rejected,
                $calls <= 3 => ['ai_feedback' => $unsupportedFeedback, 'coaching' => $coaching],
                default => ['ai_feedback' => $groundedFeedback],
            };

            return Http::response([
                'finish_reason' => 'COMPLETE',
                'message' => ['content' => [[
                    'type' => 'text',
                    'text' => json_encode($payload),
                ]]],
            ]);
        });

        $feedback = AIService::generateFeedback(
            ['target_position' => 'Customer Service Representative', 'difficulty' => 'Medium'],
            [$answer],
            'cohere',
            true,
            false,
            [
                'module' => 'feedback_smoke',
                'require_provider_narratives' => true,
                'answer_only_completion' => true,
                'allow_provider_completion' => false,
                'max_attempts' => 2,
                'http_attempts' => 1,
                'timeout_seconds' => 5,
                'deadline_seconds' => 30,
                'retry_delay_ms' => 0,
            ]
        );

        $this->assertSame('cohere', $feedback['_provider_key']);
        $this->assertSame($groundedFeedback, data_get($feedback, 'per_question_feedback.0.ai_feedback'));
        $this->assertSame('ai_provider', data_get($feedback, 'per_question_feedback.0.answer_review_source'));
        $this->assertSame('ai_provider', data_get($feedback, 'per_question_feedback.0.better_sample_answer_source'));
        $this->assertSame(['provider_coaching'], data_get($feedback, 'per_question_feedback.0.provider_optional_narratives_suppressed'));
        $this->assertSame([], data_get($feedback, 'per_question_feedback.0.provider_coaching'));
        $this->assertSame('verified', data_get($feedback, 'per_question_feedback.0.feedback_quality.status'));
        $this->assertSame(100, data_get($feedback, 'per_question_feedback.0.feedback_quality.completeness_percent'));
        $requests = collect(Http::recorded())->map(fn (array $entry) => $entry[0]->data())->values();
        $this->assertCount(4, $requests);
        $this->assertSame(['ai_feedback'], data_get($requests[3], 'response_format.schema.required'));
        $this->assertStringContainsString('how one stated action or result affects what the interviewer can understand', data_get($requests[3], 'messages.1.content'));
    }

    public function test_cohere_answer_repair_request_uses_the_saved_answer_and_requests_all_coaching_fields(): void
    {
        foreach ([
            'COHERE_API_KEY' => 'cohere_test_token',
            'COHERE_API_URL' => 'https://api.cohere.com',
            'COHERE_MODEL' => 'command-a-plus-05-2026',
            'AI_LIVE_TESTS' => 'false',
        ] as $key => $value) {
            $this->setEnvValue($key, $value);
        }

        $answer = [
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'behavioral',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'is_skipped' => false,
            'expected_guide' => 'Explain the situation, your action, and result.',
            'mapped_skills' => ['customer service', 'communication'],
        ];
        $rejected = [
            'per_question_feedback' => [[
                'id' => 1,
                'score' => 88,
                'clarity_score' => 88,
                'relevance_score' => 90,
                'grammar_score' => 88,
                'professionalism_score' => 88,
                'star_applicable' => true,
                'star_method_score' => 100,
                'evidence_quotes' => ['I listened to an upset customer'],
                'question_focus' => $answer['question'],
                'answer_alignment' => 'directly_addressed',
                'missing_criteria' => [],
                'insufficient_data' => false,
                'confidence_level' => 'medium',
                'ai_feedback' => 'You resolved the customer complaint and ensured satisfaction.',
                'better_sample_answer' => 'I found that a stock shortage caused the delay. I contacted the warehouse to expedite shipment.',
                'follow_up_question' => 'What did the order-status check show?',
                'coaching' => [
                    'keep' => 'You resolved the customer complaint.',
                    'improve' => 'Explain how you expedited the shipment.',
                    'impact' => 'The customer was satisfied by the resolution.',
                    'next_try' => 'Explain how you prioritized the order.',
                    'next_attempt_steps' => [
                        'Describe the stock shortage.',
                        'Explain how the warehouse expedited shipment.',
                    ],
                    'success_check' => 'The next answer proves the customer was satisfied.',
                ],
            ]],
        ];
        $calls = 0;
        Http::fake(function () use (&$calls, $rejected) {
            $calls++;

            return Http::response([
                'finish_reason' => 'COMPLETE',
                'message' => ['content' => [[
                    'type' => 'text',
                    'text' => json_encode($calls === 1 ? $rejected : []),
                ]]],
            ]);
        });

        try {
            AIService::generateFeedback(
                ['target_position' => 'Customer Service Representative', 'difficulty' => 'Medium'],
                [$answer],
                'cohere',
                true,
                false,
                [
                    'require_provider_narratives' => true,
                    'answer_only_completion' => true,
                    'allow_provider_completion' => false,
                    'max_attempts' => 2,
                    'http_attempts' => 1,
                    'timeout_seconds' => 5,
                    'deadline_seconds' => 20,
                    'retry_delay_ms' => 0,
                ]
            );
            $this->fail('The deliberately empty repair response must be rejected.');
        } catch (AiFeedbackProviderFailureException) {
            // Capture the repair request while keeping provider validation strict.
        }

        $requests = collect(Http::recorded())->map(fn (array $entry) => $entry[0])->values();
        $this->assertCount(3, $requests);
        $repair = $requests[1]->data();
        $prompt = data_get($repair, 'messages.1.content');
        $this->assertIsString($prompt);
        $this->assertStringContainsString('Correct only these rejected fields', $prompt);
        $this->assertStringContainsString($answer['answer'], $prompt);
        $this->assertStringContainsString('copy those sentences verbatim into better_sample_answer', $prompt);
        $this->assertStringContainsString('For every coaching field', $prompt);
        $this->assertSame(
            ['keep', 'improve', 'impact', 'next_try', 'next_attempt_steps', 'success_check'],
            array_keys(data_get($repair, 'response_format.schema.properties.coaching.properties', []))
        );
    }

    public function test_cohere_accepts_a_grounded_third_ai_feedback_correction(): void
    {
        foreach ([
            'COHERE_API_KEY' => 'cohere_test_token',
            'COHERE_API_URL' => 'https://api.cohere.com',
            'COHERE_MODEL' => 'command-a-plus-05-2026',
            'AI_LIVE_TESTS' => 'false',
        ] as $key => $value) {
            $this->setEnvValue($key, $value);
        }

        $answer = [
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'behavioral',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'is_skipped' => false,
            'expected_guide' => 'Explain the situation, your action, and result.',
            'mapped_skills' => ['customer service', 'communication'],
        ];
        $quote = 'I listened to an upset customer';
        $grounded = 'You directly answered the difficult-customer question with "'.$quote.'". The answer also states that you checked the order status, coordinated with our delivery team, and the customer received the item the next day and thanked us for the update. In your next answer, explain what the order-status check showed, if you know it.';
        $unsupported = 'You offered a solution for the delivery delay and resolved the complaint.';
        $first = [
            'per_question_feedback' => [[
                'id' => 1,
                'score' => 88,
                'clarity_score' => 88,
                'relevance_score' => 90,
                'grammar_score' => 88,
                'professionalism_score' => 88,
                'star_applicable' => true,
                'star_method_score' => 100,
                'evidence_quotes' => [$quote],
                'question_focus' => $answer['question'],
                'answer_alignment' => 'directly_addressed',
                'missing_criteria' => [],
                'insufficient_data' => false,
                'confidence_level' => 'medium',
                'ai_feedback' => $unsupported,
                'better_sample_answer' => $answer['answer'],
                'follow_up_question' => 'What did the order-status check show?',
                'coaching' => [
                    'keep' => 'Keep "I listened to an upset customer" in the answer.',
                    'improve' => 'Explain what the order-status check showed, if you know it.',
                    'impact' => 'That detail would help an interviewer understand the order-status check.',
                    'next_try' => 'In your next answer, explain what the order-status check showed, if you know it.',
                    'next_attempt_steps' => [
                        'Describe the delivery delay briefly.',
                        'Explain what the order-status check showed, if you know it.',
                    ],
                    'success_check' => 'The next answer explains what the order-status check showed, if you know it.',
                ],
            ]],
        ];
        $calls = 0;
        Http::fake(function () use (&$calls, $first, $unsupported, $grounded) {
            $calls++;
            $payload = match ($calls) {
                1 => $first,
                2 => ['ai_feedback' => $unsupported],
                default => ['ai_feedback' => $grounded],
            };

            return Http::response([
                'finish_reason' => 'COMPLETE',
                'message' => ['content' => [[
                    'type' => 'text',
                    'text' => json_encode($payload),
                ]]],
            ]);
        });

        $feedback = AIService::generateFeedback(
            ['target_position' => 'Customer Service Representative', 'difficulty' => 'Medium'],
            [$answer],
            'cohere',
            true,
            false,
            [
                'require_provider_narratives' => true,
                'answer_only_completion' => true,
                'allow_provider_completion' => false,
                'max_attempts' => 2,
                'http_attempts' => 1,
                'timeout_seconds' => 5,
                'deadline_seconds' => 20,
                'retry_delay_ms' => 0,
            ]
        );

        $this->assertSame('cohere', $feedback['_provider_key']);
        $this->assertSame($grounded, data_get($feedback, 'per_question_feedback.0.ai_feedback'));
        $this->assertSame($answer['answer'], data_get($feedback, 'per_question_feedback.0.better_sample_answer'));
        $this->assertCount(3, Http::recorded());
    }

    public function test_cohere_prepared_summary_accepts_its_third_semantic_correction(): void
    {
        foreach ([
            'COHERE_API_KEY' => 'cohere_test_token',
            'COHERE_API_URL' => 'https://api.cohere.com',
            'COHERE_MODEL' => 'command-a-plus-05-2026',
            'AI_LIVE_TESTS' => 'false',
        ] as $key => $value) {
            $this->setEnvValue($key, $value);
        }

        $answer = [
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'behavioral',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'is_skipped' => false,
            'expected_guide' => 'Explain the situation, your action, and result.',
            'mapped_skills' => ['customer service', 'communication'],
        ];
        $preparedItem = [
            'id' => 1,
            '_prepared_provider_key' => 'cohere',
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
            'question_focus' => $answer['question'],
            'answer_alignment' => 'directly_addressed',
            'missing_criteria' => [],
            'better_sample_answer' => '',
        ];
        $summary = [
            'overall_summary' => 'The candidate described how they listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. They stated that the customer received the item the next day and thanked us for the update.',
            'strengths' => "Your response addresses the question of handling a difficult customer when you note that 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team.' This excerpt fits the interview question by directly detailing your actions when dealing with the upset customer.",
            'weaknesses' => 'The saved answer did not state what details the delivery team provided about the delivery delay. This omission presents an evidence limit regarding the specific information exchanged during the coordination.',
            'improvement_suggestions' => 'In your next answer, explain what details the delivery team provided about the delivery delay if you know it. Consider whether you asked the team for specific timing updates during the coordination.',
            'overall_feedback' => 'This interview evaluated your ability to handle a difficult customer through a behavioral question. You described listening to an upset customer, apologizing for the delivery delay, checking the order status, and coordinating with our delivery team. The customer received the item the next day and thanked us for the update, which serves as an observed reaction. Whether any follow-up occurred after the customer thanked us remains unspecified in your response. For future practice, you might want to specify what details the delivery team provided about the delivery delay. Including such details in conditional practice can help clarify operational communications without implying unstated achievements. Maintaining exact alignment with your reported actions ensures accurate reflection of your customer service experience.',
        ];
        $invalidStrengths = 'The candidate engaged with the customer and resolved the issue.';
        $first = ['session_feedback' => array_replace($summary, [
            'strengths' => $invalidStrengths,
            'overall_feedback' => 'The candidate resolved the issue.',
        ])];
        $unexpectedStrengths = '"I listened to an upset customer" — This quote shows the candidate\'s response to the upset customer, which aligns with the question about handling a difficult customer.';
        $calls = 0;
        Http::fake(function () use (&$calls, $first, $summary, $unexpectedStrengths) {
            $calls++;
            $payload = match ($calls) {
                1 => $first,
                2 => [
                    'strengths' => $summary['strengths'],
                    'overall_feedback' => 'The candidate resolved the issue.',
                ],
                // A JSON-object fallback can include a field outside the narrowed schema.
                3 => [
                    'strengths' => $unexpectedStrengths,
                    'overall_feedback' => 'The candidate resolved the issue.',
                ],
                default => [
                    'strengths' => $unexpectedStrengths,
                    'overall_feedback' => $summary['overall_feedback'],
                ],
            };

            return Http::response([
                'finish_reason' => 'COMPLETE',
                'message' => ['content' => [[
                    'type' => 'text',
                    'text' => json_encode($payload),
                ]]],
            ]);
        });

        $review = AIService::generatePreparedReviewSummary(
            ['target_position' => 'Customer Service Representative', 'difficulty' => 'Medium'],
            [$answer],
            [$preparedItem],
            30,
            null,
            null,
            'feedback_smoke',
            null,
            'cohere'
        );

        $this->assertSame('cohere', $review['_provider_key']);
        $this->assertSame($summary['strengths'], data_get($review, 'session_feedback.strengths'));
        $this->assertSame($summary['overall_feedback'], data_get($review, 'session_feedback.overall_feedback'));
        $this->assertNotSame($unexpectedStrengths, data_get($review, 'session_feedback.strengths'));
        $requests = collect(Http::recorded())->map(fn (array $entry) => $entry[0]->data())->values();
        $this->assertCount(4, $requests);
        $this->assertEqualsCanonicalizing(
            ['strengths', 'overall_feedback'],
            data_get($requests[1], 'response_format.schema.required')
        );
        $this->assertSame(['overall_feedback'], data_get($requests[2], 'response_format.schema.required'));
        $this->assertSame(
            ['overall_feedback'],
            array_keys(data_get($requests[2], 'response_format.schema.properties', []))
        );
        $this->assertSame(['overall_feedback'], data_get($requests[3], 'response_format.schema.required'));
        $this->assertSame(
            ['overall_feedback'],
            array_keys(data_get($requests[3], 'response_format.schema.properties', []))
        );
        $this->assertStringContainsString(
            'Every past action or result must appear only inside an exact saved quote',
            data_get($requests[2], 'messages.1.content')
        );
        $this->assertSame(4096, data_get($requests[0], 'max_tokens'));
        $this->assertSame(3072, data_get($requests[1], 'max_tokens'));
        $this->assertSame(3072, data_get($requests[2], 'max_tokens'));
        $this->assertSame(3072, data_get($requests[3], 'max_tokens'));
        foreach ($requests as $request) {
            $this->assertSame(2048, data_get($request, 'thinking.token_budget'));
        }
    }

    public function test_overall_feedback_accepts_question_framing_but_rejects_an_invented_resolution(): void
    {
        $answer = [
            'id' => 1,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'is_skipped' => false,
        ];
        $summary = [
            'overall_summary' => 'The candidate described how they listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. They stated that the customer received the item the next day and thanked us for the update.',
            'strengths' => "Your response addresses the question of handling a difficult customer when you note that 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team.' This excerpt fits the interview question by directly detailing your actions when dealing with the upset customer.",
            'weaknesses' => 'The saved answer did not state what details the delivery team provided about the delivery delay. This omission presents an evidence limit regarding the specific information exchanged during the coordination.',
            'improvement_suggestions' => 'In your next answer, explain what details the delivery team provided about the delivery delay if you know it. Consider whether you asked the team for specific timing updates during the coordination.',
            'overall_feedback' => 'The interview question asked the candidate to describe handling a difficult customer. You described listening to an upset customer, apologizing for the delivery delay, checking the order status, and coordinating with our delivery team. The customer received the item the next day and thanked us for the update, which serves as an observed reaction. Whether any follow-up occurred after the customer thanked us remains unspecified in your response. For future practice, you might want to specify what details the delivery team provided about the delivery delay. Including such details in conditional practice can help clarify operational communications without implying unstated achievements. Maintaining exact alignment with your reported actions ensures accurate reflection of your customer service experience.',
        ];

        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($summary, [$answer], true));

        $summary['overall_feedback'] .= ' The candidate handled the difficult customer and resolved the issue.';
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($summary, [$answer], true));
    }

    public function test_cohere_strengths_accepts_quote_alignment_but_rejects_stronger_listening_claims(): void
    {
        $answer = [
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
            'expected_guide' => 'Explain the situation, your action, and result.',
        ];
        $method = new \ReflectionMethod(AIService::class, 'sessionFeedbackHasUnsupportedSpecificClaims');

        $this->assertFalse($method->invoke(
            null,
            '"I listened to an upset customer" — This quote shows the candidate\'s response to the upset customer, which aligns with the question about handling a difficult customer.',
            [$answer]
        ));
        $this->assertTrue($method->invoke(
            null,
            '"I listened to an upset customer" shows the candidate\'s initial step of attentively hearing the customer\'s concerns, which directly relates to handling a difficult customer.',
            [$answer]
        ));
    }

    private function setEnvValue(string $key, string $value): void
    {
        if (! array_key_exists($key, $this->originalEnvValues)) {
            $this->originalEnvValues[$key] = getenv($key);
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
