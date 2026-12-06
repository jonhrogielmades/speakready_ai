<?php

namespace Tests\Unit;

use App\Http\Controllers\InterviewController;
use App\Models\InterviewSession;
use App\Services\AIService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class WeightedReadinessScoringTest extends TestCase
{
    public function test_it_calculates_weighted_interview_readiness_score(): void
    {
        $score = AIService::calculateWeightedReadinessScore(
            clarityScore: 80,
            relevanceScore: 90,
            grammarScore: 85,
            professionalismScore: 75,
            starMethodScore: 70
        );

        $this->assertSame(82, $score);
    }

    public function test_it_keeps_weighted_readiness_score_between_zero_and_one_hundred(): void
    {
        $score = AIService::calculateWeightedReadinessScore(
            clarityScore: 200,
            relevanceScore: 100,
            grammarScore: 100,
            professionalismScore: 100,
            starMethodScore: 100
        );

        $this->assertSame(100, $score);
    }

    public function test_it_does_not_penalize_non_behavioral_interviews_for_star(): void
    {
        $score = AIService::calculateWeightedReadinessScore(
            clarityScore: 80,
            relevanceScore: 80,
            grammarScore: 80,
            professionalismScore: 80,
            starMethodScore: 0,
            starApplicable: false
        );

        $this->assertSame(80, $score);
    }

    public function test_separate_language_scoring_excludes_grammar_from_answer_and_session_totals(): void
    {
        $combinedScore = AIService::calculateWeightedReadinessScore(
            clarityScore: 100,
            relevanceScore: 100,
            grammarScore: 0,
            professionalismScore: 100,
            starMethodScore: 0,
            starApplicable: false,
            languageScoringEnabled: true
        );
        $separateScore = AIService::calculateWeightedReadinessScore(
            clarityScore: 100,
            relevanceScore: 100,
            grammarScore: 0,
            professionalismScore: 100,
            starMethodScore: 0,
            starApplicable: false,
            languageScoringEnabled: false
        );

        $this->assertSame(89, $combinedScore);
        $this->assertSame(100, $separateScore);

        $answer = [
            'id' => 10,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose and verify a slow database query?',
            'answer' => 'I inspect the query plan, compare row estimates with actual rows, check indexes and locks, reproduce the same workload, change one thing at a time, and verify execution time and resource use after every change.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 100, 'directly_addressed');
        $feedback['clarity_score'] = 100;
        $feedback['relevance_score'] = 100;
        $feedback['grammar_score'] = 0;
        $feedback['professionalism_score'] = 100;
        $sessionData = [
            'accommodation_profile' => [
                'separate_language_scoring' => true,
            ],
        ];

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, $sessionData]);
        $expectedSeparate = AIService::calculateWeightedReadinessScore(
            $normalized['clarity_score'],
            $normalized['relevance_score'],
            $normalized['grammar_score'],
            $normalized['professionalism_score'],
            $normalized['star_method_score'],
            $normalized['star_applicable'],
            false
        );
        $expectedCombined = AIService::calculateWeightedReadinessScore(
            $normalized['clarity_score'],
            $normalized['relevance_score'],
            $normalized['grammar_score'],
            $normalized['professionalism_score'],
            $normalized['star_method_score'],
            $normalized['star_applicable'],
            true
        );

        $this->assertFalse($normalized['score_calibration']['language_scoring_enabled']);
        $this->assertSame($expectedSeparate, $normalized['score']);
        $this->assertGreaterThan($expectedCombined, $expectedSeparate);
        $this->assertTrue($normalized['feedback_quality']['checks']['scores_bounded_and_recomputed']);

        $separateSession = $this->invokePrivate('normalizeSessionFeedback', [[], [$normalized], false, [], $sessionData]);
        $combinedSession = $this->invokePrivate('normalizeSessionFeedback', [[], [$normalized]]);

        $this->assertSame($expectedSeparate, $separateSession['overall_readiness_score']);
        $this->assertSame($expectedCombined, $combinedSession['overall_readiness_score']);
    }

    public function test_fallback_session_metadata_removes_the_language_weight_for_accommodated_sessions(): void
    {
        $session = new InterviewSession;
        $session->setRawAttributes([
            'accommodation_profile' => json_encode([
                'separate_language_scoring' => true,
            ], JSON_THROW_ON_ERROR),
        ], true);
        $controller = (new ReflectionClass(InterviewController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(InterviewController::class, 'fallbackSessionMetadata');
        $method->setAccessible(true);

        $metadata = $method->invoke(
            $controller,
            $session,
            collect(),
            [
                'clarity' => 100,
                'relevance' => 100,
                'grammar' => 0,
                'professionalism' => 100,
            ],
            0
        );

        $this->assertSame(100, $metadata['overall']);
    }

    public function test_review_feedback_removes_prompt_and_answer_text_scaffold_from_short_answer_feedback(): void
    {
        $leakedPrompt = 'Good morning! Thank you for joining me today. I would like to start by asking you to introduce yourself, including your name, where you currently reside, and a bit about your background.';
        $feedback = 'The answer was too short to check your speaking and writing, knowledge, and how ready you are for the interview. For the answer "'.$leakedPrompt.'", The answer text was "ok", but it did not give enough clear detail to show how well it answered the question. Next attempt: give a full direct answer, then add one true detail.';

        $clean = review_feedback_without_question_text($feedback, ['question_text' => 'Please introduce yourself.']);

        $this->assertStringContainsString('The answer was too short', $clean);
        $this->assertStringContainsString('The answer did not give enough clear detail', $clean);
        $this->assertStringContainsString('Next attempt: give a full direct answer', $clean);
        $this->assertStringNotContainsString($leakedPrompt, $clean);
        $this->assertStringNotContainsString('For the answer', $clean);
        $this->assertStringNotContainsString('The answer text was', $clean);
        $this->assertStringNotContainsString('question', mb_strtolower($clean));

        $promptOnly = review_feedback_without_question_text('For "'.$leakedPrompt.'", the answer needs more detail.');
        $this->assertSame('The answer needs more detail.', $promptOnly);
    }

    public function test_review_feedback_removes_prompt_reference_variants(): void
    {
        $prompt = 'Please introduce yourself, including your name, where you currently reside, and one reason you are ready for this role.';
        $cases = [
            'For the question "'.$prompt.'", the answer needs one true work-ready detail.',
            'Regarding the prompt "'.$prompt.'": the answer needs a clearer opening.',
            'In response to the interview prompt "'.$prompt.'", the answer was too short.',
            'About the response "'.$prompt.'", add one specific example.',
            'For "'.$prompt.'", the answer needs more detail.',
            'The weak link to "'.$prompt.'" is the missing role-ready detail.',
            'Answer draft based on your facts for "'.$prompt.'": add your name and location clearly.',
        ];

        foreach ($cases as $feedback) {
            $clean = review_feedback_without_question_text($feedback, ['question_text' => $prompt]);

            $this->assertStringNotContainsString($prompt, $clean);
            $this->assertStringNotContainsString('For the question', $clean);
            $this->assertStringNotContainsString('Regarding the prompt', $clean);
            $this->assertStringNotContainsString('interview prompt', mb_strtolower($clean));
            $this->assertNotSame('', $clean);
        }
    }

    public function test_review_feedback_display_text_uses_three_to_six_grounded_sentences(): void
    {
        $expanded = review_feedback_with_sentence_range(
            'Add the final customer result or lesson.',
            'improve'
        );

        $this->assertStringContainsString('Add the final customer result or lesson.', $expanded);
        $this->assertStringContainsString('Use only true details from your own experience', $expanded);
        $this->assertGreaterThanOrEqual(3, review_feedback_sentence_count($expanded));
        $this->assertLessThanOrEqual(6, review_feedback_sentence_count($expanded));
        $this->assertStringNotContainsString('[', $expanded);

        $long = 'One. Two. Three. Four. Five. Six. Seven.';
        $limited = review_feedback_with_sentence_range($long);

        $this->assertSame(6, review_feedback_sentence_count($limited));
        $this->assertStringNotContainsString('Seven', $limited);
    }

    public function test_review_better_answer_uses_provider_draft_or_answer_based_fallback(): void
    {
        $question = 'Please introduce yourself, including your name, location, and background.';
        $answer = ['answer_text' => 'I am Karyl from Cebu and I have customer service experience.'];

        $providerDraft = review_better_answer_text(
            'Better example: I would answer: I am Karyl from Cebu, and I have customer service experience. This background helps me communicate with customers clearly. I would connect that experience to the role using only details I can explain truthfully.',
            $answer,
            ['question_text' => $question]
        );

        $this->assertSame('I am Karyl from Cebu, and I have customer service experience. This background helps me communicate with customers clearly. I would connect that experience to the role using only details I can explain truthfully.', $providerDraft);

        $starQuestion = ['question_text' => 'Tell me about a time you helped a customer.'];
        $starAnswer = ['answer_text' => 'I listened to the customer, checked the account, and explained the next step clearly.'];
        $starDraft = "Situation: A customer raised a concern.\nTask: I needed to respond to the concern.\nAction: I listened to the customer, checked the account, and explained the next step clearly.\nResult: This gave the customer a clear next step.";
        $shownStarDraft = review_better_answer_text($starDraft, $starAnswer, $starQuestion);
        $this->assertStringContainsString('I listened to the customer.', $shownStarDraft);
        $this->assertStringContainsString('I checked the account.', $shownStarDraft);
        $this->assertStringContainsString('I explained the next step clearly.', $shownStarDraft);
        $this->assertStringNotContainsString('A customer raised a concern.', $shownStarDraft);
        $this->assertStringNotContainsString('This gave the customer a clear next step.', $shownStarDraft);

        $unstructuredStarDraft = review_better_answer_text('I listened to the customer and explained the next step.', $starAnswer, $starQuestion);
        $this->assertStringContainsString('I listened to the customer.', $unstructuredStarDraft);
        $this->assertStringContainsString('I checked the account.', $unstructuredStarDraft);
        $this->assertStringNotContainsString('In a customer situation', $unstructuredStarDraft);
        $this->assertStringNotContainsString('My task was', $unstructuredStarDraft);
        $this->assertStringNotContainsString('using only details I can confirm', $unstructuredStarDraft);
        $this->assertGreaterThanOrEqual(3, review_feedback_sentence_count($unstructuredStarDraft));
        $this->assertLessThanOrEqual(6, review_feedback_sentence_count($unstructuredStarDraft));
        $this->assertStringNotContainsString('Situation:', $unstructuredStarDraft);
        $this->assertStringNotContainsString('[', $unstructuredStarDraft);

        $starAnswerWithResult = ['answer_text' => 'I listened to an upset customer, checked the order status, and gave a clear update. The customer received the item the next day and thanked us for the quick update.'];
        $starDraftWithResult = review_better_answer_text('', $starAnswerWithResult, ['question_text' => 'Tell me about a time you handled a difficult customer.']);
        $this->assertStringContainsString('I listened to an upset customer', $starDraftWithResult);
        $this->assertStringContainsString('The customer received the item the next day and thanked us for the quick update.', $starDraftWithResult);
        $this->assertStringNotContainsString('add the true customer result', $starDraftWithResult);

        $singleSentenceAnswer = 'I improved improved improved the customer process and explained the action clearly.';
        $singleSentenceDraft = review_better_answer_text('', ['answer_text' => $singleSentenceAnswer], ['question_text' => 'Explain a time you helped a customer.']);
        $this->assertSame(1, substr_count($singleSentenceDraft, $singleSentenceAnswer));

        $questionOnly = review_better_answer_text($question, $answer, ['question_text' => $question]);
        $this->assertStringContainsString('Karyl from Cebu', $questionOnly);
        $this->assertStringNotContainsString($question, $questionOnly);

        $adviceOnly = review_better_answer_text('Add more details about the result.', $answer, ['question_text' => $question]);
        $this->assertStringContainsString('Karyl from Cebu', $adviceOnly);
        $this->assertStringNotContainsString('Add more details', $adviceOnly);

        $shortAnswer = review_better_answer_text('', ['answer_text' => 'ok'], ['question_text' => $question]);
        $this->assertStringContainsString('too short', $shortAnswer);
        $this->assertStringNotContainsString('[your name]', $shortAnswer);

        $behavioralAnswer = review_better_answer_text('', ['answer_text' => ''], ['question_text' => 'Tell me about a time you helped a customer.']);
        $this->assertStringContainsString('no usable answer text was saved', $behavioralAnswer);
        $this->assertStringNotContainsString('Situation:', $behavioralAnswer);
    }

    public function test_provider_advice_style_better_answer_is_replaced_with_grounded_fallback(): void
    {
        $answer = [
            'id' => 77,
            'question' => 'Tell me about a time you helped a customer.',
            'answer' => 'I listened to the customer, checked the account, and explained the next step.',
            'question_type' => 'Behavioral',
        ];
        $feedback = $this->v4FeedbackFor($answer, 86, 'directly_addressed', true, 75);
        $feedback['better_sample_answer'] = 'A stronger answer would add a clearer result.';

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertStringNotContainsString('A stronger answer would', $normalized['better_sample_answer']);
        $this->assertStringContainsString('I listened to the customer.', $normalized['better_sample_answer']);
        $this->assertStringContainsString('I checked the account.', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('In a customer situation', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('My task was', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('using only details I can confirm', $normalized['better_sample_answer']);
        $this->assertGreaterThanOrEqual(3, review_feedback_sentence_count($normalized['better_sample_answer']));
        $this->assertLessThanOrEqual(6, review_feedback_sentence_count($normalized['better_sample_answer']));
        $this->assertStringNotContainsString('Situation:', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('[', $normalized['better_sample_answer']);
    }

    public function test_ai_coach_local_behavioral_possible_answer_uses_star_labels(): void
    {
        $answer = AIService::fallbackCoachPossibleAnswer(
            ['target_position' => 'Customer Service Representative'],
            [
                'question_text' => 'Tell me about a time you helped a customer.',
                'type' => 'Behavioral',
            ]
        );

        $this->assertStringContainsString('Situation:', $answer);
        $this->assertStringContainsString('Task:', $answer);
        $this->assertStringContainsString('Action:', $answer);
        $this->assertStringContainsString('Result:', $answer);
        $this->assertStringContainsString('Customer Service Representative', $answer);
    }

    public function test_answer_review_requires_complete_star_draft_and_uses_the_shared_ai_coach_rules(): void
    {
        $answer = [
            'id' => 78,
            'question' => 'Tell me about a time you helped a customer.',
            'answer' => 'I listened to a customer, checked the account, and explained the next step clearly.',
            'question_type' => 'Behavioral',
        ];
        $this->assertTrue(\App\Services\QuestionIntentService::starApplicable([
            'question_text' => 'Explain a time you helped a customer.',
            'type' => 'Situational',
        ]));
        $draft = 'In a customer situation, I needed to understand the concern before responding. I listened to a customer, checked the account, and explained the next step clearly. This helped the customer understand the next step.';
        $missingResult = "Situation: A customer needed help.\nTask: I needed to respond to the concern.\nAction: I listened to a customer, checked the account, and explained the next step clearly.";

        $this->assertTrue($this->invokePrivate('providerBetterSampleAnswerIsValid', [$draft, $answer]));
        $this->assertFalse($this->invokePrivate('providerBetterSampleAnswerIsValid', [$missingResult, $answer]));

        $rules = $this->invokePrivate('aiCoachPossibleAnswerWritingRules', [true, true]);
        $this->assertStringContainsString('realistic possible answer', $rules);
        $this->assertStringContainsString('one natural paragraph', $rules);
        $this->assertStringContainsString('candidate_answer', $rules);
        $this->assertStringContainsString('Do not use bracketed placeholders', $rules);
        $this->assertStringContainsString('Include a Result only when candidate_answer gives one', $rules);
        $this->assertStringContainsString('Put the missing detail in coaching.improve', $rules);
        $this->assertStringContainsString('spoken draft', $rules);
        $this->assertStringContainsString('Use 2 to 6 sentences', $rules);
        $batchRules = $this->invokePrivate('aiCoachPossibleAnswerWritingRules', [null, true]);
        $this->assertStringContainsString('When the supplied star_applicable value is true, write one natural paragraph', $batchRules);

        $feedback = $this->v4FeedbackFor($answer, 80, 'directly_addressed', true, 70);
        $feedback['better_sample_answer'] = $missingResult;
        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertStringContainsString('I listened to a customer.', $normalized['better_sample_answer']);
        $this->assertStringContainsString('I checked the account.', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('In a customer situation', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('My task was', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('using only details I can confirm', $normalized['better_sample_answer']);
        $this->assertGreaterThanOrEqual(3, review_feedback_sentence_count($normalized['better_sample_answer']));
        $this->assertLessThanOrEqual(6, review_feedback_sentence_count($normalized['better_sample_answer']));
        $this->assertStringNotContainsString('Situation:', $normalized['better_sample_answer']);
        $this->assertStringNotContainsString('[', $normalized['better_sample_answer']);
    }

    public function test_provider_better_answer_rejects_invented_employer_tool_and_outcome_claims(): void
    {
        $answer = [
            'id' => 79,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a time you helped a customer.',
            'answer' => 'I listened to an upset customer, checked the order status, and explained the next step clearly.',
        ];
        $grounded = 'I listened to an upset customer and checked the order status. I explained the next step clearly. I would add only the true customer result without inventing new facts.';
        $groundedConcise = 'I listened to an upset customer and checked the order status. I explained the next step clearly.';
        $inventedConcise = 'I listened to an upset customer and checked the order status. I closed a large sale for the company.';
        $inventedEmployer = 'I listened to an upset customer and checked the order status. At Northstar Retail, I explained the next step clearly. I would add only the true customer result.';
        $inventedTool = 'I listened to an upset customer and checked the order status. I tracked the case in Salesforce before explaining the next step. I would add only the true customer result.';
        $inventedOutcome = 'I listened to an upset customer and checked the order status. The customer renewed the contract and praised my service. I would keep the next step clear.';
        $inventedScope = 'I listened to an upset customer and checked the order status. I led a team of ten engineers across three countries and became their trusted adviser.';

        $this->assertTrue($this->invokePrivate('providerBetterSampleAnswerIsValid', [$grounded, $answer]));
        $this->assertTrue($this->invokePrivate('providerBetterSampleAnswerIsValid', [$groundedConcise, $answer]));
        $this->assertFalse($this->invokePrivate('providerBetterSampleAnswerIsValid', [$inventedConcise, $answer]));
        $this->assertFalse($this->invokePrivate('providerBetterSampleAnswerIsValid', [$inventedEmployer, $answer]));
        $this->assertFalse($this->invokePrivate('providerBetterSampleAnswerIsValid', [$inventedTool, $answer]));
        $this->assertFalse($this->invokePrivate('providerBetterSampleAnswerIsValid', [$inventedOutcome, $answer]));
        $this->assertFalse($this->invokePrivate('providerBetterSampleAnswerIsValid', [$inventedScope, $answer]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            'The answer says you listened to an upset customer. You led a team of ten engineers across three countries.',
            [$answer],
        ]));

        $feedback = $this->v4FeedbackFor($answer, 86, 'directly_addressed', true, 75);
        $feedback['better_sample_answer'] = $inventedTool;
        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('local_evidence', $normalized['better_sample_answer_source']);
        $this->assertStringNotContainsString('Salesforce', $normalized['better_sample_answer']);
        $this->assertStringContainsString('I listened to an upset customer', $normalized['better_sample_answer']);
    }

    public function test_all_visible_provider_fields_reject_invented_employer_tool_and_outcome_claims(): void
    {
        $answer = [
            'id' => 80,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'expected_guide' => 'Explain query plan inspection, row estimates, indexes, locks, and verification.',
            'answer' => 'I inspect the query plan, compare row estimates, check indexes and locks, and verify the same workload after each change.',
        ];
        $item = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $response = [
            'per_question_feedback' => [$item],
            'session_feedback' => $this->sessionFeedback(88, 0, [$answer]),
        ];
        $this->assertTrue($this->invokePrivate('feedbackResponseIsComplete', [$response, [$answer]]));

        $invalidFeedback = $response;
        $invalidFeedback['per_question_feedback'][0]['ai_feedback'] .= ' At Google, the candidate used AWS and renewed the contract.';
        $feedbackErrors = $this->invokePrivate('feedbackResponseValidationErrors', [$invalidFeedback, [$answer]]);
        $this->assertContains(
            'Feedback ID 80 contains unsupported employer, tool, or outcome claims.',
            $feedbackErrors
        );

        $invalidFollowUp = $response;
        $invalidFollowUp['per_question_feedback'][0]['follow_up_question'] = 'What result followed after you used AWS at Google and renewed the contract?';
        $followUpErrors = $this->invokePrivate('feedbackResponseValidationErrors', [$invalidFollowUp, [$answer]]);
        $this->assertContains('Feedback ID 80 has an invalid follow_up_question.', $followUpErrors);

        $invalidCoaching = $response;
        $invalidCoaching['per_question_feedback'][0]['coaching']['keep'] .= ' At Google, AWS renewed the contract.';
        $coachingErrors = $this->invokePrivate('feedbackResponseValidationErrors', [$invalidCoaching, [$answer]]);
        $this->assertContains('Feedback ID 80 has invalid visible coaching text.', $coachingErrors);

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [
            $invalidFeedback['per_question_feedback'][0],
            $answer,
            [],
        ]);
        $this->assertStringNotContainsString('Google', $normalized['ai_feedback']);
        $this->assertStringNotContainsString('AWS', $normalized['ai_feedback']);
        $this->assertStringNotContainsString('renewed the contract', $normalized['ai_feedback']);
    }

    public function test_hypothetical_follow_up_question_is_not_mistaken_for_a_past_claim(): void
    {
        $answer = [
            'id' => 8001,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare estimated and actual rows, and check indexes before changing one issue at a time.',
        ];

        $this->assertTrue($this->invokePrivate('providerFollowUpQuestionIsValid', [
            'Can you name one bottleneck you would investigate first and how you would measure improvement after fixing it?',
            $answer,
        ]));
        $this->assertFalse($this->invokePrivate('providerFollowUpQuestionIsValid', [
            'How would you explain the 50% speedup you achieved at Google after using AWS?',
            $answer,
        ]));
        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'List each diagnostic step you will perform.',
            $answer,
        ]));
        $this->assertTrue($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'Describe the exact performance gain you measured after fixing the issue.',
            $answer,
        ]));
    }

    public function test_provider_meta_feedback_can_name_the_question_focus_without_claiming_new_experience(): void
    {
        $answer = [
            'id' => 8002,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'Behavioral',
            'answer' => 'I listened to an upset customer, checked the order status, and coordinated with our delivery team. The customer received the item the next day.',
        ];

        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'You clearly described how you handled a difficult customer by saying, "I listened to an upset customer."',
            $answer,
        ]));
        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'You directly addressed the question about handling a difficult customer. Your quote "listened to an upset customer" highlights your initial action. This helps the interviewer understand your exact response.',
            $answer,
        ]));
        $this->assertTrue($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'You directly addressed the question about handling a difficult customer and resolved the issue.',
            $answer,
        ]));
        $this->assertFalse($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            'You provided a strong answer that clearly addressed the question about handling a difficult customer.',
            [$answer],
        ]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackReferencesAnswers', [
            'Focus on elaborating your role in the coordination process.',
            [$answer],
            1,
        ]));
        $this->assertTrue($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'You handled ten customers and earned a bonus.',
            $answer,
        ]));
        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'Include specific actions you took to resolve the issue.',
            $answer,
        ]));
        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'Describe any challenges you faced during coordination.',
            $answer,
        ]));
        $this->assertTrue($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'You earned a bonus after handling the customer.',
            $answer,
        ]));
    }

    public function test_neutral_yes_no_coaching_question_does_not_claim_an_unreported_action(): void
    {
        $answer = [
            'id' => 8003,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'Behavioral',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
        ];

        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'Did you share specific phrasing when you apologized for the delivery delay?',
            $answer,
        ]));
        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'Would you explain the order-status check in more detail?',
            $answer,
        ]));
        $this->assertTrue($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'When did you resolve the customer issue?',
            $answer,
        ]));
        $this->assertTrue($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            'Did you share specific phrasing after you resolved the customer issue?',
            $answer,
        ]));
    }

    public function test_smoke_feedback_accepts_word_exact_quotes_and_conditional_steps_without_invented_claims(): void
    {
        $answer = [
            'id' => 8004,
            'question' => 'Tell me about a time you handled a difficult customer.',
            'question_type' => 'Behavioral',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
        ];

        foreach ([
            'The answer directly addresses the difficult-customer question. You wrote, “I listened to an upset customer, apologized for the delivery delay.” This gives the interviewer concrete actions from your answer. A useful next detail is what “checked the order status” involved, if another step occurred.',
            'You accurately stated that you listened to an upset customer.',
            'Confirm whether you checked the order status.',
        ] as $groundedText) {
            $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
                $groundedText,
                $answer,
            ]));
        }

        foreach ([
            'The customer received the item the next day and thanked you, but the coordination itself remains unclear.',
            'This shows the candidate engaged with the customer.',
            'You accurately stated that you resolved the customer issue.',
            'Confirm that you resolved the customer issue.',
        ] as $unsupportedText) {
            $this->assertTrue($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
                $unsupportedText,
                $answer,
            ]));
        }
    }

    public function test_clause_level_grounding_rejects_novel_personal_facts_but_allows_explicit_coaching(): void
    {
        $answer = [
            'id' => 801,
            'question_type' => 'Personal',
            'question' => 'How do you keep customer issue records accurate?',
            'expected_guide' => 'Explain the steps used to help the customer and document the issue.',
            'answer' => 'I helped a customer with an issue and documented it.',
        ];
        $inventedPossibleAnswer = 'I helped a customer with an issue and documented it. I analyzed financial forecasts and automated monthly reporting. I would keep the answer focused on details I can confirm.';
        $inventedVisibleFeedback = 'For "'.$answer['question'].'", the exact answer evidence "'.$answer['answer'].'" addresses the question. You analyzed financial forecasts and automated monthly reporting. This explains the score using only the saved answer evidence.';

        $this->assertFalse(AIService::visibleReviewPossibleAnswerIsProviderUsable($inventedPossibleAnswer, $answer));
        $this->assertFalse(AIService::visibleReviewFeedbackIsProviderUsable($inventedVisibleFeedback, $answer));
        $this->assertTrue($this->invokePrivate(
            'providerVisibleTextHasUnsupportedSpecificClaims',
            ['You analyzed financial forecasts and automated monthly reporting.', $answer]
        ));
        $this->assertTrue($this->invokePrivate(
            'providerVisibleTextHasUnsupportedSpecificClaims',
            ['The candidate analyzed financial forecasts and automated monthly reporting.', $answer]
        ));
        $this->assertTrue($this->invokePrivate(
            'providerVisibleTextHasUnsupportedSpecificClaims',
            ['They automated monthly reporting after reviewing financial forecasts.', $answer]
        ));

        $this->assertFalse($this->invokePrivate(
            'providerVisibleTextHasUnsupportedSpecificClaims',
            ['Next step: explain how you would analyze financial forecasts or automate monthly reporting only if that is true.', $answer]
        ));
        $this->assertFalse($this->invokePrivate(
            'providerVisibleTextHasUnsupportedSpecificClaims',
            ['The answer did not mention whether you analyzed financial forecasts or automated monthly reporting.', $answer]
        ));
    }

    public function test_visible_feedback_allows_an_exact_prompt_reference_without_treating_it_as_outcome_evidence(): void
    {
        $answer = [
            'id' => 81,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a process you improved.',
            'expected_guide' => 'Explain your action and the result of the improvement.',
            'answer' => 'I reviewed the checklist with my supervisor and documented each approval step.',
        ];

        $quotedPrompt = 'Answer "'.$answer['question'].'" by connecting the checklist to one true result.';

        $this->assertFalse($this->invokePrivate(
            'providerVisibleTextHasUnsupportedSpecificClaims',
            [$quotedPrompt, $answer]
        ));
        $this->assertTrue($this->invokePrivate(
            'providerVisibleTextHasUnsupportedSpecificClaims',
            ['You improved the process.', $answer]
        ));
    }

    public function test_it_uses_the_versioned_readiness_weights_for_relevance(): void
    {
        $score = AIService::calculateWeightedReadinessScore(
            clarityScore: 0,
            relevanceScore: 100,
            grammarScore: 0,
            professionalismScore: 0,
            starMethodScore: 0
        );

        $this->assertSame(35, $score);
    }

    public function test_it_recalculates_question_and_session_scores_from_evidence_guarded_components(): void
    {
        $answers = [
            [
                'id' => 11,
                'question_type' => 'Technical',
                'question' => 'How would you diagnose a slow database query?',
                'answer' => 'I would inspect the query plan, indexes, row estimates, locks, and measured execution time before changing the query.',
            ],
            [
                'id' => 12,
                'question_type' => 'Behavioral',
                'question' => 'Tell me about a time you resolved a production incident.',
                'answer' => 'During an outage I owned diagnosis, coordinated the response, fixed a bad deployment, and reduced recovery time to ten minutes.',
            ],
        ];
        $response = [
            'per_question_feedback' => [
                $this->feedbackItem(11, 99, 80, 90, 70, 80, false, 100),
                $this->feedbackItem(12, 1, 60, 70, 80, 90, true, 40),
            ],
            'session_feedback' => $this->sessionFeedback(100, 100, $answers),
        ];
        $response['per_question_feedback'][0]['evidence_quotes'] = [$answers[0]['answer']];
        $response['per_question_feedback'][0]['question_focus'] = $answers[0]['question'];
        $response['per_question_feedback'][0]['answer_alignment'] = 'directly_addressed';
        $response['per_question_feedback'][0]['missing_criteria'] = [];
        $response['per_question_feedback'][0]['ai_feedback'] = 'For "'.$answers[0]['question'].'", you stated "'.$answers[0]['answer'].'". This directly described diagnostic steps relevant to the question.';
        $response['per_question_feedback'][1]['evidence_quotes'] = [$answers[1]['answer']];
        $response['per_question_feedback'][1]['question_focus'] = $answers[1]['question'];
        $response['per_question_feedback'][1]['answer_alignment'] = 'partially_addressed';
        $response['per_question_feedback'][1]['missing_criteria'] = [];
        $response['per_question_feedback'][1]['ai_feedback'] = 'For "'.$answers[1]['question'].'", you stated "'.$answers[1]['answer'].'". This described personal ownership and an outcome.';
        $response['session_feedback']['overall_summary'] = 'Across the database query and production incident answers, the candidate gave useful diagnostic and outage details. The next focus is to explain tradeoffs and constraints more clearly.';

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [$response, $answers, []]);

        $this->assertSame(83, $normalized['per_question_feedback'][0]['score']);
        $this->assertSame(0, $normalized['per_question_feedback'][0]['star_method_score']);
        $this->assertSame(70, $normalized['per_question_feedback'][1]['score']);
        $this->assertSame(74, $normalized['session_feedback']['overall_readiness_score']);
        $this->assertSame(40, $normalized['session_feedback']['star_method_score']);
        $this->assertSame('ai_evidence_validated', $normalized['per_question_feedback'][0]['evaluation_source']);
        $this->assertStringContainsString($answers[0]['answer'], $normalized['per_question_feedback'][0]['ai_feedback']);
    }

    public function test_session_score_cannot_exceed_the_versioned_aggregate_rubric(): void
    {
        $feedback = [
            [
                'score' => 90,
                'clarity_score' => 100,
                'relevance_score' => 100,
                'grammar_score' => 100,
                'professionalism_score' => 100,
                'star_applicable' => true,
                'star_method_score' => 0,
                'question_focus' => 'Tell me about a difficult incident.',
                'answer_alignment' => 'directly_addressed',
                'evidence_quotes' => ['I owned the incident response.'],
                'ai_feedback' => 'The response shows incident ownership but does not include a result.',
            ],
            [
                'score' => 100,
                'clarity_score' => 100,
                'relevance_score' => 100,
                'grammar_score' => 100,
                'professionalism_score' => 100,
                'star_applicable' => false,
                'star_method_score' => 0,
                'question_focus' => 'Explain an indexing tradeoff.',
                'answer_alignment' => 'directly_addressed',
                'evidence_quotes' => ['Indexes improve reads but add write cost.'],
                'ai_feedback' => 'The response clearly explains the indexing tradeoff.',
            ],
        ];

        $normalized = $this->invokePrivate('normalizeSessionFeedback', [[], $feedback]);

        $this->assertSame(90, $normalized['overall_readiness_score']);
        $this->assertSame(0, $normalized['star_method_score']);
    }

    public function test_session_safeguard_score_uses_the_weakest_answer_instead_of_an_average(): void
    {
        $quality = $this->invokePrivate('aggregateFeedbackQuality', [[
            [
                'feedback_quality' => [
                    'checks_passed' => 9,
                    'checks_total' => 9,
                    'reliability_percent' => 98,
                ],
            ],
            [
                'feedback_quality' => [
                    'checks_passed' => 9,
                    'checks_total' => 9,
                    'reliability_percent' => 94,
                ],
            ],
        ]]);

        $this->assertSame(100, $quality['completeness_percent']);
        $this->assertSame(94, $quality['reliability_percent']);
        $this->assertSame('Medium', $quality['reliability_band']);
    }

    public function test_it_rejects_duplicate_extra_and_out_of_range_provider_scores(): void
    {
        $answers = [[
            'id' => 11,
            'question_type' => 'Technical',
            'question' => 'Explain an indexing tradeoff.',
            'answer' => 'An index can improve selective reads but adds storage and write overhead, so I verify the workload and query plan first.',
        ]];
        $validItem = $this->feedbackItem(11, 80, 80, 80, 80, 80, false, 0);
        $validItem['evidence_quotes'] = ['An index can improve selective reads but adds storage and write overhead'];
        $validItem['question_focus'] = $answers[0]['question'];
        $validItem['answer_alignment'] = 'directly_addressed';
        $validItem['missing_criteria'] = [];
        $validItem['ai_feedback'] = 'For "'.$answers[0]['question'].'", you stated "An index can improve selective reads but adds storage and write overhead", which identifies a relevant indexing tradeoff.';
        $validItem['better_sample_answer'] = 'An index can improve selective reads but adds storage and write overhead. I verify the workload and query plan first. This keeps the tradeoff clear before changing the database design.';
        $validItem['coaching'] = $this->coachingFor($answers[0], 'An index can improve selective reads but adds storage and write overhead');
        $validResponse = [
            'per_question_feedback' => [$validItem],
            'session_feedback' => $this->sessionFeedback(80, 0, $answers),
        ];
        $validResponse['session_feedback']['overall_summary'] = 'Across the indexing tradeoff answer, the candidate explained selective reads, storage, write overhead, workload, and query plan checks. The next focus is to keep those tradeoffs clear.';

        $this->assertTrue(
            $this->invokePrivate('feedbackResponseIsComplete', [$validResponse, $answers]),
            json_encode($this->invokePrivate('feedbackResponseValidationErrors', [$validResponse, $answers]))
        );

        $duplicate = $validResponse;
        $duplicate['per_question_feedback'][] = $validItem;
        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [$duplicate, $answers]));

        $extra = $validResponse;
        $extra['per_question_feedback'][] = $this->feedbackItem(99, 80, 80, 80, 80, 80, false, 0);
        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [$extra, $answers]));

        $outOfRange = $validResponse;
        $outOfRange['per_question_feedback'][0]['relevance_score'] = 101;
        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [$outOfRange, $answers]));

        $wrongStarApplicability = $validResponse;
        $wrongStarApplicability['per_question_feedback'][0]['star_applicable'] = true;
        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [$wrongStarApplicability, $answers]));
    }

    public function test_it_hard_caps_answers_that_are_too_short(): void
    {
        $answer = [
            'id' => 20,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a time you handled conflict.',
            'answer' => 'I solved it quickly.',
        ];
        $feedback = $this->feedbackItem(20, 95, 95, 95, 95, 95, true, 95);

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame(10, $normalized['score']);
        $this->assertSame(10, $normalized['star_method_score']);
        $this->assertSame(25, $normalized['scoring_confidence']);
        $this->assertLessThan(95, $normalized['feedback_quality']['reliability_percent']);
        $this->assertLessThanOrEqual(10, $normalized['relevance_score']);
        $this->assertStringContainsString('The answer was too short', $normalized['ai_feedback']);
        $this->assertStringContainsString('The saved answer was very short', $normalized['ai_feedback']);
        $this->assertStringNotContainsString($answer['question'], $normalized['ai_feedback']);
        $this->assertStringNotContainsString('For the question', $normalized['ai_feedback']);
        $this->assertStringContainsString('Next attempt:', $normalized['ai_feedback']);
    }

    public function test_skipped_answers_never_report_high_scoring_confidence(): void
    {
        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [[], [
            'id' => 21,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a time you handled conflict.',
            'answer' => '(Skipped or no answer)',
            'is_skipped' => true,
        ], []]);

        $this->assertSame(0, $normalized['score']);
        $this->assertSame(0, $normalized['scoring_confidence']);
        $this->assertTrue($normalized['insufficient_data']);
        $this->assertLessThan(95, $normalized['feedback_quality']['reliability_percent']);
        $this->assertNotSame('High', $normalized['feedback_quality']['reliability_band']);
    }

    public function test_it_uses_bounded_local_scores_when_provider_feedback_is_missing(): void
    {
        $answers = [[
            'id' => 31,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a time you improved a support process.',
            'answer' => 'During my internship, I was responsible for checking support tickets every morning. I organized repeated issues, coordinated with my supervisor, and improved the handoff checklist so the team resolved common requests faster.',
        ]];

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [[], $answers, [
            'target_position' => 'Support Specialist',
        ]]);

        $item = $normalized['per_question_feedback'][0];

        $this->assertGreaterThan(0, $item['score']);
        $this->assertGreaterThan(0, $item['clarity_score']);
        $this->assertGreaterThan(0, $item['relevance_score']);
        $this->assertSame(50, $item['scoring_confidence']);
        $this->assertStringContainsString('uses only what you wrote in the answer', $item['ai_feedback']);
        $this->assertSame('limited', $item['feedback_quality']['status']);
        $this->assertSame('', $item['better_sample_answer']);
        $this->assertSame('none', $item['better_sample_answer_source']);
        $this->assertFalse($item['feedback_quality']['checks']['next_attempt_actionable']);
    }

    public function test_it_rejects_trait_inference_even_when_question_and_answer_quotes_are_valid(): void
    {
        $answer = [
            'id' => 311,
            'question_type' => 'Technical',
            'question' => 'How would you verify a production fix?',
            'answer' => 'I would reproduce the issue, apply the smallest safe change, run regression tests, and monitor the affected production metric after deployment.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $feedback['ai_feedback'] = 'For "'.$answer['question'].'", the exact answer evidence "'.$answer['answer'].'" supports the evaluation and demonstrates confidence and honesty.';

        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$feedback],
        ], [$answer]]));

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('local_evidence', $normalized['evaluation_source']);
        $this->assertStringNotContainsString('confidence', strtolower($normalized['ai_feedback']));
        $this->assertStringNotContainsString('honesty', strtolower($normalized['ai_feedback']));
        $this->assertSame(100, $normalized['feedback_quality']['completeness_percent']);
        $this->assertTrue($normalized['feedback_quality']['checks']['personal_trait_inference_excluded']);
    }

    public function test_it_replaces_unsupported_provider_feedback_and_caps_scores(): void
    {
        $answer = [
            'id' => 32,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a time you improved a support process.',
            'answer' => 'I checked support tickets each morning and coordinated repeated issues with my supervisor.',
        ];
        $feedback = $this->feedbackItem(
            id: 32,
            score: 98,
            clarity: 95,
            relevance: 95,
            grammar: 95,
            professionalism: 95,
            starApplicable: true,
            starScore: 100
        );
        $feedback['ai_feedback'] = 'You increased customer satisfaction by 50% and delivered a measurable business impact.';

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertLessThanOrEqual(78, $normalized['score']);
        $this->assertLessThan(100, $normalized['star_method_score']);
        $this->assertStringNotContainsString('50%', $normalized['ai_feedback']);
        $this->assertStringContainsString('did not clearly match the answer', $normalized['ai_feedback']);
        $this->assertStringContainsString('final result or lesson learned', $normalized['ai_feedback']);
    }

    public function test_it_rejects_negative_feedback_about_unmentioned_technology(): void
    {
        $answer = [
            'id' => 33,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a time you improved a support process.',
            'answer' => 'I checked support tickets each morning, organized repeated issues, and coordinated the updated handoff checklist with my supervisor.',
        ];
        $feedback = $this->feedbackItem(33, 80, 80, 80, 80, 80, true, 50);
        $feedback['ai_feedback'] = 'The answer did not mention Kubernetes, container orchestration, cloud deployment, or production scaling, so it lacks cloud readiness.';

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertStringNotContainsString('Kubernetes', $normalized['ai_feedback']);
        $this->assertStringContainsString('did not clearly match the answer', $normalized['ai_feedback']);
    }

    public function test_strict_feedback_schema_requires_evidence_linked_items(): void
    {
        $format = $this->invokePrivate('feedbackResponseFormat', []);
        $schema = $format['json_schema']['schema'];
        $item = $schema['properties']['per_question_feedback']['items'];

        $this->assertSame('json_schema', $format['type']);
        $this->assertTrue($format['json_schema']['strict']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertFalse($item['additionalProperties']);
        $this->assertContains('evidence_quotes', $item['required']);
        $this->assertContains('question_focus', $item['required']);
        $this->assertContains('answer_alignment', $item['required']);
        $this->assertContains('missing_criteria', $item['required']);
        $this->assertContains('ai_feedback', $item['required']);
        $this->assertContains('better_sample_answer', $item['required']);
        $this->assertContains('follow_up_question', $item['required']);
        $this->assertContains('coaching', $item['required']);
        $this->assertContains('keep', $item['properties']['coaching']['required']);
        $this->assertContains('improve', $item['properties']['coaching']['required']);
        $this->assertContains('impact', $item['properties']['coaching']['required']);
        $this->assertContains('next_try', $item['properties']['coaching']['required']);
        $this->assertContains('next_attempt_steps', $item['properties']['coaching']['required']);
        $this->assertContains('success_check', $item['properties']['coaching']['required']);
        $this->assertArrayHasKey('session_feedback', $schema['properties']);
        $this->assertContains('session_feedback', $schema['required']);
        $this->assertContains('overall_summary', $schema['properties']['session_feedback']['required']);
        $this->assertContains('strengths', $schema['properties']['session_feedback']['required']);
        $this->assertContains('weaknesses', $schema['properties']['session_feedback']['required']);
        $this->assertContains('improvement_suggestions', $schema['properties']['session_feedback']['required']);
    }

    public function test_openai_base_urls_are_normalized_to_the_chat_completions_endpoint(): void
    {
        $this->assertSame(
            'https://api.openai.com/v1/chat/completions',
            $this->invokePrivate('openAiChatEndpoint', ['https://api.openai.com/v1'])
        );
        $this->assertSame(
            'https://api.openai.com/v1/chat/completions',
            $this->invokePrivate('openAiChatEndpoint', ['https://api.openai.com/v1/responses'])
        );
        $this->assertSame(
            'https://example.test/custom/chat/completions',
            $this->invokePrivate('openAiChatEndpoint', ['https://example.test/custom/chat/completions'])
        );
    }

    public function test_it_rejects_modified_or_missing_evidence_quotes(): void
    {
        $answerText = 'I inspected the query plan and verified the index usage before changing the query.';
        $answers = [[
            'id' => 41,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow query?',
            'answer' => $answerText,
        ]];
        $item = $this->feedbackItem(41, 80, 80, 80, 80, 80, false, 0);
        $item['question_focus'] = $answers[0]['question'];
        $item['answer_alignment'] = 'directly_addressed';
        $item['missing_criteria'] = [];
        $item['evidence_quotes'] = ['I reviewed the query plan and verified the index usage'];
        $item['ai_feedback'] = 'For "'.$answers[0]['question'].'", you stated "I reviewed the query plan and verified the index usage", which supports the diagnostic score.';

        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$item],
        ], $answers]));

        $item['evidence_quotes'] = ['I inspected the query plan and verified the index usage'];
        $item['ai_feedback'] = 'For "'.$answers[0]['question'].'", you stated "I inspected the query plan and verified the index usage", which supports the diagnostic score.';
        $item['better_sample_answer'] = 'I inspected the query plan and verified the index usage before changing the query. I would explain what each check showed. This keeps the diagnostic answer clear and grounded in the steps I described.';
        $item['coaching'] = $this->coachingFor($answers[0], 'I inspected the query plan and verified the index usage');

        $validResponse = [
            'per_question_feedback' => [$item],
            'session_feedback' => array_merge($this->sessionFeedback(80, 0, $answers), [
                'overall_summary' => 'Across the slow query answer, the candidate used query plan and index usage details. The next focus is to explain what each diagnostic check showed.',
            ]),
        ];
        $this->assertTrue(
            $this->invokePrivate('feedbackResponseIsComplete', [$validResponse, $answers]),
            json_encode($this->invokePrivate('feedbackResponseValidationErrors', [$validResponse, $answers]))
        );
    }

    public function test_session_summary_cites_candidate_evidence_and_counts_observed_gaps(): void
    {
        $strongAnswer = 'During a service outage, I diagnosed the failed deployment, coordinated the rollback, and restored service within ten minutes.';
        $answers = [
            [
                'id' => 51,
                'question_type' => 'Behavioral',
                'question' => 'Tell me about a time you handled a service outage.',
                'answer' => $strongAnswer,
            ],
            [
                'id' => 52,
                'question_type' => 'Behavioral',
                'question' => 'Tell me about a difficult team handoff.',
                'answer' => 'During a difficult handoff, the team discussed the issue and eventually moved forward.',
            ],
        ];

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [[], $answers, []]);

        $this->assertStringContainsString($strongAnswer, $normalized['session_feedback']['strengths']);
        $this->assertStringContainsString('1 of 2 responses that needed your own action did not clearly say what you did', $normalized['session_feedback']['weaknesses']);
        $this->assertStringNotContainsString('appears to have', $normalized['session_feedback']['strengths']);
    }

    public function test_every_provider_session_note_must_be_grounded_in_saved_answer_evidence(): void
    {
        $answer = [
            'id' => 53,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'expected_guide' => 'Explain query plan inspection, row estimates, indexes, locks, and verification.',
            'answer' => 'I inspect the query plan, compare row estimates, check indexes and locks, and verify the same workload after each change.',
        ];
        $item = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $session = [
            'overall_readiness_score' => 88,
            'star_method_score' => 0,
            'overall_summary' => 'The database answer explains query plan inspection, row estimates, indexes, locks, and workload verification.',
            'strengths' => 'The answer clearly connects query plan inspection with row estimates and index checks.',
            'weaknesses' => 'The database diagnosis could explain the lock findings and workload tradeoff more fully.',
            'improvement_suggestions' => 'Practice linking each query plan finding to the verified workload change.',
        ];
        $response = [
            'per_question_feedback' => [$item],
            'session_feedback' => $session,
        ];

        $this->assertTrue($this->invokePrivate('feedbackResponseIsComplete', [$response, [$answer]]));

        $ungroundedNotes = [
            'strengths' => 'The candidate led international banking mergers across several corporate divisions.',
            'weaknesses' => 'The response omitted pediatric clinical safety and pharmaceutical dosage controls.',
            'improvement_suggestions' => 'Practice explaining maritime navigation permits and vessel inspections more clearly.',
        ];
        foreach ($ungroundedNotes as $field => $note) {
            $invalid = $response;
            $invalid['session_feedback'][$field] = $note;
            $errors = $this->invokePrivate('feedbackResponseValidationErrors', [$invalid, [$answer]]);

            $this->assertContains("session_feedback.{$field} is not specific to the saved answers.", $errors);
            $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [$invalid, [$answer]]));
        }

        $overlapWithInventedClaims = $response;
        $overlapWithInventedClaims['session_feedback']['strengths'] = 'The query answer showed AWS expertise at Google and renewed a contract.';
        $claimErrors = $this->invokePrivate('feedbackResponseValidationErrors', [$overlapWithInventedClaims, [$answer]]);
        $this->assertContains(
            'session_feedback.strengths contains unsupported employer, tool, or outcome claims.',
            $claimErrors
        );
        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [$overlapWithInventedClaims, [$answer]]));

        $imperativeSuggestion = $response;
        $imperativeSuggestion['session_feedback']['improvement_suggestions'] = 'Practice improving the query plan explanation by connecting each finding to the verified workload.';
        $this->assertTrue($this->invokePrivate('feedbackResponseIsComplete', [$imperativeSuggestion, [$answer]]));

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [[
            'per_question_feedback' => [$item],
            'session_feedback' => array_merge($session, [
                'strengths' => $ungroundedNotes['strengths'],
            ]),
        ], [$answer], []]);

        $this->assertStringNotContainsString('banking mergers', $normalized['session_feedback']['strengths']);
        $this->assertStringContainsString('query plan', $normalized['session_feedback']['strengths']);
    }

    public function test_session_weaknesses_accept_a_missing_detail_named_with_a_hyphenated_saved_phrase(): void
    {
        $answer = [
            'id' => 1,
            'question_type' => 'behavioral',
            'question' => 'Tell me about a time you handled a difficult customer.',
            'expected_guide' => 'Explain the situation, your action, and result.',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
        ];
        $summary = [
            'overall_summary' => 'The candidate listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with the delivery team. The customer received the item the next day and thanked us for the update.',
            'strengths' => 'The excerpt "I listened to an upset customer" directly addresses the difficult-customer question.',
            'weaknesses' => '',
            'improvement_suggestions' => 'In your next answer, explain what the order-status check showed if you know it.',
        ];

        foreach ([
            'The answer does not state what the order-status check showed.',
            'If you recall, add what the order-status check showed; the answer does not state that finding.',
        ] as $groundedWeakness) {
            $summary['weaknesses'] = $groundedWeakness;
            $this->assertTrue($this->invokePrivate('sessionFeedbackReferencesAnswers', [$groundedWeakness, [$answer], 1]));
            $this->assertSame([], $this->invokePrivate('sessionFeedbackValidationErrors', [$summary, [$answer]]));
        }

        foreach ([
            'The answer could include more detail.',
            'The answer does not state the pediatric dosage finding.',
        ] as $ungroundedWeakness) {
            $this->assertFalse($this->invokePrivate('sessionFeedbackReferencesAnswers', [$ungroundedWeakness, [$answer], 1]));
        }
    }

    public function test_session_summary_allows_exact_quote_to_explain_question_focus_without_allowing_invented_follow_up(): void
    {
        $answer = [
            'id' => 1,
            'question_type' => 'behavioral',
            'question' => 'Tell me about a time you handled a difficult customer.',
            'expected_guide' => 'Explain the situation, your action, and result.',
            'answer' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
        ];

        foreach ([
            'The excerpt “I listened to an upset customer” directly shows the candidate’s initial action in handling a difficult customer, fulfilling the behavioral question.',
            'Excerpt "I listened to an upset customer" shows the candidate\'s approach to handling a difficult customer, directly answering the question.',
            '“I listened to an upset customer” directly answers how the candidate handled a difficult customer by describing an action in that interaction.',
            '“I listened to an upset customer” directly addresses handling a difficult customer, and the answer also states the actions and outcome.',
            '“I listened to an upset customer” directly addresses the difficult-customer question, and the answer also states your actions and what happened afterward.',
            '“I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team.” This directly answers how you handled the difficult customer by describing your actions.',
            '“I listened to an upset customer” answers the difficult-customer question by describing a direct response to the customer\'s distress; the answer also states what happened afterward.',
            'The excerpt “I listened to an upset customer” successfully answers the question by demonstrating your initial direct action during a difficult interaction.',
            '"I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team" directly shows the actions taken to handle a difficult customer, satisfying the behavioral question.',
            '“checked the order status, and coordinated with our delivery team” shows specific actions addressing the delivery delay and directly answers how the candidate handled the situation.',
            '“I listened to an upset customer, apologized for the delivery delay” shows how the candidate responded to the customer’s concern, which fits a question about handling a difficult customer.',
        ] as $groundedStrength) {
            $this->assertFalse($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [$groundedStrength, [$answer]]));
        }

        $quotedCandidateFact = '“I listened to an upset customer” directly addresses the difficult-customer question, and the answer also states your actions and what happened afterward.';
        $inventedQuotedFact = '“I calmly explained the solution to an upset customer” directly addresses the difficult-customer question.';
        $claimContext = $answer['answer'].' '.$answer['question'];
        $this->assertFalse($this->invokePrivate('personalFactualClausesHaveUnsupportedGrounding', [$quotedCandidateFact, $answer['answer'], $claimContext]));
        $this->assertTrue($this->invokePrivate('personalFactualClausesHaveUnsupportedGrounding', [$inventedQuotedFact, $answer['answer'], $claimContext]));

        $this->assertSame([], $this->invokePrivate('sessionFeedbackValidationErrors', [[
            'overall_summary' => 'The candidate listened to an upset customer, apologized for the delivery delay, checked the order status, and the customer received the item the next day and thanked us.',
            'strengths' => '“I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team.” This directly answers how you handled the difficult customer by describing your actions.',
            'weaknesses' => 'The answer does not describe the customer\'s reaction beyond thanking us, leaving an optional detail about whether the issue was fully resolved.',
            'improvement_suggestions' => 'In your next answer, explain whether you followed up after the customer thanked us.',
        ], [$answer]]));

        foreach ([
            '“checked the order status, and coordinated with our delivery team” shows specific actions addressing the delivery delay and directly answers how the candidate handled the situation.',
            '“I listened to an upset customer, apologized for the delivery delay” shows how the candidate responded to the customer’s concern, which fits a question about handling a difficult customer.',
        ] as $groundedStrength) {
            $this->assertSame([], $this->invokePrivate('sessionFeedbackValidationErrors', [[
                'overall_summary' => 'The candidate listened to an upset customer, apologized for the delivery delay, checked the order status, and the customer received the item the next day and thanked us.',
                'strengths' => $groundedStrength,
                'weaknesses' => 'The answer does not describe the customer\'s reaction beyond thanking us, leaving an optional detail about whether the issue was fully resolved.',
                'improvement_suggestions' => 'In your next answer, explain whether you followed up after the customer thanked us.',
            ], [$answer]]));
        }

        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            'In your next answer, explain any follow-up actions you took after the customer thanked you, such as confirming satisfaction.',
            [$answer],
        ]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            'The excerpt “I listened to an upset customer” shows the candidate’s Salesforce expertise in handling the customer.',
            [$answer],
        ]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            'The candidate handled the difficult customer and resolved the issue.',
            [$answer],
        ]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            '“I listened to an upset customer” directly answers how the candidate handled the situation, and the candidate handled an unrelated billing complaint.',
            [$answer],
        ]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            'You direct the delivery team to resolve the issue.',
            [$answer],
        ]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            '“I apologized for the delivery delay” shows a direct response to the problem the customer was upset about, which fits a question about handling a difficult customer.',
            [$answer],
        ]));
        $this->assertTrue($this->invokePrivate('sessionFeedbackHasUnsupportedSpecificClaims', [
            'Excerpt: "I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team." This directly shows the steps taken to address a difficult customer and leads to the positive outcome of the customer receiving the item and thanking us.',
            [$answer],
        ]));
    }

    public function test_strict_normalization_preserves_grounded_provider_session_fields_and_never_silently_replaces_them(): void
    {
        $answer = [
            'id' => 54,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'expected_guide' => 'Inspect the query plan, row estimates, indexes, locks, and cardinality estimator before verification.',
            'answer' => 'I inspect the query plan, compare row estimates, check indexes and locks, and verify the same workload after each change.',
        ];
        $item = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $providerStrength = 'The cardinality estimator check adds a useful database verification detail.';
        $response = [
            'per_question_feedback' => [$item],
            'session_feedback' => [
                'overall_readiness_score' => 88,
                'star_method_score' => 0,
                'overall_summary' => 'The query plan answer connects row estimates, indexes, locks, and workload verification.',
                'strengths' => $providerStrength,
                'weaknesses' => 'The database answer could explain the lock findings and workload tradeoff more fully.',
                'improvement_suggestions' => 'Practice connecting the cardinality estimator finding to the verified workload change.',
            ],
        ];

        $this->assertTrue($this->invokePrivate('feedbackResponseIsComplete', [$response, [$answer]]));
        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [$response, [$answer], [], true, 'openai']);
        $this->assertStringContainsString('cardinality estimator', $normalized['session_feedback']['strengths']);

        $invalid = $response;
        $invalid['session_feedback']['strengths'] = 'The database answer used AWS at Google and renewed the contract.';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('AI session feedback was incomplete after validation.');
        $this->invokePrivate('normalizeFeedbackResponse', [$invalid, [$answer], [], true, 'openai']);
    }

    public function test_each_local_fallback_is_tied_to_its_own_question(): void
    {
        $sameAnswer = 'I organize complex releases with checklists, coordinate dependencies, and verify each handoff before launch.';
        $answers = [
            [
                'id' => 61,
                'question_type' => 'Personal',
                'question' => 'What is your greatest strength?',
                'answer' => $sameAnswer,
            ],
            [
                'id' => 62,
                'question_type' => 'Personal',
                'question' => 'What salary range are you expecting?',
                'answer' => $sameAnswer,
            ],
        ];

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [[], $answers, []]);
        $first = $normalized['per_question_feedback'][0];
        $second = $normalized['per_question_feedback'][1];

        $this->assertNotSame($first['ai_feedback'], $second['ai_feedback']);
        $this->assertNotSame($first['follow_up_question'], $second['follow_up_question']);
        $this->assertStringContainsString('Answer focus: this strength answer', $first['ai_feedback']);
        $this->assertStringContainsString('cannot confirm whether it covers the main point', $first['ai_feedback']);
        $this->assertStringContainsString('Answer focus: this salary answer', $second['ai_feedback']);
        $this->assertStringContainsString('salary', $second['ai_feedback']);
        $this->assertStringNotContainsString($answers[0]['question'], $first['ai_feedback']);
        $this->assertStringNotContainsString($answers[1]['question'], $second['ai_feedback']);
        $this->assertSame(61, $first['id']);
        $this->assertSame(62, $second['id']);
    }

    public function test_validated_semantic_relevance_is_not_overridden_by_unrelated_ownership_rules(): void
    {
        $cases = [
            [
                'id' => 71,
                'question_type' => 'Technical',
                'question' => 'What is database normalization and why is it useful?',
                'answer' => 'Database normalization separates repeated data into related tables, which reduces duplication and update anomalies while preserving consistent relationships between records.',
            ],
            [
                'id' => 72,
                'question_type' => 'Personal',
                'question' => 'What is your greatest strength?',
                'answer' => 'Organizing complex releases is my strongest capability because I make dependencies visible and keep handoffs clear for everyone involved.',
            ],
            [
                'id' => 73,
                'question_type' => 'Personal',
                'question' => 'What salary range are you expecting?',
                'answer' => 'I am open to a fair range based on the role responsibilities, total benefits, and the company budget, and I am comfortable discussing the full package.',
            ],
        ];

        foreach ($cases as $answer) {
            $feedback = $this->v4FeedbackFor($answer, relevance: 92, alignment: 'directly_addressed');
            $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

            $this->assertSame(92, $normalized['relevance_score']);
            $this->assertSame('directly_addressed', $normalized['answer_alignment']);
            $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
            $this->assertFalse(collect($normalized['missing_evidence'])->contains(
                fn (string $gap): bool => str_contains(strtolower($gap), 'personal action')
            ));
            $this->assertStringNotContainsString('what did you personally do', strtolower($normalized['follow_up_question']));
        }
    }

    public function test_concise_answer_that_covers_the_question_earns_a_strong_score(): void
    {
        $answer = [
            'id' => 74,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, check indexes, then time the query.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 90, 'directly_addressed');

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
        $this->assertSame('directly_addressed', $normalized['answer_alignment']);
        $this->assertGreaterThanOrEqual(80, $normalized['relevance_score']);
        $this->assertGreaterThanOrEqual(80, $normalized['score']);

        $session = $this->invokePrivate('normalizeSessionFeedback', [[], [$normalized]]);
        $this->assertGreaterThanOrEqual(80, $session['overall_readiness_score']);
    }

    public function test_local_fallback_rewards_a_concise_direct_answer_but_not_an_unrelated_one(): void
    {
        $direct = [
            'id' => 78,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, check indexes, then time the query.',
        ];
        $directResult = $this->invokePrivate('normalizeQuestionFeedback', [[], $direct, []]);

        $this->assertSame('local_evidence', $directResult['evaluation_source']);
        $this->assertGreaterThanOrEqual(80, $directResult['relevance_score']);
        $this->assertGreaterThanOrEqual(80, $directResult['score']);

        $unrelated = [
            'id' => 79,
            'question_type' => 'Personal',
            'question' => 'What salary range are you expecting for this role?',
            'answer' => 'I organized release checklists and coordinated handoffs for software deployments with the engineering team.',
        ];
        $unrelatedResult = $this->invokePrivate('normalizeQuestionFeedback', [[], $unrelated, []]);

        $this->assertSame('local_evidence', $unrelatedResult['evaluation_source']);
        $this->assertLessThan(50, $unrelatedResult['relevance_score']);
        $this->assertLessThan(70, $unrelatedResult['score']);
    }

    public function test_validated_paraphrase_of_the_main_point_keeps_a_strong_relevance_score(): void
    {
        $answer = [
            'id' => 75,
            'question_type' => 'Technical',
            'question' => 'What is database normalization and why is it useful?',
            'answer' => 'It separates repeating facts into linked tables, preventing duplication and keeping updates consistent.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 92, 'directly_addressed');

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
        $this->assertSame('directly_addressed', $normalized['answer_alignment']);
        $this->assertGreaterThanOrEqual(80, $normalized['relevance_score']);
        $this->assertGreaterThanOrEqual(80, $normalized['score']);
    }

    public function test_empty_and_filler_answers_do_not_receive_high_scores_from_provider_claims(): void
    {
        $empty = [
            'id' => 76,
            'question_type' => 'Technical',
            'question' => 'What is database normalization and why is it useful?',
            'answer' => '',
            'is_skipped' => true,
        ];
        $emptyFeedback = $this->v4FeedbackFor($empty, 95, 'directly_addressed');
        $emptyResult = $this->invokePrivate('normalizeQuestionFeedback', [$emptyFeedback, $empty, []]);

        $this->assertSame(0, $emptyResult['score']);
        $this->assertSame(0, $emptyResult['relevance_score']);

        $filler = [
            'id' => 77,
            'question_type' => 'Technical',
            'question' => 'What is database normalization and why is it useful?',
            'answer' => 'I think it is really good and very important because it helps in lots of different ways.',
        ];
        $fillerFeedback = $this->v4FeedbackFor($filler, 95, 'directly_addressed');
        $fillerResult = $this->invokePrivate('normalizeQuestionFeedback', [$fillerFeedback, $filler, []]);

        $this->assertSame('local_evidence', $fillerResult['evaluation_source']);
        $this->assertLessThan(50, $fillerResult['relevance_score']);
        $this->assertLessThan(60, $fillerResult['score']);
    }

    public function test_question_focus_and_unique_commentary_prevent_cross_question_feedback_reuse(): void
    {
        $answers = [
            [
                'id' => 81,
                'question_type' => 'Technical',
                'question' => 'Explain an indexing tradeoff.',
                'answer' => 'An index speeds selective reads but adds storage and write overhead for each affected table.',
            ],
            [
                'id' => 82,
                'question_type' => 'Technical',
                'question' => 'Explain a transaction isolation tradeoff.',
                'answer' => 'Stronger isolation can reduce anomalies but may increase blocking and reduce concurrent throughput.',
            ],
        ];
        $first = $this->v4FeedbackFor($answers[0], 85, 'directly_addressed');
        $second = $this->v4FeedbackFor($answers[1], 85, 'directly_addressed');
        $second['question_focus'] = $answers[0]['question'];
        $second['ai_feedback'] = str_replace($answers[1]['question'], $answers[0]['question'], $second['ai_feedback']);

        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$first, $second],
        ], $answers]));

        $duplicateAnswers = [$answers[0], array_merge($answers[0], ['id' => 83])];
        $duplicate = $first;
        $duplicate['id'] = 83;
        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$first, $duplicate],
        ], $duplicateAnswers]));
    }

    public function test_reused_provider_feedback_template_is_rejected_and_repaired_per_question(): void
    {
        $sameAnswer = 'I organize complex releases with checklists, coordinate dependencies, and verify each handoff before launch.';
        $answers = [
            [
                'id' => 831,
                'question_type' => 'Personal',
                'question' => 'What is your greatest strength?',
                'answer' => $sameAnswer,
            ],
            [
                'id' => 832,
                'question_type' => 'Personal',
                'question' => 'What salary range are you expecting?',
                'answer' => $sameAnswer,
            ],
        ];

        $items = [];
        foreach ($answers as $answer) {
            $item = $this->feedbackItem((int) $answer['id'], 85, 85, 85, 85, 85, false, 0);
            $item['evidence_quotes'] = [$sameAnswer];
            $item['question_focus'] = $answer['question'];
            $item['answer_alignment'] = 'directly_addressed';
            $item['missing_criteria'] = [];
            $item['ai_feedback'] = 'For "'.$answer['question'].'", you stated "'.$sameAnswer.'". This directly addressed the question and gives enough evidence for this prompt. Next attempt: add one truthful supporting detail.';
            $items[] = $item;
        }

        $response = ['per_question_feedback' => $items];

        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [$response, $answers]));

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [$response, $answers, []]);
        $first = $normalized['per_question_feedback'][0];
        $second = $normalized['per_question_feedback'][1];

        $this->assertSame('local_evidence', $first['evaluation_source']);
        $this->assertSame('local_evidence', $second['evaluation_source']);
        $this->assertNotSame($first['ai_feedback'], $second['ai_feedback']);
        $this->assertStringContainsString('Answer focus: this strength answer', $first['ai_feedback']);
        $this->assertStringContainsString('Answer focus: this salary answer', $second['ai_feedback']);
    }

    public function test_repeated_provider_wording_keeps_ai_source_when_answers_are_different(): void
    {
        $answers = [
            [
                'id' => 833,
                'question_type' => 'Technical',
                'question' => 'Explain an indexing tradeoff.',
                'answer' => 'An index can improve selective reads but adds storage and write overhead, so I verify the workload and query plan first.',
            ],
            [
                'id' => 834,
                'question_type' => 'Technical',
                'question' => 'Explain a transaction isolation tradeoff.',
                'answer' => 'Stronger isolation can reduce anomalies, but I check lock behavior and throughput before choosing the level.',
            ],
        ];

        $templateItems = [];
        $items = [];
        foreach ($answers as $answer) {
            $item = $this->v4FeedbackFor($answer, 88, 'directly_addressed');
            $templateItem = $item;
            $templateItem['ai_feedback'] = 'For "'.$answer['question'].'", you stated "'.$answer['answer'].'". This directly answered the question and gave useful details for the interviewer.';
            $templateItems[] = $templateItem;
            $items[] = $item;
        }

        $this->assertSame([], $this->invokePrivate('duplicatedFeedbackTemplateIds', [$templateItems, $answers]));

        $response = [
            'per_question_feedback' => $items,
            'session_feedback' => array_merge($this->sessionFeedback(88, 0, $answers), [
                'overall_summary' => 'Across the indexing and transaction answers, the candidate gave different database tradeoff details. The next focus is to connect each tradeoff to the final workload choice.',
            ]),
        ];

        $this->assertTrue(
            $this->invokePrivate('feedbackResponseIsComplete', [$response, $answers]),
            json_encode($this->invokePrivate('feedbackResponseValidationErrors', [$response, $answers]))
        );

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [$response, $answers, [], true, 'openai']);

        $this->assertSame('ai_evidence_validated', $normalized['per_question_feedback'][0]['evaluation_source']);
        $this->assertSame('ai_evidence_validated', $normalized['per_question_feedback'][1]['evaluation_source']);
        $this->assertSame('ai_provider', $normalized['per_question_feedback'][0]['better_sample_answer_source']);
        $this->assertSame('ai_provider', $normalized['per_question_feedback'][1]['better_sample_answer_source']);
        $this->assertStringContainsString('index can improve selective reads', $normalized['per_question_feedback'][0]['better_sample_answer']);
        $this->assertStringContainsString('Stronger isolation can reduce anomalies', $normalized['per_question_feedback'][1]['better_sample_answer']);
    }

    public function test_valid_items_are_preserved_when_another_question_item_is_invalid(): void
    {
        $answers = [
            [
                'id' => 84,
                'question_type' => 'Technical',
                'question' => 'What does an index improve?',
                'answer' => 'An index can improve selective reads by reducing the rows the database must scan.',
            ],
            [
                'id' => 85,
                'question_type' => 'Personal',
                'question' => 'What is your greatest weakness?',
                'answer' => 'I sometimes over-check reports, so I now use a time limit and a review checklist.',
            ],
        ];
        $valid = $this->v4FeedbackFor($answers[0], 88, 'directly_addressed');
        $invalid = $this->v4FeedbackFor($answers[1], 88, 'directly_addressed');
        $invalid['question_focus'] = $answers[0]['question'];

        $subset = $this->invokePrivate('validFeedbackSubset', [[
            'per_question_feedback' => [$valid, $invalid],
        ], $answers]);

        $this->assertCount(1, $subset);
        $this->assertSame(84, $subset[0]['id']);
    }

    public function test_validated_cebuano_feedback_is_preserved_without_english_only_caps(): void
    {
        $answer = [
            'id' => 91,
            'question_type' => 'Behavioral',
            'question' => 'Isaysay ang usa ka higayon nga imong nasulbad ang lisod nga problema.',
            'expected_guide' => 'Use STAR: situation, task, action, and result.',
            'answer' => 'Sa among proyekto, ako ang responsable sa sayop nga report. Gisusi nako ang datos, gitul-id ang pormula, ug gipa-review kini sa akong kauban. Human niini, nahuman namo ang husto nga report sa takdang oras.',
        ];
        $feedback = $this->v4FeedbackFor(
            $answer,
            relevance: 92,
            alignment: 'directly_addressed',
            starApplicable: true,
            starScore: 100
        );
        $feedback['ai_feedback'] = 'Alang sa "'.$answer['question'].'", ang ebidensya nga "'.$answer['answer'].'" direktang nagtubag sa pangutana ug naghatag og klarong pananglitan.';

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
        $this->assertSame(92, $normalized['relevance_score']);
        $this->assertSame(100, $normalized['star_method_score']);
        $this->assertSame('directly_addressed', $normalized['answer_alignment']);
        $this->assertSame([], $normalized['missing_evidence']);
        $this->assertSame(82, $normalized['scoring_confidence']);
        $this->assertSame(94, $normalized['feedback_quality']['reliability_percent']);
        $this->assertSame('Medium', $normalized['feedback_quality']['reliability_band']);
        $this->assertSame('provider_only', $normalized['feedback_quality']['calibration_status']);
        $this->assertFalse($normalized['feedback_quality']['calibration_checked']);
    }

    public function test_role_fit_question_is_not_forced_into_star_by_a_coarse_behavioral_label(): void
    {
        $answer = [
            'id' => 101,
            'question_type' => 'Behavioral',
            'question' => 'Why should a employer hire you for this role?',
            'expected_guide' => 'Connect role requirements to specific experience, strengths, measurable results, and motivation.',
            'answer' => 'My support experience and careful documentation match the role, and I can contribute a consistent approach to resolving customer requests.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 88, 'directly_addressed', false, 0);

        $this->assertTrue($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$feedback],
            'session_feedback' => array_merge($this->sessionFeedback(88, 0, [$answer]), [
                'overall_summary' => 'Across the role fit answer, the candidate connected support experience, careful documentation, and customer requests to the role. The next focus is to add a clearer result.',
            ]),
        ], [$answer]]));
        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);
        $this->assertFalse($normalized['star_applicable']);
        $this->assertSame(0, $normalized['star_method_score']);
        $this->assertFalse($normalized['requires_personal_action']);

        $session = $this->invokePrivate('normalizeSessionFeedback', [[], [$normalized]]);
        $this->assertStringNotContainsString('personal action', strtolower($session['weaknesses']));
        $this->assertStringNotContainsString('ownership', strtolower($session['weaknesses']));
    }

    public function test_session_feedback_counts_relevance_from_structured_alignment(): void
    {
        $feedback = [[
            'score' => 62,
            'clarity_score' => 70,
            'relevance_score' => 62,
            'grammar_score' => 75,
            'professionalism_score' => 75,
            'star_applicable' => false,
            'star_method_score' => 0,
            'is_skipped' => false,
            'is_too_short' => false,
            'answer_alignment' => 'partially_addressed',
            'evidence_quotes' => ['I named the strength but did not connect it to the role.'],
            'requires_personal_action' => false,
            'has_personal_action' => false,
            'requires_result' => false,
            'has_result' => false,
            'missing_evidence' => [],
        ]];

        $session = $this->invokePrivate('normalizeSessionFeedback', [[], $feedback]);

        $this->assertStringContainsString('answered only part', strtolower($session['weaknesses']));
        $this->assertStringContainsString('partly answered', strtolower($session['improvement_suggestions']));
        $this->assertStringNotContainsString('personal action', strtolower($session['weaknesses']));
    }

    public function test_it_rejects_high_provider_relevance_when_answer_does_not_match_question(): void
    {
        $answer = [
            'id' => 701,
            'question_type' => 'Personal',
            'question' => 'What salary range are you expecting for this role?',
            'expected_guide' => 'State a realistic salary range, basis, and flexibility.',
            'answer' => 'I organized release checklists and coordinated handoffs for software deployments with the engineering team.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 95, 'directly_addressed');

        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$feedback],
        ], [$answer]]));

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('local_evidence', $normalized['evaluation_source']);
        $this->assertLessThan(50, $normalized['relevance_score']);
        $this->assertSame('not_addressed', $normalized['answer_alignment']);
        $this->assertStringContainsString('did not clearly match the answer', $normalized['ai_feedback']);
        $this->assertSame('Limited', $normalized['feedback_quality']['reliability_band']);
    }

    public function test_well_calibrated_provider_feedback_receives_high_reliability_percent(): void
    {
        $answer = [
            'id' => 702,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare row estimates with actual rows, check indexes and locks, run the query with timing enabled, and verify any change against the same workload before deploying it.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 90, 'directly_addressed');

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
        $this->assertSame(92, $normalized['scoring_confidence']);
        $this->assertSame('provider_with_deterministic_cross_check', $normalized['score_calibration']['source']);
        $this->assertTrue($normalized['score_calibration']['checked']);
        $this->assertFalse($normalized['score_calibration']['adjustment_applied']);
        $this->assertGreaterThanOrEqual(95, $normalized['feedback_quality']['reliability_percent']);
        $this->assertSame('High', $normalized['feedback_quality']['reliability_band']);
        $this->assertSame('cross_checked_clean', $normalized['feedback_quality']['calibration_status']);
        $this->assertSame('internal_evidence_and_score_safeguards', $normalized['feedback_quality']['reliability_basis']);
    }

    public function test_provider_score_above_lexical_reference_does_not_block_validated_feedback(): void
    {
        $answer = [
            'id' => 704,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare estimated and actual rows, and verify the change against the same workload.',
        ];
        $providerScores = array_fill_keys(
            ['clarity_score', 'relevance_score', 'grammar_score', 'professionalism_score'],
            90
        );
        $localScores = array_fill_keys(array_keys($providerScores), 35);

        [, , $calibration] = $this->invokePrivate('applyProviderScoreCalibration', [
            $providerScores,
            0,
            $localScores,
            [],
            false,
            $answer['answer'],
            $answer['question'],
            [],
        ]);

        $this->assertGreaterThanOrEqual(35, $calibration['provider_delta']);
        $this->assertSame('provider_score_above_lexical_reference', $calibration['comparison_note']);
        $this->assertSame([], $calibration['risk_flags']);
        $this->assertFalse($calibration['adjustment_applied']);

        $feedback = $this->invokePrivate('normalizeQuestionFeedback', [
            $this->v4FeedbackFor($answer, 90, 'directly_addressed'),
            $answer,
            [],
        ]);
        $feedback['score_calibration'] = $calibration;
        $quality = $this->invokePrivate('normalizedFeedbackQuality', [
            $feedback,
            $answer['answer'],
            $answer['question'],
        ]);

        $this->assertSame('provider_above_lexical_reference', $quality['calibration_status']);
        $this->assertGreaterThanOrEqual(95, $quality['reliability_percent']);
    }

    public function test_provider_scores_are_symmetrically_calibrated_without_erasing_moderate_uncertainty(): void
    {
        $answer = [
            'id' => 705,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I inspect the query plan, compare estimated and actual rows, check indexes and locks, time the query, and verify each change against the same workload.',
        ];
        $severelyLow = $this->v4FeedbackFor($answer, 0, 'not_addressed');
        foreach (['score', 'clarity_score', 'relevance_score', 'grammar_score', 'professionalism_score'] as $field) {
            $severelyLow[$field] = 0;
        }
        $profile = $this->invokePrivate('answerEvidenceProfile', [
            $answer['answer'],
            $answer['question'],
            false,
            $answer,
        ]);
        $this->assertFalse($this->invokePrivate('providerVisibleTextHasUnsupportedSpecificClaims', [
            $severelyLow['ai_feedback'],
            $answer,
        ]));
        $this->assertTrue($this->invokePrivate('feedbackHasAnswerSpecificCommentary', [
            $severelyLow['ai_feedback'],
            $severelyLow,
            $answer,
        ]));
        $this->assertTrue($this->invokePrivate('providerRelevanceIsPlausible', [
            $severelyLow,
            $answer,
            $profile,
        ]));

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [
            $severelyLow,
            $answer,
            [],
            true,
            'openai',
        ]);
        $calibration = $normalized['score_calibration'];

        $this->assertLessThanOrEqual(-35, $calibration['provider_delta']);
        $this->assertTrue($calibration['adjustment_applied']);
        $this->assertContains('provider_score_below_local_evidence_band', $calibration['risk_flags']);
        $this->assertGreaterThanOrEqual(
            max(0, $calibration['local_reference_score'] - 25),
            $calibration['calibrated_readiness_score']
        );
        $this->assertGreaterThan(0, $normalized['score']);
        $this->assertSame(80, $normalized['scoring_confidence']);
        $this->assertLessThan(95, $normalized['feedback_quality']['reliability_percent']);

        $moderateScore = max(0, $calibration['local_reference_score'] - 20);
        $moderatelyLow = $this->v4FeedbackFor(
            $answer,
            $moderateScore,
            $moderateScore >= 75 ? 'directly_addressed' : ($moderateScore >= 50 ? 'partially_addressed' : 'not_addressed')
        );
        foreach (['score', 'clarity_score', 'relevance_score', 'grammar_score', 'professionalism_score'] as $field) {
            $moderatelyLow[$field] = $moderateScore;
        }

        $moderate = $this->invokePrivate('normalizeQuestionFeedback', [
            $moderatelyLow,
            $answer,
            [],
            true,
            'openai',
        ]);

        $this->assertSame(-20, $moderate['score_calibration']['provider_delta']);
        $this->assertFalse($moderate['score_calibration']['adjustment_applied']);
        $this->assertNotContains('provider_score_below_local_evidence_band', $moderate['score_calibration']['risk_flags']);
        $this->assertSame($moderateScore, $moderate['score_calibration']['calibrated_readiness_score']);
    }

    public function test_provider_ai_feedback_is_saved_in_plain_words(): void
    {
        $answer = [
            'id' => 703,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare row estimates with actual rows, check indexes, and verify any change against the same workload.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $feedback['ai_feedback'] = 'For "'.$answer['question'].'", the exact answer evidence "'.$answer['answer'].'" is relevant evidence for the assessment rubric. The calibrated evaluation uses query plan and row estimates to explain relevance and professionalism.';

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);
        $savedFeedback = $normalized['ai_feedback'];
        $plainFeedback = strtolower($savedFeedback);

        $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
        $this->assertStringContainsString($answer['answer'], $savedFeedback);
        foreach (['assessment', 'rubric', 'calibrated', 'evaluation', 'criteria', 'professionalism', 'relevance'] as $hardWord) {
            $this->assertStringNotContainsString($hardWord, $plainFeedback);
        }
        $this->assertStringContainsString('score guide', $plainFeedback);
        $this->assertStringContainsString('answer match', $plainFeedback);
        $this->assertStringContainsString('tone', $plainFeedback);
    }

    public function test_fixed_provider_feedback_is_rejected_and_replaced_with_answer_specific_guidance(): void
    {
        $answer = [
            'id' => 704,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare row estimates with actual rows, check indexes, and verify any change against the same workload.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $feedback['ai_feedback'] = 'For "'.$answer['question'].'", the exact answer evidence "'.$answer['answer'].'" supports the score. The same feedback template explains the answer quality.';

        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$feedback],
        ], [$answer]]));

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('local_evidence', $normalized['evaluation_source']);
        $this->assertStringNotContainsString('same feedback template', strtolower($normalized['ai_feedback']));
        $this->assertStringContainsString('query plan', $normalized['ai_feedback']);
        $this->assertStringContainsString('Answer detail:', $normalized['ai_feedback']);
        $this->assertStringContainsString('Next step:', $normalized['ai_feedback']);
    }

    public function test_provider_feedback_that_claims_perfect_accuracy_is_rejected(): void
    {
        $answer = [
            'id' => 714,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare row estimates with actual rows, check indexes, and test the same workload again.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $feedback['ai_feedback'] = 'For "'.$answer['question'].'", the exact answer evidence "'.$answer['answer'].'" supports the score. This report is 100% accurate and guaranteed.';

        $this->assertFalse($this->invokePrivate('feedbackResponseIsComplete', [[
            'per_question_feedback' => [$feedback],
        ], [$answer]]));

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('local_evidence', $normalized['evaluation_source']);
        $this->assertStringNotContainsString('100% accurate', strtolower($normalized['ai_feedback']));
        $this->assertStringNotContainsString('guaranteed', strtolower($normalized['ai_feedback']));
        $this->assertTrue($normalized['feedback_quality']['checks']['perfect_accuracy_not_claimed']);
    }

    public function test_provider_visible_coaching_is_saved_in_simple_words(): void
    {
        $answer = [
            'id' => 715,
            'question_type' => 'Personal',
            'question' => 'What is your greatest strength?',
            'answer' => 'My strength is organizing release checklists and confirming each handoff before launch.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 88, 'directly_addressed');
        $feedback['coaching'] = [
            'keep' => 'Keep the checklist detail because it supports the strength assessment.',
            'improve' => 'Add the result so the strength criteria are clearer.',
            'impact' => 'The missing result makes it harder to judge how the checklist helped the launch.',
            'next_try' => 'Use the checklist example and explain the launch result.',
            'next_attempt_steps' => [
                'Name organizing as the strength.',
                'Connect the checklist to the launch result.',
            ],
            'success_check' => 'The retry meets the strength criteria when the result is clear.',
        ];

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, []]);

        $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
        $this->assertSame('Keep the checklist detail because it supports the strength check.', $normalized['provider_coaching']['keep']);
        $this->assertSame('Add the result so the strength points are clearer.', $normalized['provider_coaching']['improve']);
        $this->assertSame('The missing result makes it harder to judge how the checklist helped the launch.', $normalized['provider_coaching']['impact']);
        $this->assertSame('The retry meets the strength points when the result is clear.', $normalized['provider_coaching']['success_check']);
    }

    public function test_coaching_section_can_use_short_follow_on_steps_without_repeating_question_words(): void
    {
        $answer = [
            'id' => 7151,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare row estimates, and check indexes before changing the query.',
        ];
        $coaching = [
            'keep' => 'Keep the ordered steps you gave.',
            'improve' => 'Add why the first check matters.',
            'impact' => 'That helps the interviewer follow your reasoning.',
            'next_try' => 'Start with the query plan and explain why.',
            'next_attempt_steps' => [
                'Name the first diagnostic step.',
                'Explain what you would inspect next.',
            ],
            'success_check' => 'Your next try is easy to follow.',
        ];

        $validated = $this->invokePrivate('validatedProviderCoaching', [['coaching' => $coaching], $answer]);

        $this->assertNotEmpty($validated);
        $this->assertSame('Keep the ordered steps you gave.', $validated['keep']);

        $unrelated = [
            'keep' => 'Keep the clear part you shared.',
            'improve' => 'Add a useful detail next time.',
            'impact' => 'That helps the interviewer understand the response.',
            'next_try' => 'Give a clearer explanation next time.',
            'next_attempt_steps' => [
                'Start with your main point.',
                'Add another true detail next time.',
            ],
            'success_check' => 'Your next try is easy to follow.',
        ];
        $this->assertSame([], $this->invokePrivate('validatedProviderCoaching', [['coaching' => $unrelated], $answer]));
    }

    public function test_provider_feedback_does_not_need_to_repeat_the_full_question(): void
    {
        $answer = [
            'id' => 716,
            'question_type' => 'Technical',
            'question' => 'How would you diagnose a slow database query?',
            'answer' => 'I would inspect the query plan, compare row estimates with actual rows, check indexes, and test the same workload again.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 90, 'directly_addressed');
        $feedback['ai_feedback'] = 'The exact answer evidence "'.$answer['answer'].'" gives a direct diagnosis path. It names the query plan, row estimates, indexes, and retesting, so the interviewer can follow the troubleshooting order.';

        $errors = $this->invokePrivate('feedbackResponseValidationErrors', [[
            'per_question_feedback' => [$feedback],
        ], [$answer], false]);

        $this->assertNotContains('Feedback ID 716 does not cite question_focus verbatim.', $errors);
    }

    public function test_provider_output_is_repaired_instead_of_discarded_when_safe_scores_exist(): void
    {
        $answer = [
            'id' => 717,
            'question_type' => 'Behavioral',
            'question' => 'Tell me about a time you handled a difficult customer.',
            'answer' => 'In my previous role, I listened to an upset customer, apologized for the delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the quick update.',
        ];
        $feedback = $this->v4FeedbackFor($answer, 88, 'directly_addressed', true, 75);
        $feedback['question_focus'] = 'customer question';
        $feedback['evidence_quotes'] = ['not an exact answer quote'];
        $feedback['ai_feedback'] = 'The answer explains that you listened to an upset customer, checked the order status, coordinated with the delivery team, and the customer received the item the next day. That gives the interviewer a clear action and result for the customer issue.';
        $feedback['better_sample_answer'] = '';
        $feedback['follow_up_question'] = '';
        $feedback['coaching'] = [
            'keep' => 'Good answer.',
            'improve' => 'Add more details.',
            'impact' => 'Try again.',
            'next_try' => 'Be more specific.',
            'next_attempt_steps' => ['Add more detail.'],
            'success_check' => 'Good answer.',
        ];

        $normalized = $this->invokePrivate('normalizeQuestionFeedback', [$feedback, $answer, [], true, 'openai']);

        $this->assertSame('ai_evidence_validated', $normalized['evaluation_source']);
        $this->assertSame($answer['question'], $normalized['question_focus']);
        $this->assertNotEmpty($normalized['evidence_quotes']);
        $this->assertStringContainsString('listened to an upset customer', $normalized['evidence_quotes'][0]);
        $this->assertSame([], $normalized['provider_coaching']);
        $this->assertSame('', $normalized['better_sample_answer']);
        $this->assertSame('none', $normalized['better_sample_answer_source']);
        $this->assertNotSame('', $normalized['follow_up_question']);
    }

    public function test_local_feedback_changes_with_the_users_actual_answer_details(): void
    {
        $question = 'Tell me about a time you improved a support process.';
        $answers = [
            [
                'id' => 705,
                'question_type' => 'Behavioral',
                'question' => $question,
                'answer' => 'I reviewed the ticket queue, found repeated login issues, updated the help guide, trained two teammates, and reduced repeat tickets by 30%.',
            ],
            [
                'id' => 706,
                'question_type' => 'Behavioral',
                'question' => $question,
                'answer' => 'We coordinated on the support process and tried to make it better for customers.',
            ],
        ];

        $normalized = $this->invokePrivate('normalizeFeedbackResponse', [[], $answers, []]);
        $strong = $normalized['per_question_feedback'][0]['ai_feedback'];
        $weak = $normalized['per_question_feedback'][1]['ai_feedback'];

        $this->assertNotSame($strong, $weak);
        $this->assertStringContainsString('reduced repeat tickets by 30%', $strong);
        $this->assertStringContainsString('what you did yourself', $strong);
        $this->assertStringContainsString('a number', $strong);
        $this->assertStringContainsString('team action', $weak);
        $this->assertStringContainsString('did not clearly say what you did', $weak);
    }

    public function test_voice_and_unedited_hybrid_transcripts_receive_neutral_formatting_credit(): void
    {
        $question = 'Tell me about a time you improved a support process.';
        $formatted = "I reviewed the support queue and identified repeated login requests. I updated the troubleshooting guide and trained two teammates. I checked the next week's tickets and confirmed the new steps reduced repeated requests.";
        $unformatted = "i reviewed the support queue and identified repeated login requests i updated the troubleshooting guide and trained two teammates i checked the next week's tickets and confirmed the new steps reduced repeated requests";
        $answers = [
            [
                'id' => 801,
                'question_type' => 'Behavioral',
                'question' => $question,
                'answer' => $formatted,
                'response_mode' => 'voice',
                'uses_asr_transcript' => true,
            ],
            [
                'id' => 802,
                'question_type' => 'Behavioral',
                'question' => $question,
                'answer' => $unformatted,
                'response_mode' => 'voice',
                'uses_asr_transcript' => true,
            ],
            [
                'id' => 803,
                'question_type' => 'Behavioral',
                'question' => $question,
                'answer' => $formatted,
                'response_mode' => 'hybrid',
                'voice_duration' => 24,
                'uses_asr_transcript' => true,
            ],
            [
                'id' => 804,
                'question_type' => 'Behavioral',
                'question' => $question,
                'answer' => $unformatted,
                'response_mode' => 'hybrid',
                'voice_duration' => 24,
                'uses_asr_transcript' => true,
            ],
        ];

        $normalized = array_map(
            fn (array $answer): array => $this->invokePrivate('normalizeQuestionFeedback', [[], $answer, []]),
            $answers
        );
        $grammarScores = array_column($normalized, 'grammar_score');
        $clarityScores = array_column($normalized, 'clarity_score');
        $overallScores = array_column($normalized, 'score');

        $this->assertCount(1, array_unique($grammarScores));
        $this->assertCount(1, array_unique($clarityScores));
        $this->assertCount(1, array_unique($overallScores));
        foreach ($normalized as $item) {
            $this->assertTrue($item['uses_asr_transcript']);
            $this->assertTrue($item['score_calibration']['uses_asr_transcript']);
            $this->assertSame('neutral_midpoint', $item['score_calibration']['formatting_treatment']);
        }

        $profile = $this->invokePrivate('answerEvidenceProfile', [
            $formatted,
            $question,
            true,
            $answers[0],
        ]);
        $this->assertTrue($profile['uses_asr_transcript']);

        $localScores = $this->invokePrivate('localEvidenceScores', [$formatted, $question, true, $profile]);
        [, , $providerCalibration] = $this->invokePrivate('applyProviderScoreCalibration', [
            [
                'score' => 85,
                'clarity_score' => 85,
                'relevance_score' => 85,
                'grammar_score' => 85,
                'professionalism_score' => 85,
            ],
            75,
            $localScores,
            $profile,
            true,
            $formatted,
            $question,
            [],
        ]);
        $this->assertTrue($providerCalibration['uses_asr_transcript']);
        $this->assertSame('neutral_midpoint', $providerCalibration['formatting_treatment']);
    }

    public function test_typed_interview_answers_keep_observable_formatting_credit(): void
    {
        $question = 'Tell me about a time you improved a support process.';
        $formatted = "I reviewed the support queue and identified repeated login requests. I updated the troubleshooting guide and trained two teammates. I checked the next week's tickets and confirmed the new steps reduced repeated requests.";
        $unformatted = "i reviewed the support queue and identified repeated login requests i updated the troubleshooting guide and trained two teammates i checked the next week's tickets and confirmed the new steps reduced repeated requests";
        $base = [
            'question_type' => 'Behavioral',
            'question' => $question,
            'response_mode' => 'text',
            'uses_asr_transcript' => false,
        ];
        $formattedTyped = $this->invokePrivate('normalizeQuestionFeedback', [[], array_merge($base, [
            'id' => 805,
            'answer' => $formatted,
        ]), []]);
        $unformattedTyped = $this->invokePrivate('normalizeQuestionFeedback', [[], array_merge($base, [
            'id' => 806,
            'answer' => $unformatted,
        ]), []]);
        $asrMidpoint = $this->invokePrivate('normalizeQuestionFeedback', [[], array_merge($base, [
            'id' => 807,
            'answer' => $formatted,
            'response_mode' => 'voice',
            'uses_asr_transcript' => true,
        ]), []]);

        $this->assertSame(14, $formattedTyped['grammar_score'] - $unformattedTyped['grammar_score']);
        $this->assertSame(10, $formattedTyped['clarity_score'] - $unformattedTyped['clarity_score']);
        $this->assertSame(
            (int) (($formattedTyped['grammar_score'] + $unformattedTyped['grammar_score']) / 2),
            $asrMidpoint['grammar_score']
        );
        $this->assertSame(
            (int) (($formattedTyped['clarity_score'] + $unformattedTyped['clarity_score']) / 2),
            $asrMidpoint['clarity_score']
        );
        $this->assertFalse($formattedTyped['uses_asr_transcript']);
        $this->assertFalse($formattedTyped['score_calibration']['uses_asr_transcript']);
        $this->assertSame('typed_observable', $formattedTyped['score_calibration']['formatting_treatment']);
    }

    private function feedbackItem(
        int $id,
        int $score,
        int $clarity,
        int $relevance,
        int $grammar,
        int $professionalism,
        bool $starApplicable,
        int $starScore
    ): array {
        return [
            'id' => $id,
            'score' => $score,
            'clarity_score' => $clarity,
            'relevance_score' => $relevance,
            'grammar_score' => $grammar,
            'professionalism_score' => $professionalism,
            'star_applicable' => $starApplicable,
            'star_method_score' => $starScore,
            'ai_feedback' => 'The answer included specific evidence and identified both the action taken and the resulting outcome.',
            'better_sample_answer' => 'I explained the constraints, owned my action, and shared the measurable result from the work.',
            'follow_up_question' => 'What tradeoff had the largest effect on your decision?',
        ];
    }

    private function v4FeedbackFor(
        array $answer,
        int $relevance,
        string $alignment,
        bool $starApplicable = false,
        int $starScore = 0
    ): array {
        $answerText = (string) ($answer['answer'] ?? '');
        $question = (string) ($answer['question'] ?? '');
        $item = $this->feedbackItem(
            (int) $answer['id'],
            85,
            85,
            $relevance,
            85,
            85,
            $starApplicable,
            $starScore
        );
        $item['evidence_quotes'] = [$answerText];
        $item['question_focus'] = $question;
        $item['answer_alignment'] = $alignment;
        $item['missing_criteria'] = [];
        $focusTerms = implode(', ', array_slice(array_values(array_filter(
            preg_split('/[^a-z0-9]+/i', strtolower($question)) ?: [],
            fn (string $term): bool => strlen($term) > 3 && ! in_array($term, ['what', 'your', 'does', 'would', 'explain'], true)
        )), 0, 4));
        $focusTerms = $focusTerms !== '' ? $focusTerms : 'the exact prompt';
        $item['ai_feedback'] = 'For "'.$question.'", the exact answer evidence "'.$answerText.'" directly addressed this question. Question-specific focus terms: '.$focusTerms.'. This explains the score using only the evidence from this answer.';
        $item['better_sample_answer'] = $answerText.' I would keep this answer focused on the details I already gave. I would explain the true result clearly without adding unsupported facts.';
        $item['coaching'] = $this->coachingFor($answer, $answerText);

        return $item;
    }

    private function coachingFor(array $answer, ?string $quote = null): array
    {
        $question = (string) ($answer['question'] ?? 'this question');
        $answerText = (string) ($answer['answer'] ?? '');
        $quote = $quote ?: $answerText;
        $term = $this->firstUsefulTerm($question.' '.$answerText);

        return [
            'keep' => 'Keep the '.$term.' detail that already supports "'.$question.'".',
            'improve' => 'Add the missing '.$term.' result or limit for "'.$question.'".',
            'impact' => 'The '.$term.' detail helps explain the score, and the missing result limits what the interviewer can judge.',
            'next_try' => 'Answer "'.$question.'" by connecting '.$term.' to one clear next detail.',
            'next_attempt_steps' => [
                'Start by answering "'.$question.'" directly.',
                'Use "'.$quote.'" as the supporting detail.',
            ],
            'success_check' => 'The retry clearly links '.$term.' to "'.$question.'".',
        ];
    }

    private function firstUsefulTerm(string $text): string
    {
        preg_match_all('/[a-z][a-z0-9]+/i', $text, $matches);
        foreach ($matches[0] ?? [] as $term) {
            $term = strtolower($term);
            if (strlen($term) > 4 && ! in_array($term, ['about', 'answer', 'question', 'would', 'could', 'their'], true)) {
                return $term;
            }
        }

        return 'answer';
    }

    private function sessionFeedback(int $readiness, int $starScore, array $answers = []): array
    {
        $first = is_array($answers[0] ?? null) ? $answers[0] : [];
        $question = trim((string) ($first['question'] ?? 'the saved interview question'));
        $answer = trim((string) ($first['answer'] ?? 'the saved answer detail'));

        return [
            'overall_readiness_score' => $readiness,
            'star_method_score' => $starScore,
            'overall_summary' => 'Across the saved response to "'.$question.'", the candidate used "'.$answer.'" as specific answer evidence.',
            'strengths' => 'The saved answer "'.$answer.'" gives relevant detail for "'.$question.'".',
            'weaknesses' => 'The response to "'.$question.'" could explain one true limit from "'.$answer.'" more fully.',
            'improvement_suggestions' => 'Practice answering "'.$question.'" by organizing the saved details from "'.$answer.'".',
        ];
    }

    private function invokePrivate(string $method, array $arguments)
    {
        $reflection = new ReflectionMethod(AIService::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(null, $arguments);
    }
}
