<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QuestionBankCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_identify_reusable_role_questions_and_edits_remove_reuse_eligibility(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Job Interview',
            'description' => 'Practice',
            'status' => 'active',
            'type' => 'core',
        ]);
        $question = Question::create([
            'category_id' => $category->id,
            'question_text' => 'How would you test a Developer API before deployment?',
            'difficulty' => 'medium',
            'type' => 'Technical',
            'status' => 'active',
            'industry' => 'IT and Digital',
            'seniority' => 'all',
            'source_name' => 'AI-generated interview question',
            'source_type' => 'ai_generated',
            'ai_provider' => 'openai',
            'target_position' => 'Developer',
            'position_key' => 'developer',
            'language_code' => 'en',
            'reuse_context_key' => str_repeat('a', 64),
            'is_reusable' => true,
        ]);

        $this->actingAs($admin)->get(route('admin.questions'))
            ->assertOk()
            ->assertSee('Role: Developer')
            ->assertSee('Reusable AI')
            ->assertSee('id="roleFilterInput"', false);
        $this->actingAs($admin)
            ->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1')
            ->get(route('admin.questions'))
            ->assertOk()
            ->assertSee('Role: Developer')
            ->assertSee('Reusable AI');

        $payload = [
            'category_id' => $category->id,
            'question_text' => $question->question_text,
            'difficulty' => 'Medium',
            'type' => 'Technical',
            'status' => 'inactive',
            'industry' => 'IT and Digital',
            'seniority' => 'all',
            'source_name' => 'AI-generated interview question',
            'source_type' => 'ai_generated',
        ];
        $this->actingAs($admin)->put(route('admin.questions.update', $question), $payload)
            ->assertRedirect();
        $this->assertTrue($question->fresh()->is_reusable);
        $this->assertSame('medium', $question->fresh()->difficulty);

        $payload['question_text'] = 'How would you validate a Developer API before deployment?';
        $payload['status'] = 'active';
        $this->actingAs($admin)->put(route('admin.questions.update', $question), $payload)
            ->assertRedirect();
        $this->assertFalse($question->fresh()->is_reusable);
    }

    public function test_admin_csv_import_and_export_preserve_catalog_metadata_and_exemplar(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Job Interview',
            'description' => 'Practice',
            'status' => 'active',
            'type' => 'core',
        ]);
        $csv = "Category ID,Question Text,Type,Difficulty,Industry,Seniority,Model Exemplar Answer\n"
            .$category->id.",Tell me about a time you resolved a difficult customer issue.,Behavioral,Medium,Customer and Sales,entry,I listened and confirmed the issue.\n";

        $this->actingAs($admin)->post(route('admin.questions.import'), [
            'file' => UploadedFile::fake()->createWithContent('catalog.csv', $csv),
        ])->assertRedirect(route('admin.questions'));

        $question = Question::query()->whereNull('interview_session_id')->firstOrFail();
        $this->assertSame('Customer and Sales', $question->industry);
        $this->assertSame('entry', $question->seniority);
        $this->assertSame('I listened and confirmed the issue.', $question->exemplar_answer);

        $export = $this->actingAs($admin)->get(route('admin.questions.export'));
        $export->assertOk();
        $this->assertStringContainsString('Model Exemplar Answer', $export->streamedContent());
        $this->assertStringContainsString('I listened and confirmed the issue.', $export->streamedContent());
    }

    public function test_admin_can_import_the_source_linked_practice_pack_without_duplicates(): void
    {
        Storage::fake('datasets');
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);

        $this->actingAs($admin)->post(route('admin.questions.import-dataset'), [
            'dataset' => 'structured_public_competencies',
        ])->assertRedirect(route('admin.questions'));

        $this->assertSame(27, Question::query()
            ->whereNull('interview_session_id')
            ->where('source_type', 'curated_public_competency_practice')
            ->count());
        $this->assertDatabaseHas('questions', [
            'industry' => 'Healthcare',
            'seniority' => 'senior',
            'type' => 'Technical',
            'source_type' => 'curated_public_competency_practice',
        ]);
        $this->actingAs($admin)->get(route('admin.questions'))
            ->assertOk()
            ->assertSee('Competency reference (question and answer written for practice)');

        $this->actingAs($admin)->post(route('admin.questions.import-dataset'), [
            'dataset' => 'structured_public_competencies',
        ])->assertRedirect(route('admin.questions'));

        $this->assertSame(27, Question::query()->where('source_type', 'curated_public_competency_practice')->count());
    }

    public function test_admin_local_question_generation_preserves_pack_metadata(): void
    {
        Storage::fake('datasets');
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Job Interview',
            'description' => 'Practice',
            'status' => 'active',
            'type' => 'core',
        ]);

        $response = $this->actingAs($admin)->postJson(route('admin.questions.ai-generate'), [
            'category_id' => $category->id,
            'position' => 'Software Engineer',
            'difficulty' => 'Hard',
            'ai_provider' => 'local',
            'dataset' => 'structured_public_competencies',
        ])->assertOk()->assertJsonPath('source_type', 'curated_public_competency_practice');

        $this->assertSame('IT and Digital', $response->json('industry'));
        $this->assertSame('senior', $response->json('seniority'));
        $this->assertNotEmpty($response->json('exemplar_answer'));
        $this->assertStringStartsWith('https://', $response->json('source_url'));
    }
}
