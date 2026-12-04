<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\Category;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\Setting;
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
        Setting::setVal('int_follow_up', true, 'interview', 'boolean');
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
            $content = str_contains($prompt, 'Create ONE spoken opening introduction')
                ? 'Hello, welcome to your Developer interview. Tell me about yourself.'
                : 'What checks did you use to validate the inventory API you built for the Developer role?';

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
        $opening = Question::where('interview_session_id', $session->id)->firstOrFail();
        $this->actingAs($user)
            ->withSession(['active_interview_id' => $session->id, 'active_interview_provider' => 'openai'])
            ->postJson(route('interview.chatReply'), [
                'session_id' => $session->id,
                'question_id' => $opening->id,
                'answer_text' => 'I built an inventory API in PHP for my capstone project and tested its endpoints.',
            ])
            ->assertOk()
            ->assertJsonPath('source_type', 'ai_generated');

        $followUpPrompt = collect($prompts)->first(fn (string $prompt): bool => str_contains($prompt, 'expert Interviewer conducting a realistic mock interview'));
        $this->assertIsString($followUpPrompt);
        $this->assertStringContainsString('Bachelor of Science in Computer Science', $followUpPrompt);
        $this->assertStringContainsString('untrusted data', $followUpPrompt);
    }
}
