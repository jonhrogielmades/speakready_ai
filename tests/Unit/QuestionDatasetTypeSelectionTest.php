<?php

namespace Tests\Unit;

use App\Services\QuestionDatasetProvider;
use App\Services\QuestionBankMetadataService;
use Tests\TestCase;

class QuestionDatasetTypeSelectionTest extends TestCase
{
    public function test_each_selected_question_type_returns_only_that_type(): void
    {
        $dataset = $this->fourTypeDataset();

        foreach (['Behavioral', 'Situational', 'Technical', 'Personal'] as $type) {
            $matches = QuestionDatasetProvider::rankedQuestions($dataset, 'QA Engineer', 'Medium', [$type], 10);

            $this->assertCount(1, $matches, $type.' should have one matching question.');
            $this->assertSame($type, $matches[0]['type']);
        }
    }

    public function test_missing_selected_type_never_falls_back_to_another_type(): void
    {
        $dataset = $this->fourTypeDataset();
        $dataset['questions'] = array_values(array_filter(
            $dataset['questions'],
            fn (array $question): bool => $question['type'] === 'Behavioral'
        ));

        $this->assertSame([], QuestionDatasetProvider::rankedQuestions(
            $dataset,
            'QA Engineer',
            'Medium',
            ['Personal'],
            5
        ));
    }

    public function test_mixed_selection_keeps_only_requested_types_and_normalizes_case(): void
    {
        $dataset = $this->fourTypeDataset();
        $dataset['questions'][2]['type'] = 'technical';

        $matches = QuestionDatasetProvider::rankedQuestions(
            $dataset,
            'QA Engineer',
            'Medium',
            ['BEHAVIORAL', 'Technical'],
            10
        );

        $this->assertCount(2, $matches);
        $this->assertEqualsCanonicalizing(['Behavioral', 'Technical'], array_column($matches, 'type'));
    }

    public function test_catalog_filters_industry_and_seniority_and_preserves_exemplars(): void
    {
        $dataset = [
            'name' => 'Categorized test bank',
            'questions' => [
                ['question_text' => 'How did you diagnose a production defect?', 'type' => 'Behavioral', 'difficulty' => 'Hard', 'archive_roles' => ['Software Engineer'], 'seniority' => 'senior', 'exemplar_answer' => 'I traced the failure, fixed it, and verified the recovery.'],
                ['question_text' => 'How would you greet a new customer?', 'type' => 'Situational', 'difficulty' => 'Easy', 'archive_roles' => ['Customer Service Representative'], 'seniority' => 'entry'],
                ['question_text' => 'How would you review a software release?', 'type' => 'Technical', 'difficulty' => 'Medium', 'archive_roles' => ['Software Engineer'], 'seniority' => 'all'],
            ],
        ];

        $filtered = QuestionDatasetProvider::filterQuestions($dataset['questions'], 'IT and Digital', 'senior');
        $this->assertCount(2, $filtered);
        $this->assertSame('IT and Digital', $filtered[0]['industry']);
        $this->assertSame('senior', $filtered[0]['seniority']);
        $this->assertSame('I traced the failure, fixed it, and verified the recovery.', $filtered[0]['exemplar_answer']);
        $this->assertSame('all', $filtered[1]['seniority']);
        $this->assertCount(1, QuestionDatasetProvider::rankedQuestions($dataset, 'Software Engineer', 'Hard', ['Behavioral'], 5, [], 'IT and Digital', 'senior'));
        $this->assertSame('all', QuestionBankMetadataService::seniority(['difficulty' => 'Hard']));
    }

    private function fourTypeDataset(): array
    {
        return [
            'name' => 'Interview type test bank',
            'source_type' => 'test_bank',
            'questions' => [
                ['question_text' => 'Tell me about a time you found a software defect.', 'type' => 'Behavioral', 'difficulty' => 'Medium'],
                ['question_text' => 'What would you do if a release failed its final check?', 'type' => 'Situational', 'difficulty' => 'Medium'],
                ['question_text' => 'How would you isolate a failing API request?', 'type' => 'Technical', 'difficulty' => 'Medium'],
                ['question_text' => 'Why are you interested in this QA role?', 'type' => 'Personal', 'difficulty' => 'Medium'],
            ],
        ];
    }
}
