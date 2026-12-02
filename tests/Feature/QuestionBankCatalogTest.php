<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class QuestionBankCatalogTest extends TestCase
{
    use RefreshDatabase;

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
}
