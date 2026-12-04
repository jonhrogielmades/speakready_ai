<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\Category;
use App\Models\InterviewSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InterviewCvUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploaded_cv_education_reaches_interview_question_generation(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = Category::create([
            'title' => 'Job Interview', 'description' => 'Interview practice', 'status' => 'active', 'type' => 'core',
        ]);
        AiProvider::create([
            'name' => 'OpenAI', 'api_endpoint' => 'https://api.openai.com/v1/chat/completions/',
            'api_key' => Crypt::encryptString('test-openai-key'), 'status' => 'active', 'is_primary' => true,
        ]);

        $prompts = [];
        Http::fake(['api.openai.com/*' => function ($request) use (&$prompts) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            $prompts[] = $prompt;
            $content = str_contains($prompt, 'mock interview questions')
                ? json_encode(['questions' => [
                    'For the Developer role, how would you debug an intermittent API timeout?',
                    'For the Developer role, how would you test a database migration?',
                    'For the Developer role, how would you validate input handling in an API?',
                ]])
                : 'Hello, welcome to your Developer interview. Tell me about yourself.';

            return Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => $content]]]], 200);
        }]);

        $cv = UploadedFile::fake()->createWithContent('student-resume.txt', "Education\nBachelor of Science in Computer Science\nFar Eastern University\nProjects\nBuilt an inventory API in PHP");
        $this->actingAs($user)
            ->from(route('interview.setup'))
            ->post(route('interview.start'), [
                'category_id' => $category->id,
                'difficulty' => 'medium',
                'target_position' => 'Developer',
                'num_questions' => 3,
                'question_types' => ['Technical'],
                'response_mode' => 'text',
                'interviewer_avatar' => 'friendly_recruiter',
                'time_limit' => 0,
                'ai_provider' => 'openai',
                'resume_file' => $cv,
            ])
            ->assertRedirect(route('interview.session'));

        $session = InterviewSession::where('user_id', $user->id)->sole();
        $this->assertStringContainsString('Bachelor of Science in Computer Science', $session->resume_text);
        $this->assertTrue(collect($prompts)->contains(fn (string $prompt): bool => str_contains($prompt, 'Bachelor of Science in Computer Science')));
    }
}
