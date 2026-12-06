<?php

namespace Tests\Unit;

use App\Services\AIService;
use Tests\TestCase;

class OverallFeedbackValidationTest extends TestCase
{
    private function answers(): array
    {
        return [
            [
                'question' => 'How did you diagnose the slow query?',
                'answer' => 'I inspected the query plan and compared row estimates before changing the index.',
                'is_skipped' => false,
            ],
            [
                'question' => 'How did you investigate the production incident?',
                'answer' => 'I reviewed deployment logs during the production incident and checked the service status.',
                'is_skipped' => false,
            ],
        ];
    }

    private function feedback(): array
    {
        return [
            'overall_summary' => 'The saved answers describe query plan checks and reviewing incident logs. The next focus is to explain what those checks showed.',
            'strengths' => 'The query plan answer describes comparing row estimates, while the incident answer describes reviewing deployment logs.',
            'weaknesses' => 'The saved answers do not state what the row estimates or deployment logs showed.',
            'improvement_suggestions' => 'In the next answer, explain what the query plan or deployment logs showed if known.',
            'overall_feedback' => 'The saved answers describe inspecting the query plan and reviewing deployment logs. The candidate compared row estimates before changing the index and checked service status during a production incident. These stated steps provide concrete diagnostic details across the interview. The answers do not say what the row estimates or deployment logs showed. That limit leaves the final findings unclear. In the next interview, the candidate could explain any true finding from those checks.',
        ];
    }

    public function test_overall_feedback_requires_five_to_ten_complete_grounded_sentences(): void
    {
        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($this->feedback(), $this->answers(), true));

        $short = $this->feedback();
        $short['overall_feedback'] = 'The query plan answer describes row estimates. The incident answer describes deployment logs. Both answers give diagnostic steps. The final findings are not stated.';
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($short, $this->answers(), true));

        $long = $this->feedback();
        $long['overall_feedback'] .= ' The query plan is named. The row estimates are named. The index is named. The deployment logs are named. The production incident is named.';
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($long, $this->answers(), true));

        $invented = $this->feedback();
        $invented['overall_feedback'] .= ' The candidate earned a promotion at Google.';
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($invented, $this->answers(), true));

        $oneAnswerOnly = $this->feedback();
        $oneAnswerOnly['overall_feedback'] = 'The query plan answer describes inspecting the query plan. The candidate compared row estimates before changing the index. These are concrete query checks. The saved answer does not state what the row estimates showed. The next answer could add that finding if known.';
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($oneAnswerOnly, $this->answers(), true));

        $listed = $this->feedback();
        $listed['overall_feedback'] = 'First answer: the query plan and row estimates were named. Second answer: deployment logs and service status were named. The query plan was inspected. The deployment logs were reviewed. The next answer could explain what those checks showed.';
        $errors = (new \ReflectionMethod(AIService::class, 'sessionFeedbackValidationErrors'))
            ->invoke(null, $listed, $this->answers(), true);
        $this->assertContains('session_feedback.overall_feedback must be one paragraph, not an answer list.', $errors);
    }

    public function test_older_four_field_protocol_remains_usable_for_games_only(): void
    {
        $legacy = $this->feedback();
        unset($legacy['overall_feedback']);

        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($legacy, $this->answers()));
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($legacy, $this->answers(), true));
    }

    public function test_one_answer_evidence_limit_does_not_mask_an_invented_outcome(): void
    {
        $answers = [[
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
        ]];
        $overall = 'The answer directly addressed a difficult-customer question with specific actions: listening, apologizing, checking the order status, and coordinating with the delivery team. It stated that the customer received the item the next day and thanked us for the update. This provides evidence of a clear customer interaction and a reported customer reaction. The answer did not explain what made the customer difficult beyond the delivery delay. Since only one saved answer is available, broader conclusions about the candidate’s customer-support approach are limited. In a future example, clarify whether any other circumstances made the interaction difficult, if known.';
        $feedback = [
            'overall_summary' => 'The saved answer describes listening to an upset customer, apologizing for the delivery delay, checking the order status, and coordinating with the delivery team. The customer received the item the next day and thanked us for the update.',
            'strengths' => 'The answer describes "I listened to an upset customer, apologized for the delivery delay", which directly addresses the difficult-customer question.',
            'weaknesses' => 'The saved answer does not say what the order-status check showed.',
            'improvement_suggestions' => 'In the next answer, explain whether the order-status check showed any useful detail if known.',
            'overall_feedback' => $overall,
        ];

        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($feedback, $answers, true));

        $correction = 'The answer gives a specific example of handling a difficult customer. It states that the candidate listened to an upset customer and apologized for the delivery delay. The candidate also checked the order status and coordinated with the delivery team. The customer received the item the next day, and the customer thanked us for the update. If remembered, specifying what the update included could make the account more detailed.';
        $feedback['overall_feedback'] = $correction;
        $this->assertTrue(AIService::visibleSessionFeedbackIsProviderUsable($feedback, $answers, true));

        $firstDraft = 'Your answer directly addressed the difficult-customer question with specific actions: you listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with your delivery team. You also stated that the customer received the item the next day and thanked you for the update. This provides a clear account of the situation and the reported outcome without establishing that one caused the other. The saved record contains only one answer, so it does not show whether these actions reflect a repeated pattern across customer interactions. The main evidence gap is what the update to the customer contained. For a future answer, clarify whether you remember the specific update you gave, if you know it.';
        $feedback['overall_feedback'] = $firstDraft;
        $errors = (new \ReflectionMethod(AIService::class, 'sessionFeedbackValidationErrors'))
            ->invoke(null, $feedback, $answers, true);
        $this->assertNotContains('session_feedback.overall_feedback must be one paragraph, not an answer list.', $errors);
        $this->assertContains('session_feedback.overall_feedback contains unsupported employer, tool, or outcome claims.', $errors);

        $feedback['overall_feedback'] = str_replace(
            'approach are limited.',
            'approach are limited, but the candidate earned a promotion.',
            $overall
        );
        $this->assertFalse(AIService::visibleSessionFeedbackIsProviderUsable($feedback, $answers, true));
    }
}
