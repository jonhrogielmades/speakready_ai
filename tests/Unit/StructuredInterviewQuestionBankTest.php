<?php

namespace Tests\Unit;

use App\Services\QuestionDatasetProvider;
use App\Services\StructuredInterviewQuestionBank;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StructuredInterviewQuestionBankTest extends TestCase
{
    public function test_practice_pack_covers_each_type_and_seniority_for_each_industry_with_sources_and_exemplars(): void
    {
        $dataset = StructuredInterviewQuestionBank::dataset();
        $questions = $dataset['questions'];

        $this->assertCount(27, $questions);
        $this->assertCount(27, array_unique(array_column($questions, 'question_text')));

        foreach (['Customer and Sales', 'IT and Digital', 'Healthcare'] as $industry) {
            foreach (['entry', 'mid', 'senior'] as $seniority) {
                foreach (['Behavioral', 'Situational', 'Technical'] as $type) {
                    $matches = array_values(array_filter($questions, fn (array $question): bool =>
                        $question['industry'] === $industry
                        && $question['seniority'] === $seniority
                        && $question['type'] === $type
                    ));
                    $this->assertCount(1, $matches, "{$industry} / {$seniority} / {$type}");
                    $this->assertNotEmpty($matches[0]['expected_guide']);
                    $this->assertNotEmpty($matches[0]['exemplar_answer']);
                    $this->assertNotEmpty($matches[0]['source_name']);
                    $this->assertStringStartsWith('https://', $matches[0]['source_url']);
                    $this->assertSame('curated_public_competency_practice', $matches[0]['source_type']);
                }
            }
        }
    }

    public function test_source_linked_pack_is_available_for_import_and_local_question_selection(): void
    {
        Storage::fake('datasets');
        $dataset = QuestionDatasetProvider::find('structured_public_competencies');

        $this->assertNotNull($dataset);
        $this->assertCount(27, QuestionDatasetProvider::preparedQuestions('structured_public_competencies'));

        $ranked = QuestionDatasetProvider::rankedQuestions(
            $dataset,
            'Software Engineer',
            'Hard',
            ['Technical'],
            5,
            [],
            'IT and Digital',
            'senior'
        );

        $this->assertCount(1, $ranked);
        $this->assertSame('curated_public_competency_practice', $ranked[0]['source_type']);
        $this->assertSame('senior', $ranked[0]['seniority']);
        $this->assertNotEmpty($ranked[0]['exemplar_answer']);
    }
}
