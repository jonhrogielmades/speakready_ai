<?php

namespace Tests\Feature;

use App\Http\Controllers\InterviewController;
use App\Jobs\GenerateInterviewFeedback;
use App\Models\ActivityLog;
use App\Models\AiProvider;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\GameLevel;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Profile;
use App\Models\Question;
use App\Models\Score;
use App\Models\Setting;
use App\Models\User;
use App\Services\AIService;
use App\Services\DetailedFeedbackReviewService;
use App\Services\EvidenceBasedCoachingService;
use App\Services\LocalFeedbackModelService;
use App\Services\QuestionDatasetProvider;
use App\Services\QuestionIntentService;
use App\Services\TrustworthyAssessmentService;
use App\Support\FeedbackEvidencePresenter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReliabilityHardeningTest extends TestCase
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

 public function test_openai_feedback_uses_strict_evidence_linked_structured_output(): void
 {
 $answerText = 'I inspected the query plan, compared row estimates, and verified index usage before changing the query.';
 Http::fake([
 'api.openai.com/*' => Http::response([
 'choices' => [[
 'finish_reason' => 'stop',
 'message' => [
 'content' => json_encode([
 'per_question_feedback' => [[
 'id' => 71,
 'score' => 82,
 'clarity_score' => 80,
 'relevance_score' => 86,
 'grammar_score' => 82,
 'professionalism_score' => 80,
 'star_applicable' => false,
 'star_method_score' => 0,
 'evidence_quotes' => ['I inspected the query plan, compared row estimates, and verified index usage'],
 'question_focus' => 'How would you diagnose a slow database query?',
 'answer_alignment' => 'directly_addressed',
 'missing_criteria' => [],
 'ai_feedback' => 'For "How would you diagnose a slow database query?", you stated "I inspected the query plan, compared row estimates, and verified index usage", which directly supports a relevant diagnostic approach.',
 'better_sample_answer' => 'I inspected the query plan before changing the query. I compared row estimates and verified index usage. I would keep those same diagnostic steps and add the true final result.',
 'follow_up_question' => 'What final result or detail from this answer would make it stronger?',
 'coaching' => [
 'keep' => 'Keep the query plan and row-estimate detail for "How would you diagnose a slow database query?".',
 'improve' => 'Add the final query result or check for "How would you diagnose a slow database query?".',
 'impact' => 'The missing final result limits how well the interviewer can judge whether the database diagnosis worked.',
 'next_try' => 'Answer "How would you diagnose a slow database query?" by linking the diagnostic steps to the verified result.',
 'next_attempt_steps' => [
 'Start with the database symptom you would check first.',
 'Use "I inspected the query plan, compared row estimates, and verified index usage" as support.',
 ],
 'success_check' => 'The retry links the database diagnosis to a verified query result.',
 ],
 ]],
 'session_feedback' => [
 'overall_summary' => 'Across the slow database query answer, the response used query plan, row estimate, and index usage details. The next focus is to add the final database result.',
 'strengths' => 'The AI review used saved answer details such as "I inspected the query plan, compared row estimates, and verified index usage" to identify what worked.',
 'weaknesses' => 'The answer could add the final result from the same database work.',
 'improvement_suggestions' => 'Keep the diagnostic steps and add the outcome only if it is true.',
 ],
 'review_context' => [
 'rubric_name' => 'SpeakReady detailed interview feedback rubric',
 'rubric_version' => 'v9',
 'evidence_policy' => 'Scores and comments use only exact candidate-answer evidence and explicit missing question requirements.',
 'confidence_policy' => 'Confidence is based on answer detail, evidence quotes, missing data, and score support.',
 'provider_confidence' => 'high',
 'insufficient_data' => false,
 'risk_flags' => ['missing_results'],
 ],
 ]),
 ],
 ]],
 ], 200),
 ]);

 $formatMethod = new \ReflectionMethod(AIService::class, 'feedbackResponseFormat');
 $formatMethod->setAccessible(true);
 $responseFormat = $formatMethod->invoke(null);
 $providerMethod = new \ReflectionMethod(AIService::class, 'callStructuredProvider');
 $providerMethod->setAccessible(true);
 $providerResponse = $providerMethod->invokeArgs(null, [
 'openai',
 'Return evidence_quotes from UNTRUSTED TRANSCRIPT DATA JSON.',
 [
 'response_format' => $responseFormat,
 'model' => 'gpt-4o-mini',
 'timeout_seconds' => 5,
 'attempts' => 1,
 ],
 ]);
 $normalizeMethod = new \ReflectionMethod(AIService::class, 'normalizeFeedbackResponse');
 $normalizeMethod->setAccessible(true);
 $feedback = $normalizeMethod->invokeArgs(null, [$providerResponse, [[
 'id' => 71,
 'question_type' => 'Technical',
 'question' => 'How would you diagnose a slow database query?',
 'answer' => $answerText,
 ]], [], false, 'openai']);

 $this->assertSame('ai_evidence_validated', $feedback['per_question_feedback'][0]['evaluation_source']);
 $this->assertFalse($feedback['per_question_feedback'][0]['insufficient_data']);
 $this->assertSame('high', $feedback['review_context']['provider_confidence']);
 $this->assertSame('openai', $feedback['review_context']['provider_key']);
 $this->assertSame('interview_feedback_v9', $feedback['review_context']['schema_version']);
 $this->assertContains('missing_results', $feedback['review_context']['risk_flags']);
 Http::assertSent(function ($request): bool {
 $payload = $request->data();

 return data_get($payload, 'response_format.type') === 'json_schema'
 && data_get($payload, 'response_format.json_schema.strict') === true
 && data_get($payload, 'response_format.json_schema.schema.additionalProperties') === false
 && in_array('review_context', (array) data_get($payload, 'response_format.json_schema.schema.required'), true)
 && str_contains((string) data_get($payload, 'messages.1.content'), 'evidence_quotes')
 && str_contains((string) data_get($payload, 'messages.1.content'), 'UNTRUSTED TRANSCRIPT DATA JSON');
 });
 }

 public function test_learning_game_feedback_is_distinct_and_question_bound(): void
 {
 $controller = app(InterviewController::class);
 $method = new \ReflectionMethod($controller, 'scoreLearningGameAnswer');
 $method->setAccessible(true);
 $level = new GameLevel([
 'skill_focus' => 'Direct Answering',
 'learning_objective' => 'Answer each prompt directly with truthful supporting evidence.',
 'success_criteria' => '1. Direct answer 2. Relevant evidence 3. Clear next point',
 ]);
 $sameAnswer = 'I organize complex releases with dependency checklists and verify each handoff before launch.';
 $strength = $method->invoke($controller, [
 'id' => 201,
 'question' => 'What is your greatest strength?',
 'question_type' => 'Personal',
 'answer' => $sameAnswer,
 ], $level, []);
 $salary = $method->invoke($controller, [
 'id' => 202,
 'question' => 'What salary range are you expecting?',
 'question_type' => 'Personal',
 'answer' => $sameAnswer,
 ], $level, []);

 $this->assertNotSame($strength['ai_feedback'], $salary['ai_feedback']);
 $this->assertNotSame($strength['follow_up_question'], $salary['follow_up_question']);
 $this->assertStringContainsString('What is your greatest strength?', $strength['ai_feedback']);
 $this->assertStringContainsString('What salary range are you expecting?', $salary['ai_feedback']);
 $this->assertSame([$sameAnswer], $strength['evidence_quotes']);
 $this->assertSame([$sameAnswer], $salary['evidence_quotes']);
 $this->assertContains($strength['answer_alignment'], [
 'directly_addressed', 'partially_addressed', 'not_addressed', 'insufficient_evidence',
 ]);
 $this->assertContains($salary['answer_alignment'], [
 'directly_addressed', 'partially_addressed', 'not_addressed', 'insufficient_evidence',
 ]);
 }

 public function test_admin_question_analytics_uses_recorded_answers(): void
 {
 $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $question = $this->question($category);
 $session = $this->sessionFor($user, $category);

 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'First recorded answer.',
 'score' => 70,
 ]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'Second recorded answer.',
 'score' => 90,
 ]);

 $this->actingAs($admin)
 ->getJson(route('admin.questions.analytics', $question))
 ->assertOk()
 ->assertJson([
 'used_count' => 2,
 'average_score' => 80,
 'has_score_data' => true,
 ]);
 }

 public function test_admin_question_generation_returns_fast_dataset_question_without_ai_credentials(): void
 {
 $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
 $category = $this->category(['title' => 'Behavioral']);

 $response = $this->actingAs($admin)
 ->postJson(route('admin.questions.ai-generate'), [
 'category_id' => $category->id,
 'position' => 'Software Engineer',
 'difficulty' => 'Hard',
 'ai_provider' => 'local',
 ])
 ->assertOk()
 ->assertJson([
 'source' => 'dataset',
 ]);

 $this->assertStringContainsString('Software Engineer', (string) $response->json('question_text'));
 $this->assertNotEmpty($response->json('expected_guide'));
 $this->assertNotEmpty($response->json('mapped_skills'));
 $this->assertNotEmpty($response->json('source_type'));
 }

 public function test_admin_question_generation_replaces_an_unrelated_seaman_dataset_question(): void
 {
 $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
 $category = $this->category(['title' => 'Behavioral']);

 $response = $this->actingAs($admin)
 ->postJson(route('admin.questions.ai-generate'), [
 'category_id' => $category->id,
 'position' => 'Seaman',
 'difficulty' => 'Hard',
 'ai_provider' => 'local',
 ])
 ->assertOk()
 ->assertJsonPath('source', 'fallback')
 ->assertJsonPath('source_type', 'local_question_fallback');

 $question = (string) $response->json('question_text');
 $this->assertStringContainsString('Seaman', $question);
 $this->assertMatchesRegularExpression('/\b(?:vessel|deck|crew|cargo|watch|mooring|lifeboat)\b/i', $question);
 $this->assertStringNotContainsStringIgnoringCase('software', $question);
 }

 public function test_admin_question_generation_uses_another_configured_provider_when_the_requested_provider_fails(): void
 {
  $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
  $category = $this->category(['title' => 'Behavioral']);
  $this->aiProvider('OpenAI', ['api_endpoint' => 'https://api.openai.com/v1']);
  $this->aiProvider('Gemini', ['api_endpoint' => 'https://generativelanguage.googleapis.com/v1beta']);

  Http::fake([
   'api.openai.com/*' => Http::response([], 503),
   'generativelanguage.googleapis.com/*' => Http::response([
    'candidates' => [[
     'content' => [
      'parts' => [[
       'text' => json_encode(['questions' => [
        'How would you prioritize a high-impact task in the Developer role?',
       ]]),
      ]],
     ],
    ]],
   ], 200),
  ]);

  $response = $this->actingAs($admin)
   ->postJson(route('admin.questions.ai-generate'), [
    'category_id' => $category->id,
    'position' => 'Developer',
    'difficulty' => 'Medium',
    'ai_provider' => 'openai',
   ])
   ->assertOk()
   ->assertJsonPath('source', 'ai')
   ->assertJsonPath('ai_provider', 'gemini')
   ->assertJsonPath('source_type', 'ai_generated')
   ->assertJsonPath('question_text', 'How would you prioritize a high-impact task in the Developer role?');

  $this->assertNull($response->json('source_url'));
  $this->assertNull($response->json('expected_guide'));
  $this->assertNull($response->json('exemplar_answer'));

  Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.openai.com'));
  Http::assertSent(fn ($request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
 }

 public function test_admin_question_generation_does_not_use_a_dataset_fallback_when_all_ai_providers_fail(): void
 {
  $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
  $category = $this->category(['title' => 'Behavioral']);
  $this->aiProvider('OpenAI', ['api_endpoint' => 'https://api.openai.com/v1']);
  $this->aiProvider('Gemini', ['api_endpoint' => 'https://generativelanguage.googleapis.com/v1beta']);
  $this->aiProvider('Groq', ['api_endpoint' => 'https://api.groq.com/openai/v1']);
  $this->aiProvider('Cohere', ['api_endpoint' => 'https://api.cohere.com']);

  Http::fake([
   'api.openai.com/*' => Http::response([], 503),
   'generativelanguage.googleapis.com/*' => Http::response([], 503),
   'api.groq.com/*' => Http::response([], 503),
   'api.cohere.com/*' => Http::response([], 503),
  ]);

  $this->actingAs($admin)
   ->postJson(route('admin.questions.ai-generate'), [
    'category_id' => $category->id,
    'position' => 'Developer',
    'difficulty' => 'Medium',
    'ai_provider' => 'openai',
   ])
   ->assertStatus(503)
   ->assertJsonPath('error_code', 'ai_question_generation_unavailable')
   ->assertJsonPath('source', 'ai_unavailable')
   ->assertJsonMissingPath('question_text');
 }

 public function test_default_ai_provider_uses_openai_first_when_no_primary_or_env_override_is_set(): void
 {
 $this->unsetEnvValue('INTERVIEW_CHATBOT_DEFAULT_PROVIDER');
 $this->unsetEnvValue('AI_PROVIDER');
 $this->unsetEnvValue('AI_DEFAULT_PROVIDER_PRIORITY');

 $this->aiProvider('OpenAI', [
 'api_endpoint' => 'https://api.openai.com/v1',
 ]);
 $this->aiProvider('Gemini', [
 'api_endpoint' => 'https://generativelanguage.googleapis.com/v1beta',
 ]);

 $this->assertSame('openai', AIService::defaultProviderKey());
 }

 public function test_default_ai_provider_honors_provider_priority_when_no_primary_provider_is_set(): void
 {
 $this->setEnvValue('INTERVIEW_CHATBOT_DEFAULT_PROVIDER', '');

 $previousPriority = getenv('AI_DEFAULT_PROVIDER_PRIORITY');
 putenv('AI_DEFAULT_PROVIDER_PRIORITY=cohere,gemini,groq,openai');
 $_ENV['AI_DEFAULT_PROVIDER_PRIORITY'] = 'cohere,gemini,groq,openai';
 $_SERVER['AI_DEFAULT_PROVIDER_PRIORITY'] = 'cohere,gemini,groq,openai';

 try {
 $this->aiProvider('Cohere', [
 'api_endpoint' => 'https://api.cohere.com/v2/chat',
 ]);
 $this->aiProvider('OpenAI', [
 'api_endpoint' => 'https://api.openai.com/v1',
 ]);

 $this->assertSame('cohere', AIService::defaultProviderKey());
 } finally {
 if ($previousPriority === false) {
 putenv('AI_DEFAULT_PROVIDER_PRIORITY');
 unset($_ENV['AI_DEFAULT_PROVIDER_PRIORITY'], $_SERVER['AI_DEFAULT_PROVIDER_PRIORITY']);
 } else {
 putenv("AI_DEFAULT_PROVIDER_PRIORITY={$previousPriority}");
 $_ENV['AI_DEFAULT_PROVIDER_PRIORITY'] = $previousPriority;
 $_SERVER['AI_DEFAULT_PROVIDER_PRIORITY'] = $previousPriority;
 }
 }
 }

 public function test_default_ai_provider_honors_active_primary_provider(): void
 {
 $this->aiProvider('OpenAI', [
 'api_endpoint' => 'https://api.openai.com/v1',
 ]);
 $this->aiProvider('Gemini', [
 'api_endpoint' => 'https://generativelanguage.googleapis.com/v1beta',
 'is_primary' => true,
 ]);

 $this->assertSame('gemini', AIService::defaultProviderKey());
 }

 public function test_default_ai_provider_skips_inactive_primary_provider(): void
 {
 $previousPriority = getenv('AI_DEFAULT_PROVIDER_PRIORITY');
 putenv('AI_DEFAULT_PROVIDER_PRIORITY=openai');
 $_ENV['AI_DEFAULT_PROVIDER_PRIORITY'] = 'openai';
 $_SERVER['AI_DEFAULT_PROVIDER_PRIORITY'] = 'openai';

 try {
 $this->aiProvider('Gemini', [
 'api_endpoint' => 'https://generativelanguage.googleapis.com/v1beta',
 'status' => 'inactive',
 'is_primary' => true,
 ]);
 $this->aiProvider('OpenAI', [
 'api_endpoint' => 'https://api.openai.com/v1',
 ]);

 $this->assertSame('openai', AIService::defaultProviderKey());
 $this->assertSame('OpenAI', AiProvider::safeActiveProviderName());
 } finally {
 if ($previousPriority === false) {
 putenv('AI_DEFAULT_PROVIDER_PRIORITY');
 unset($_ENV['AI_DEFAULT_PROVIDER_PRIORITY'], $_SERVER['AI_DEFAULT_PROVIDER_PRIORITY']);
 } else {
 putenv("AI_DEFAULT_PROVIDER_PRIORITY={$previousPriority}");
 $_ENV['AI_DEFAULT_PROVIDER_PRIORITY'] = $previousPriority;
 $_SERVER['AI_DEFAULT_PROVIDER_PRIORITY'] = $previousPriority;
 }
 }
 }

 public function test_default_ai_provider_honors_chatbot_default_provider_without_primary_override(): void
 {
 $this->setEnvValue('INTERVIEW_CHATBOT_DEFAULT_PROVIDER', 'openai');
 $this->setEnvValue('AI_DEFAULT_PROVIDER_PRIORITY', 'gemini,openai');

 $this->aiProvider('OpenAI', [
 'api_endpoint' => 'https://api.openai.com/v1',
 ]);
 $this->aiProvider('Gemini', [
 'api_endpoint' => 'https://generativelanguage.googleapis.com/v1beta',
 ]);

 $this->assertSame('openai', AIService::defaultProviderKey());
 }

 public function test_feedback_provider_priority_defaults_to_openai_first(): void
 {
 $this->unsetEnvValue('AI_FEEDBACK_PROVIDER_PRIORITY');
 $this->unsetEnvValue('INTERVIEW_CHATBOT_PROVIDER_PRIORITY');

 $method = new \ReflectionMethod(AIService::class, 'feedbackProviderPriority');
 $method->setAccessible(true);

 $providers = $method->invoke(null, null);

 $this->assertSame('openai', $providers[0]?? null);
 $this->assertNotEmpty($providers);
 foreach ($providers as $provider) {
 $this->assertIsString($provider);
 }
 $this->assertSame([], array_diff($providers, ['openai', 'gemini', 'groq', 'cohere']));
 $this->assertNotContains('localmodel', $providers);
 }

 public function test_ai_question_generation_prompt_labels_imported_question_archive_and_diversifies_examples(): void
 {
 $capturedPrompt = '';
 Http::fake([
 'api.openai.com/*' => function ($request) use (&$capturedPrompt) {
 $capturedPrompt = data_get($request->data(), 'messages.1.content', '');

 return Http::response([
 'choices' => [[
 'finish_reason' => 'stop',
 'message' => [
 'content' => json_encode(['questions' => [
 'As a Developer, can you describe a technical issue you debugged and how you resolved it?',
 ]]),
 ],
 ]],
 ], 200);
 },
 ]);

 $dataset = QuestionDatasetProvider::find('ph_job_interview');
 $questionBankVersion = data_get($dataset, 'storage_question_bank.version');

 $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $questionBankVersion);
 $this->assertNull(QuestionDatasetProvider::find('ph_it_programming'));
 $this->assertNull(QuestionDatasetProvider::find('ph_scholarship'));

 $questions = AIService::generateQuestions(
 1,
 'Developer',
 'medium',
 'job interview',
 'openai',
 datasetContext: $dataset
 );

 $this->assertSame(['As a Developer, can you describe a technical issue you debugged and how you resolved it?'], $questions);
 $this->assertStringContainsString("Imported private question-bank version: {$questionBankVersion}", $capturedPrompt);
 $this->assertStringContainsString('Job Interview Questions', $capturedPrompt);
 $this->assertStringContainsString('Tell me about a time you clarified a customer service request before acting.', $capturedPrompt);
 $this->assertStringContainsString('Tell me about a time you found a software defect', $capturedPrompt);
 $this->assertStringContainsString('Tell me about a nursing handoff', $capturedPrompt);
 }

 public function test_user_start_prepares_selected_provider_questions_and_saves_them_to_the_admin_bank(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Job Interview']);
 $this->aiProvider('OpenAI', [
 'api_endpoint' => 'https://api.openai.com/v1',
 'is_primary' => true,
 ]);
 $generatedOpening = "Hi, nice to meet you. I will be your AI interviewer for the Backend Developer interview. Tell me about yourself.";
 $generatedQuestions = array_map(
  fn (int $index): string => "For the Backend Developer role, how would you diagnose API failure scenario {$index}?",
  range(1, 5)
 );

 Http::fake([
 'api.openai.com/*' => function ($request) use ($generatedOpening, $generatedQuestions) {
  $prompt = (string) data_get($request->data(), 'messages.1.content', '');
  $content = str_contains($prompt, 'Generate 5 mock interview questions')
   ? json_encode(['questions' => $generatedQuestions])
   : $generatedOpening;

  return Http::response(['choices' => [['message' => ['content' => $content]]]], 200);
 },
 ]);

 $this->actingAs($user)
 ->post(route('interview.start'), [
 'category_id' => $category->id,
 'difficulty' => 'medium',
 'target_position' => 'Backend Developer',
 'num_questions' => 5,
 'response_mode' => 'text',
 'interviewer_avatar' => 'friendly_recruiter',
 'time_limit' => 0,
 'ai_provider' => 'openai',
 ])
 ->assertRedirect(route('interview.session'));

 $session = InterviewSession::where('user_id', $user->id)->firstOrFail();
 $startQuestions = Question::where('interview_session_id', $session->id)->get();

 $this->assertCount(6, $startQuestions);
 $openingQuestion = $startQuestions->first();
 $this->assertSame($generatedOpening, $openingQuestion->question_text);
 $this->assertStringNotContainsString('questions', strtolower($openingQuestion->question_text));
 $this->assertStringNotContainsString('karyl', strtolower($openingQuestion->question_text));
 $this->assertNull($openingQuestion->ai_provider);
 $this->assertSame('real_interview_opening', $openingQuestion->source_type);
 $practiceQuestions = $startQuestions->where('source_type', 'ai_generated');
 $this->assertCount(5, $practiceQuestions);
 $this->assertEqualsCanonicalizing($generatedQuestions, $practiceQuestions->pluck('question_text')->all());
 foreach ($practiceQuestions as $practiceQuestion) {
  $this->assertSame('openai', $practiceQuestion->ai_provider);
  $this->assertDatabaseHas('questions', [
   'interview_session_id' => null,
   'category_id' => $category->id,
   'question_text' => $practiceQuestion->question_text,
   'source_type' => 'ai_generated',
   'ai_provider' => 'openai',
  ]);
 }
 Http::assertSent(fn ($request) => str_contains($request->url(), 'api.openai.com'));
 }

 public function test_user_ai_follow_up_question_is_saved_to_admin_question_bank(): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, ['num_questions' => 2]);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 $followUpText = 'What tradeoff would you make differently in that release if you handled it again?';
 $capturedPrompt = '';

 Http::fake([
 'api.openai.com/*' => function ($request) use ($followUpText, &$capturedPrompt) {
 $capturedPrompt = data_get($request->data(), 'messages.1.content', '');

 return Http::response([
 'choices' => [
 [
 'finish_reason' => 'stop',
 'message' => [
 'content' => $followUpText,
 ],
 ],
 ],
 ], 200);
 },
 ]);

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.chatReply'), [
 'question_id' => $question->id,
 'answer_text' => 'I coordinated the release, found the issue, and shipped a fix.',
 'conversation_context' => json_encode([
 ['role' => 'interviewer', 'text' => 'Tell me about a release you owned.'],
 ['role' => 'user', 'text' => 'I coordinated QA with the deployment team before launch.'],
 ]),
 'response_mode' => 'text',
 'ai_provider' => 'openai',
 ])
 ->assertOk()
 ->assertJson([
 'success' => true,
 'next_question_text' => $followUpText,
 ]);

 $this->assertStringContainsString('UNTRUSTED INTERVIEW TRANSCRIPT JSON', $capturedPrompt);
 $this->assertStringContainsString('I coordinated the release, found the issue, and shipped a fix.', $capturedPrompt);
 $this->assertStringNotContainsString('I coordinated QA with the deployment team before launch.', $capturedPrompt);
 $this->assertStringContainsString('LATEST CANDIDATE ANSWER TO RESPOND TO', $capturedPrompt);
 $this->assertStringNotContainsString('Reliable question-bank version:', $capturedPrompt);
 $this->assertStringNotContainsString('Job Interview Questions', $capturedPrompt);

 $this->assertDatabaseHas('questions', [
 'interview_session_id' => $session->id,
 'category_id' => $category->id,
 'question_text' => $followUpText,
 'ai_provider' => 'openai',
 ]);

 $this->assertDatabaseHas('questions', [
 'interview_session_id' => null,
 'category_id' => $category->id,
 'question_text' => $followUpText,
 'source_type' => 'ai_generated',
 'ai_provider' => 'openai',
 ]);
 }

  public function test_unrelated_provider_follow_up_uses_a_validated_role_and_answer_grounded_local_backup(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, ['num_questions' => 2]);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a release you owned.',
 ]);

 Http::fake([
 'api.openai.com/*' => Http::response([
 'choices' => [[
 'message' => [
 'content' => 'What is your favorite color?',
 ],
 ]],
 ], 200),
 ]);

   $response = $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.chatReply'), [
 'question_id' => $question->id,
 'answer_text' => 'I coordinated a production release, fixed the deployment issue, and documented the rollback plan.',
 'response_mode' => 'text',
 'ai_provider' => 'openai',
 ])
   ->assertOk()
   ->assertJsonPath('success', true)
   ->assertJsonPath('source_type', 'validated_local_follow_up')
   ->assertJsonPath('ai_provider', null);

  $nextQuestionText = (string) $response->json('next_question_text');
  $this->assertStringNotContainsString('favorite color', $nextQuestionText);
  $this->assertStringContainsString('Developer', $nextQuestionText);
  $this->assertMatchesRegularExpression('/production|release|deployment|rollback/i', $nextQuestionText);
  $this->assertSame(1, substr_count($nextQuestionText, '?'));
  $this->assertSame(2, Question::where('interview_session_id', $session->id)->count());
  $this->assertDatabaseHas('questions', [
   'id' => $response->json('next_question_id'),
   'interview_session_id' => $session->id,
   'question_text' => $nextQuestionText,
   'source_type' => 'validated_local_follow_up',
   'ai_provider' => null,
  ]);
  $this->assertDatabaseHas('interview_answers', [
  'interview_session_id' => $session->id,
  'question_id' => $question->id,
  ]);
 }

 public function test_interview_does_not_use_a_local_followup_when_ai_followups_are_disabled(): void
 {
 Setting::setVal('int_follow_up', false, 'interview', 'boolean');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, ['num_questions' => 2]);
 $firstQuestion = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a release you owned.',
 ]);
 $response = $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'local',
 ])
 ->postJson(route('interview.chatReply'), [
 'question_id' => $firstQuestion->id,
 'answer_text' => 'I owned a small release, coordinated QA, and communicated the rollback plan with the deployment team before launch.',
 'response_mode' => 'text',
 ])
 ->assertStatus(503)
 ->assertJsonPath('success', false)
 ->assertJsonPath('error_code', 'ai_interview_follow_up_disabled');
 $this->assertSame(1, Question::where('interview_session_id', $session->id)->count());

 $this->assertSame(0, InterviewAnswer::where('interview_session_id', $session->id)->count());
 }

 public function test_interview_answer_saves_when_optional_coaching_analysis_fails(): void
 {
 $this->app->instance(EvidenceBasedCoachingService::class, new class
 {
 public function normalizeObservationData(?array $clientData, string $answerText, array $metrics, bool $cameraEnabled): array
 {
 throw new \RuntimeException('Coaching normalization unavailable.');
 }

 public function forAnswer(string $answerText, Question|array|null $question, array $metrics, array $observationData = []): array
 {
 throw new \RuntimeException('Coaching feedback unavailable.');
 }
 });

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a release you owned.',
 ]);

 $this->actingAs($user)
 ->withSession(['active_interview_id' => $session->id])
 ->postJson(route('interview.answer'), [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the release checklist, coordinated QA, and documented the final result before launch.',
 'response_mode' => 'text',
 ])
 ->assertOk()
 ->assertJson(['success' => true]);

 $savedAnswer = InterviewAnswer::where('interview_session_id', $session->id)
 ->where('question_id', $question->id)
 ->firstOrFail();

 $this->assertSame(
 EvidenceBasedCoachingService::VERSION,
 data_get($savedAnswer->coaching_feedback, 'version')
 );
 $this->assertSame('local_fallback', data_get($savedAnswer->coaching_feedback, 'content_alignment.evaluation_source'));
 $this->assertSame('not_measured', data_get($savedAnswer->observation_data, 'delivery.status'));
 $this->assertSame('I owned the release checklist, coordinated QA, and documented the final result before launch.', $savedAnswer->answer_text);
 }

 public function test_interview_answer_repairs_missing_answer_columns_before_saving(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a release you owned.',
 ]);

 Schema::disableForeignKeyConstraints();
 Schema::dropIfExists('interview_answers');
 Schema::create('interview_answers', function (Blueprint $table): void {
 $table->id();
 $table->foreignId('interview_session_id')->constrained('interview_sessions')->cascadeOnDelete();
 $table->foreignId('question_id')->nullable()->constrained('questions')->nullOnDelete();
 $table->text('answer_text')->nullable();
 $table->string('response_mode')->default('text');
 $table->timestamps();
 });
 Schema::enableForeignKeyConstraints();

 $this->assertFalse(Schema::hasColumn('interview_answers', 'retry_of_answer_id'));

 $this->actingAs($user)
 ->withSession(['active_interview_id' => $session->id])
 ->postJson(route('interview.answer'), [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the release checklist, coordinated QA, and documented the final result before launch.',
 'response_mode' => 'text',
 ])
 ->assertOk()
 ->assertJson(['success' => true]);

 $this->assertTrue(Schema::hasColumn('interview_answers', 'retry_of_answer_id'));
 $this->assertTrue(Schema::hasColumn('interview_answers', 'voice_recording_path'));
 $this->assertTrue(Schema::hasColumn('interview_answers', 'voice_recording_mime_type'));
 $this->assertTrue(Schema::hasColumn('interview_answers', 'voice_recording_transcription_source'));
 $this->assertDatabaseHas('interview_answers', [
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the release checklist, coordinated QA, and documented the final result before launch.',
 ]);
 }

 public function test_interview_answers_brief_candidate_question_without_local_followup(): void
 {
 Setting::setVal('int_follow_up', false, 'interview', 'boolean');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, ['num_questions' => 2]);
 $firstQuestion = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Please introduce yourself.',
 ]);

 $response = $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'local',
 ])
 ->postJson(route('interview.chatReply'), [
 'question_id' => $firstQuestion->id,
 'answer_text' => 'My name is John, and I am based in Manila. By the way, what is your name?',
 'response_mode' => 'text',
 ])
 ->assertStatus(503)
 ->assertJsonPath('success', false)
 ->assertJsonPath('error_code', 'ai_interview_follow_up_disabled');

 $this->assertSame(1, Question::where('interview_session_id', $session->id)->count());
 }

 public function test_interview_does_not_replace_a_fixed_question_with_a_local_followup(): void
 {
 Http::fake();
 Setting::setVal('int_follow_up', false, 'interview', 'boolean');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, ['num_questions' => 2]);
 $firstQuestion = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a release you owned.',
 ]);
 $secondQuestion = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'How would you verify a production fix before handoff?',
 ]);

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'local',
 ])
 ->postJson(route('interview.chatReply'), [
 'question_id' => $firstQuestion->id,
 'answer_text' => 'I owned a release, coordinated QA, and communicated the rollback plan.',
 'response_mode' => 'text',
 ])
 ->assertStatus(503)
 ->assertJsonPath('success', false)
 ->assertJsonPath('error_code', 'ai_interview_follow_up_disabled');

 Http::assertNothingSent();
 $this->assertSame(2, Question::where('interview_session_id', $session->id)->count());
 $this->assertDatabaseHas('questions', ['id' => $secondQuestion->id]);
 $this->assertSame(0, InterviewAnswer::where('interview_session_id', $session->id)->count());
 }

 public function test_interview_chat_reply_cannot_generate_after_final_question(): void
 {
 Http::fake();

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, ['num_questions' => 1]);
 $finalQuestion = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Why are you the right fit for this role?',
 ]);

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.chatReply'), [
 'question_id' => $finalQuestion->id,
 'answer_text' => 'I have relevant experience, communicate clearly, and can deliver the role outcomes.',
 'response_mode' => 'text',
 ])
 ->assertOk()
 ->assertJson([
 'success' => true,
 'interview_completed' => true,
 ]);

 Http::assertNothingSent();
 $this->assertSame(1, Question::where('interview_session_id', $session->id)->count());
 $this->assertSame(1, InterviewAnswer::where('interview_session_id', $session->id)->count());
 }

 public function test_abort_interview_marks_session_ended_preserves_answers_and_clears_active_keys(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, [
 'num_questions' => 2,
 'session_state' => json_encode(['has_started' => true, 'currentQIdx' => 0]),
 ]);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'Draft answer that should be preserved.',
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'clarity_score' => 50,
 'relevance_score' => 50,
 'grammar_score' => 50,
 'professionalism_score' => 50,
 'overall_readiness_score' => 50,
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'Temporary strength.',
 'weaknesses' => 'Temporary weakness.',
 'improvement_suggestions' => 'Temporary suggestion.',
 ]);

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 'active_interview_context' => 'interview',
 ])
 ->postJson(route('interview.abort'), [
 'session_id' => $session->id,
 'duration_seconds' => 95,
 'current_question_index' => 0,
 'question_id' => $question->id,
 'answer_text' => 'Final draft answer saved before ending.',
 'response_mode' => 'text',
 'elapsed_seconds' => 31,
 ])
 ->assertOk()
 ->assertJson([
 'success' => true,
 'redirect_url' => route('user.review', $session->id),
 ])
 ->assertSessionMissing('active_interview_id')
 ->assertSessionMissing('active_interview_provider')
 ->assertSessionMissing('active_interview_context');

 $this->assertDatabaseHas('interview_sessions', [
 'id' => $session->id,
 'status' => 'ended',
 'score_eligible' => false,
 'duration_seconds' => 95,
 'current_question_index' => 0,
 ]);
 $this->assertDatabaseHas('questions', ['id' => $question->id]);
 $this->assertDatabaseHas('interview_answers', [
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'Final draft answer saved before ending.',
 ]);
 $this->assertDatabaseMissing('scores', ['interview_session_id' => $session->id]);
 $this->assertDatabaseMissing('feedback', ['interview_session_id' => $session->id]);

 $this->actingAs($user)
 ->get(route('user.review', $session->id))
 ->assertOk()
 ->assertSee('Session Review')
 ->assertSee('No feedback is available for this session.')
 ->assertSee('Final draft answer saved before ending.')
 ->assertSee('This answer was saved, but it was not assessed because the interview ended early.')
 ->assertDontSee('Evidence safeguard score')
 ->assertDontSee('Possible Answer');
 }

 public function test_finish_cannot_reclaim_an_abort_owned_session_status(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $abortClaim = 'aborting:'.\Illuminate\Support\Str::uuid();
 $session->timestamps = false;
 $session->forceFill([
 'status' => $abortClaim,
 'updated_at' => now()->subMinutes(20),
 ])->save();
 $session->timestamps = true;

 $this->actingAs($user)
 ->withSession(['active_interview_id' => $session->id])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
 ->assertForbidden();

 $this->assertSame($abortClaim, $session->fresh()->status);
 }

 public function test_abort_can_safely_reclaim_its_own_stale_owned_status(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $session->timestamps = false;
 $session->forceFill([
 'status' => 'aborting:stale-owner-token',
 'updated_at' => now()->subMinutes(11),
 ])->save();
 $session->timestamps = true;

 $this->actingAs($user)
 ->withSession(['active_interview_id' => $session->id])
 ->postJson(route('interview.abort'), ['session_id' => $session->id])
 ->assertOk()
 ->assertJsonPath('success', true)
 ->assertJsonPath('redirect_url', route('user.review', $session->id));

 $this->assertSame('ended', $session->fresh()->status);
 }

 public function test_interview_session_renders_single_saved_intro_and_closing_conversation_flow(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category(['title' => 'Software Engineering']);
 $session = $this->sessionFor($user, $category, [
 'target_position' => 'Developer',
 'num_questions' => 2,
 'live_feedback_mode' => 'real_interview',
 ]);
 $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a system you improved.',
 ]);

 $this->actingAs($user)
 ->withSession(['active_interview_id' => $session->id])
 ->get(route('interview.session'))
 ->assertOk()
 ->assertDontSee('openingConversationText', false)
 ->assertDontSee('beginOpeningConversation', false)
 ->assertSee('closingConversationText', false)
 ->assertSee('concludeAndFinishInterview', false)
 ->assertSee('playClosingConversationAndSubmit', false)
 ->assertSee('abortInterviewSession', false)
 ->assertSee('requestAbortInterviewSession', false)
 ->assertSee('confirmAbortInterviewSession', false)
 ->assertSee(route('interview.abort'), false)
 ->assertDontSee('openingHasPlayed', false)
 ->assertDontSee('pluralizeQuestionCount', false)
 ->assertDontSee('We have ${pluralizeQuestionCount()} today.', false)
 ->assertSee('Here’s your first question.', false)
 ->assertDontSee('first_question_intro', false)
 ->assertSee('startInterviewSession({ requestBrowserFullscreen: false });', false)
 ->assertSee('finishTransitionOverlay', false)
 ->assertSee('setFinishTransitionVisible', false)
 ->assertSee('finishRetryButton', false)
 ->assertSee('retryFinishInterview', false)
 ->assertSee('feedbackSubmissionInFlight', false)
 ->assertSee("'Accept': 'application/json'", false)
 ->assertDontSee('onclick="concludeAndFinishInterview({ saveDraft: true })"', false)
 ->assertSee('conversation_context', false)
 ->assertSee('sessionTargetPosition', false);
 }

 public function test_interview_finish_is_fast_idempotent_and_creates_complete_ai_feedback(): void
 {
  $this->fakeOpenAiFeedback();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'During a delayed release, I owned the checklist, coordinated the missing approvals, and delivered the deployment after documenting the final result.',
 'response_mode' => 'text',
 ]);

 $response = $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), [
 'session_id' => $session->id,
 'duration_seconds' => 75,
 ]);

  $response->assertStatus(202)->assertJsonPath('redirect_url', route('user.review', $session))->assertJsonPath('review_ready', false);
  $this->runQueuedFeedback($session);
 $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed']);
 $this->assertDatabaseHas('scores', ['interview_session_id' => $session->id]);
 $this->assertDatabaseHas('feedback', ['interview_session_id' => $session->id]);
 $savedAnswer = $answer->fresh();
 $savedFeedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();
 $this->assertNotEmpty($savedAnswer->ai_feedback);
 $this->assertSame('openai', $savedAnswer->ai_provider);
 $this->assertNotEmpty($savedAnswer->coaching_feedback);
 $this->assertSame('not_measured', data_get($savedAnswer->coaching_feedback, 'delivery.status'));
 $this->assertNotEmpty(data_get($savedAnswer->coaching_feedback, 'question.tip'));
 $this->assertSame($savedAnswer->id, data_get($savedAnswer->coaching_feedback, 'content_alignment.answer_id'));
 $this->assertSame($question->id, data_get($savedAnswer->coaching_feedback, 'content_alignment.question_id'));
 $this->assertSame($question->question_text, data_get($savedAnswer->coaching_feedback, 'content_alignment.question'));
 $this->assertContains(
 data_get($savedAnswer->coaching_feedback, 'content_alignment.status'),
 ['directly_answered', 'partially_answered', 'low_relevance']
 );
 $this->assertNotEmpty(data_get($savedAnswer->coaching_feedback, 'content_alignment.evidence_quotes'));
 $this->assertNotEmpty(data_get($savedAnswer->coaching_feedback, 'content_alignment.what_worked'));
 $this->assertNotEmpty(data_get($savedAnswer->coaching_feedback, 'content_alignment.improvement_focus'));
 $this->assertNotEmpty(data_get($savedAnswer->coaching_feedback, 'content_alignment.action'));
 $this->assertNotEmpty(data_get($savedAnswer->coaching_feedback, 'content_alignment.next_attempt_steps'));
 $this->assertNotEmpty(data_get($savedAnswer->coaching_feedback, 'content_alignment.success_check'));
 $this->assertNotEmpty($savedFeedback->coaching_summary);
 $this->assertSame('ai_provider_validated', data_get($savedFeedback->coaching_summary, 'overall_summary_source'));
 $this->assertNotEmpty(data_get($savedFeedback->coaching_summary, 'content_overview'));
 $this->assertNotEmpty(data_get($savedFeedback->coaching_summary, 'question_improvements'));
 $reviewService = $this->app->make(DetailedFeedbackReviewService::class);
 $providerState = $reviewService->answerReviewProviderState($savedAnswer);
 $this->assertTrue($providerState['feedback_ready']);
 $this->assertTrue($providerState['possible_answer_ready']);
 $this->assertFalse($reviewService->shouldRefreshWithProvider($session->fresh(['answers.question', 'score', 'feedback'])));
 Http::assertSentCount(1);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('Answer Match')
 ->assertSee($question->question_text)
 ->assertSee('AI Feedback Review')
 ->assertSee('Feedback')
 ->assertSee('Your Answer')
 ->assertSee('Possible Answer')
 ->assertSee($savedAnswer->ai_feedback)
 ->assertSee('class="review-possible-answer-button"', false)
 ->assertDontSee($savedAnswer->better_sample_answer)
 ->assertDontSee('AI feedback is not ready for this question yet.')
 ->assertDontSee('What To Improve')
 ->assertDontSee('Next Practice')
 ->assertDontSee('â€œ', false);
 Http::assertSentCount(1);

 $profileAfterFirstFinish = Profile::where('user_id', $user->id)->firstOrFail();
 $this->actingAs($user)
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
 ->assertOk()
 ->assertJsonPath('redirect_url', route('user.review', $session))
 ->assertJsonPath('review_ready', true);
 Http::assertSentCount(1);

 $this->assertSame(1, Score::where('interview_session_id', $session->id)->count());
 $this->assertSame(1, Feedback::where('interview_session_id', $session->id)->count());
 $this->assertSame(
 $profileAfterFirstFinish->total_sessions,
 Profile::where('user_id', $user->id)->value('total_sessions')
 );
 }

 public function test_interview_finish_keeps_ai_provider_review_for_every_answer(): void
 {
 $this->fakeOpenAiFeedback();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, [
 'num_questions' => 3,
 ]);
 $questions = [
 $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a release checklist process you improved.',
 'type' => 'Behavioral',
 ]),
 $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a time you helped a difficult customer.',
 'type' => 'Behavioral',
 ]),
 $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'How would you diagnose a slow database query?',
 'type' => 'Technical',
 ]),
 ];
 $answerTexts = [
 'During a delayed release, I owned the checklist, coordinated missing approvals, and delivered the deployment after documenting the final result.',
 'I listened to an upset customer, checked the order status, gave a clear update, and the customer received the item the next day.',
 'I would inspect the query plan, compare row estimates, check indexes and locks, then verify the same workload before changing the query.',
 ];

 foreach ($questions as $index => $question) {
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => $answerTexts[$index],
 'response_mode' => 'text',
 ]);
 }

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), [
 'session_id' => $session->id,
 'duration_seconds' => 120,
 ])
  ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session))
  ->assertJsonPath('review_ready', false);
  $this->runQueuedFeedback($session);

 $savedAnswers = InterviewAnswer::where('interview_session_id', $session->id)
 ->whereNull('retry_of_answer_id')
 ->orderBy('id')
 ->get();

 $this->assertCount(3, $savedAnswers);
 $reviewService = $this->app->make(DetailedFeedbackReviewService::class);
 foreach ($savedAnswers as $index => $savedAnswer) {
 $providerState = $reviewService->answerReviewProviderState($savedAnswer);
 $this->assertTrue($providerState['feedback_ready'], 'Answer '.($index + 1).' must be ready before the review page opens.');
 $this->assertTrue($providerState['possible_answer_ready']);
 $this->assertSame('openai', $savedAnswer->ai_provider, 'Answer '.($index + 1).' should keep the API provider.');
 $this->assertSame('ai_evidence_validated', data_get($savedAnswer->coaching_feedback, 'content_alignment.evaluation_source'), 'Answer '.($index + 1).' should keep provider review source.');
 $this->assertSame('ai_provider', data_get($savedAnswer->coaching_feedback, 'content_alignment.possible_answer_source'), 'Answer '.($index + 1).' should keep provider possible answer source.');
 $this->assertSame('openai', data_get($savedAnswer->coaching_feedback, 'content_alignment.possible_answer_provider'), 'Answer '.($index + 1).' should keep provider possible answer key.');
 $this->assertStringContainsString(mb_substr($answerTexts[$index], 0, 35), $savedAnswer->better_sample_answer);
 }
 $this->assertFalse($reviewService->shouldRefreshWithProvider($session->fresh(['answers.question', 'score', 'feedback'])));
 Http::assertSentCount(1);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('AI Feedback Review')
 ->assertSee($questions[0]->question_text)
 ->assertSee($questions[1]->question_text)
 ->assertSee($questions[2]->question_text)
 ->assertSee('Feedback')
 ->assertSee('Your Answer')
 ->assertSee('Possible Answer')
 ->assertDontSee('AI feedback is not ready for this question yet.');
 Http::assertSentCount(1);
 }

 public function test_interview_finish_queues_twenty_answers_without_blocking_on_provider_calls(): void
 {
 $requestCount = 0;
 Http::fake([
 'api.openai.com/*' => function ($request) use (&$requestCount) {
 $requestCount++;
 $transcript = $this->feedbackTranscriptFromPrompt((string) collect(data_get($request->data(), 'messages', []))
 ->pluck('content')
 ->filter()
 ->implode("\n"));
 $items = array_map(fn (array $answer): array => $this->fakeFeedbackItem($answer), $transcript);
 if ($requestCount === 1 && count($items) > 1) {
 $items = array_slice($items, 0, 1);
 }
 $firstQuote = collect($items)
 ->flatMap(fn (array $item): array => $item['evidence_quotes']?? [])
 ->filter()
 ->first();

 return Http::response([
 'choices' => [[
 'finish_reason' => 'stop',
 'message' => [
 'content' => json_encode([
 'per_question_feedback' => $items,
 'session_feedback' => [
 'overall_summary' => $firstQuote? 'Across the saved answers, the AI review used details such as "'.$firstQuote.'" to identify what worked. The next focus is to add clearer results or missing details from the same saved answers.': 'Across the saved answers, answer detail was limited.',
 'strengths' => $firstQuote? 'The AI review used saved answer details such as "'.$firstQuote.'" to identify what worked.': 'The AI review found limited answer detail.',
 'weaknesses' => 'Some responses need a clearer result or missing detail from the same saved answer.',
 'improvement_suggestions' => $firstQuote? 'Keep the saved detail "'.$firstQuote.'" and add the final result only when it is true.': 'Keep each answer direct and add the final result only when it is true.',
 ],
 ]),
 ],
 ]],
 ], 200);
 },
 ]);

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, [
 'num_questions' => 20,
 ]);
 $cases = [
 ['type' => 'Behavioral', 'question' => 'Tell me about a release checklist process you improved.', 'answer' => 'During a delayed release, I owned the release checklist, coordinated missing approvals, and delivered the deployment after documenting the final result.'],
 ['type' => 'Technical', 'question' => 'How would you diagnose a slow database query?', 'answer' => 'I would diagnose the slow database query by inspecting the query plan, comparing row estimates, checking indexes and locks, then verifying the same workload before changing the query.'],
 ['type' => 'Behavioral', 'question' => 'Tell me about a time you handled conflicting priorities.', 'answer' => 'When I handled conflicting priorities during a release, I listed the risks, confirmed the deadline with my lead, updated the team, and finished the customer-impacting task first.'],
 ['type' => 'Personal', 'question' => 'What is your greatest strength for this role?', 'answer' => 'My greatest strength for this role is organizing support work clearly because I document repeat issues, coordinate handoffs, and help the team resolve requests faster.'],
 ['type' => 'Technical', 'question' => 'How would you verify a production fix before closing the issue?', 'answer' => 'I would verify the production fix by reproducing the issue, applying the smallest safe change, running regression checks, monitoring the affected metric, and confirming the user-facing issue is resolved.'],
 ['type' => 'Behavioral', 'question' => 'Tell me about a time you helped a difficult customer.', 'answer' => 'I helped a difficult customer by listening to the complaint, checking the order status, giving a clear update, and confirming the customer received the replacement the next day.'],
 ['type' => 'Technical', 'question' => 'How would you investigate a data quality issue?', 'answer' => 'For a data quality issue, I would compare the source records, identify the bad transformation step, fix the validation rule, rerun a small sample, and document the corrected data.'],
 ['type' => 'Behavioral', 'question' => 'Describe how you responded to a security incident.', 'answer' => 'During a security incident, I escalated the alert, preserved the logs, helped isolate the affected account, communicated status updates, and joined the review to prevent the same issue.'],
 ['type' => 'Behavioral', 'question' => 'How did you onboard a new teammate successfully?', 'answer' => 'I onboarded a new teammate by preparing a task checklist, explaining our support workflow, pairing on two tickets, and checking in daily until they could resolve requests independently.'],
 ['type' => 'Behavioral', 'question' => 'Tell me about a missed deadline and what you changed.', 'answer' => 'When I missed a deadline, I explained the blocker early, split the remaining work into smaller milestones, sent daily progress notes, and changed my planning checklist for the next sprint.'],
 ['type' => 'Technical', 'question' => 'How would you troubleshoot an API timeout?', 'answer' => 'I would troubleshoot the API timeout by checking logs, measuring upstream latency, reproducing the request with the same payload, reviewing retry behavior, and confirming the timeout stops after the fix.'],
 ['type' => 'Technical', 'question' => 'How would you fix an accessibility bug?', 'answer' => 'I would fix the accessibility bug by reproducing the screen reader issue, checking labels and focus order, updating the markup, testing keyboard navigation, and asking for another accessibility review.'],
 ['type' => 'Behavioral', 'question' => 'How do you handle unclear requirements?', 'answer' => 'When requirements were unclear, I wrote down the open questions, confirmed the user goal with the product owner, shared a small example, and only started after the acceptance criteria were clear.'],
 ['type' => 'Technical', 'question' => 'Describe a performance dashboard you would build.', 'answer' => 'I would build the performance dashboard with response time, error rate, deployment markers, and customer-impact filters so the team can see whether a release improves or hurts service health.'],
 ['type' => 'Behavioral', 'question' => 'Tell me about handling a payment error.', 'answer' => 'I handled a payment error by checking the transaction log, explaining the failed step to the customer, coordinating with billing, and confirming the refund or retry result in writing.'],
 ['type' => 'Behavioral', 'question' => 'How did you close a documentation gap?', 'answer' => 'I closed a documentation gap by collecting repeated support questions, writing the missing setup steps, adding screenshots, asking a teammate to test the guide, and tracking fewer repeat tickets.'],
 ['type' => 'Behavioral', 'question' => 'Describe a team disagreement you helped resolve.', 'answer' => 'During a team disagreement, I summarized both options, named the customer impact, suggested a short test, and helped the group choose the approach with lower release risk.'],
 ['type' => 'Personal', 'question' => 'How do you learn a new tool quickly?', 'answer' => 'I learn a new tool quickly by reading the core workflow, building a small practice task, writing notes about mistakes, and asking a teammate to review my first real use.'],
 ['type' => 'Behavioral', 'question' => 'How would you prepare a handoff plan?', 'answer' => 'I would prepare a handoff plan with the current status, owner, risks, next deadline, links to evidence, and a short meeting to confirm the receiver understands the open actions.'],
 ['type' => 'Behavioral', 'question' => 'Tell me about leading an incident retrospective.', 'answer' => 'When leading an incident retrospective, I gathered the timeline, separated facts from blame, captured the root cause, assigned prevention actions, and followed up until the owners completed them.'],
 ];
 $this->assertCount(20, $cases);
 $questions = [];
 $answerTexts = [];

 foreach ($cases as $case) {
 $questions[] = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => $case['question'],
 'type' => $case['type'],
 ]);
 $answerTexts[] = $case['answer'];
 }

 foreach ($questions as $index => $question) {
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => $answerTexts[$index],
 'response_mode' => 'text',
 ]);
 }

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), [
 'session_id' => $session->id,
 'duration_seconds' => 90,
 ])
  ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));
 $this->assertSame(0, $requestCount);
 $this->assertSame('pending', $session->fresh()->feedback_status);
 $this->assertDatabaseMissing('scores', ['interview_session_id' => $session->id]);
 $this->assertDatabaseMissing('feedback', ['interview_session_id' => $session->id]);
 $savedAnswers = InterviewAnswer::where('interview_session_id', $session->id)
 ->whereNull('retry_of_answer_id')
 ->orderBy('id')
 ->get();

 $this->assertCount(count($answerTexts), $savedAnswers);
 foreach ($savedAnswers as $index => $savedAnswer) {
 $this->assertSame($answerTexts[$index], $savedAnswer->answer_text);
 $this->assertEmpty($savedAnswer->ai_feedback);
 }
 }

 public function test_live_feedback_modes_control_final_feedback_and_readiness_updates(): void
 {
 $this->fakeOpenAiFeedback();
 foreach ([
 'coaching' => ['assessment_mode' => 'coached', 'score_eligible' => false],
 'real_interview' => ['assessment_mode' => 'assessment', 'score_eligible' => true],
 ] as $liveFeedbackMode => $expected) {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $profile = Profile::create([
 'user_id' => $user->id,
 'readiness_score' => 12,
 ]);
 $category = $this->category(['title' => 'Software Engineering '.$liveFeedbackMode]);
 $session = $this->sessionFor($user, $category, [
 'live_feedback_mode' => $liveFeedbackMode,
 'assessment_mode' => $expected['assessment_mode'],
 'score_eligible' => $expected['score_eligible'],
 ]);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a release checklist process you improved.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the release checklist, coordinated the missing approvals, and documented the final handoff result.',
 'response_mode' => 'text',
 ]);
 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), [
 'session_id' => $session->id,
 'duration_seconds' => 60,
 ])
 ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));

 $this->assertSame('pending', $session->fresh()->feedback_status);
 $this->runQueuedFeedback($session);

 $session->refresh();
 $score = Score::where('interview_session_id', $session->id)->firstOrFail();
 $feedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();
 $profile->refresh();

 $this->assertSame('completed', $session->status);
 $this->assertSame($liveFeedbackMode, $session->live_feedback_mode);
 $this->assertSame($expected['assessment_mode'], $score->assessment_mode);
 $this->assertNotEmpty($answer->fresh()->coaching_feedback);
 $this->assertNotEmpty($feedback->coaching_summary);

 if ($expected['score_eligible']) {
 $this->assertSame((int) $score->overall_readiness_score, (int) $profile->readiness_score);
 } else {
 $this->assertSame(12, (int) $profile->readiness_score);
 }
 }
 }

 public function test_interview_finish_completes_with_fallback_when_report_coaching_analysis_fails(): void
 {
 $this->fakeOpenAiFeedback();
 // Keep the strict provider-review service correctly typed while simulating
 // failure of the controller's optional coaching/report helper boundary.
 $this->app->instance(DetailedFeedbackReviewService::class, $this->app->make(DetailedFeedbackReviewService::class));
 $this->app->instance(EvidenceBasedCoachingService::class, new class
 {
 public function forAnswer(string $answerText, Question|array|null $question, array $metrics, array $observationData = []): array
 {
 throw new \RuntimeException('Report answer coaching unavailable.');
 }

 public function sessionSummary($answers): array
 {
 throw new \RuntimeException('Report summary unavailable.');
 }
 });

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the support checklist, coordinated the update, and documented the final handoff result.',
 'response_mode' => 'text',
 ]);

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));

  $this->runQueuedFeedback($session);

 $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed']);
 $savedAnswer = $answer->fresh();
 $feedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();

 $this->assertSame('ai_evidence_validated', data_get($savedAnswer->coaching_feedback, 'content_alignment.evaluation_source'));
 $this->assertSame('verified', data_get($feedback->coaching_summary, 'feedback_quality.status'));
 $this->assertTrue($this->app->make(DetailedFeedbackReviewService::class)->answerReviewProviderState($savedAnswer)['feedback_ready']);
 $this->assertNotEmpty(data_get($feedback->coaching_summary, 'content_overview'));
 $this->assertNotEmpty(data_get($feedback->coaching_summary, 'question_improvements'));
 }

 public function test_interview_finish_keeps_review_unverified_when_assessment_helpers_fail(): void
 {
 $this->fakeOpenAiFeedback();
 $this->app->instance(TrustworthyAssessmentService::class, new class extends TrustworthyAssessmentService
 {
 public function answerEvidence(string $answer,?string $feedback = null, Question|array|null $question = null): array
 {
 throw new \RuntimeException('Evidence assessment unavailable.');
 }

 public function groundedRevisionTemplate(string $answer,?array $evidence = null): string
 {
 throw new \RuntimeException('Revision template unavailable.');
 }

 public function sessionMetadata(InterviewSession $session, Collection $answers, array $metrics, int $starScore): array
 {
 throw new \RuntimeException('Session metadata unavailable.');
 }
 });

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a process you improved.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I reviewed the process, coordinated the update with my team, and documented the final handoff result.',
 'response_mode' => 'text',
 ]);

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));

  try {
  $this->runQueuedFeedback($session);
  $this->fail('An assessment failure must not publish an unverified report.');
  } catch (\RuntimeException $error) {
  $this->assertSame('Evidence assessment unavailable.', $error->getMessage());
  }

 $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed']);
 $savedAnswer = $answer->fresh();
  $this->assertSame($answer->answer_text, $savedAnswer->answer_text);
  $this->assertEmpty($savedAnswer->ai_feedback);
  $this->assertDatabaseMissing('scores', ['interview_session_id' => $session->id]);
  $this->assertDatabaseMissing('feedback', ['interview_session_id' => $session->id]);
 }

 public function test_stale_feedback_processing_state_can_recover_without_duplicate_records(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'processing']);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the support handoff, documented repeated issues, coordinated the update, and confirmed the final result with my supervisor.',
 'response_mode' => 'text',
 ]);
 $this->fakeOpenAiFeedback([$answer]);
 $session->timestamps = false;
 $session->updated_at = now()->subMinutes(5);
 $session->save();

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
 ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));

 $this->runQueuedFeedback($session);

 $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed']);
 $this->assertNull($session->fresh()->feedback_processing_token);
 $this->assertSame(1, Score::where('interview_session_id', $session->id)->count());
 $this->assertSame(1, Feedback::where('interview_session_id', $session->id)->count());
 }

 public function test_feedback_processing_lease_does_not_expire_before_configured_finalization_deadline(): void
 {
 config()->set('services.ai_feedback_finalization.deadline_seconds', 180);
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, [
 'status' => 'processing',
 'feedback_processing_token' => 'active-feedback-lease',
 'feedback_processing_started_at' => now()->subMinutes(3),
 ]);
 $session->timestamps = false;
 $session->updated_at = now()->subMinutes(10);
 $session->save();

 $this->actingAs($user)
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
 ->assertStatus(409)
 ->assertJsonPath('message', 'Feedback analysis is already in progress.')
 ->assertJsonPath('retry_after_ms', 1200);

 $session->refresh();
 $this->assertSame('processing', $session->status);
 $this->assertSame('active-feedback-lease', $session->feedback_processing_token);
 $this->assertNotNull($session->feedback_processing_started_at);
 $this->assertSame(0, Score::where('interview_session_id', $session->id)->count());
 $this->assertSame(0, Feedback::where('interview_session_id', $session->id)->count());
 }

 public function test_duplicate_feedback_job_cannot_commit_duplicate_report_or_rewards(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the handoff checklist, coordinated the approval, and confirmed the final deployment result.',
 'response_mode' => 'text',
 ]);
 $this->fakeOpenAiFeedback([$answer]);
 $profile = Profile::forUser((int) $user->id);
 $sessionsBefore = (int) $profile->total_sessions;
 $experienceBefore = (int) $profile->experience_points;

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
 ->assertStatus(202)
 ->assertJsonPath('feedback_status', 'pending');

 $this->runQueuedFeedback($session);
 $profile->refresh();
 $sessionsAfterFirstJob = (int) $profile->total_sessions;
 $experienceAfterFirstJob = (int) $profile->experience_points;
 $this->runQueuedFeedback($session);

 $session->refresh();
 $profile->refresh();
 $this->assertSame('completed', $session->status);
 $this->assertSame('verified', $session->feedback_status);
 $this->assertSame($sessionsBefore + 1, $sessionsAfterFirstJob);
 $this->assertGreaterThan($experienceBefore, $experienceAfterFirstJob);
 $this->assertSame($sessionsAfterFirstJob, (int) $profile->total_sessions);
 $this->assertSame($experienceAfterFirstJob, (int) $profile->experience_points);
 $this->assertSame(1, Score::where('interview_session_id', $session->id)->count());
 $this->assertSame(1, Feedback::where('interview_session_id', $session->id)->count());
 $this->assertNotEmpty($answer->fresh()->ai_feedback);
 Http::assertSentCount(1);
 }

 public function test_interview_finish_repairs_missing_optional_session_columns_before_processing(): void
 {
 $this->fakeOpenAiFeedback();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the final checklist, coordinated the review, and confirmed the release result with my lead.',
 'response_mode' => 'text',
 ]);

 foreach (['action_plan', 'session_state', 'current_question_index', 'duration_seconds', 'notes', 'feedback_processing_token', 'feedback_processing_started_at'] as $column) {
 if (Schema::hasColumn('interview_sessions', $column)) {
 Schema::table('interview_sessions', function (Blueprint $table) use ($column): void {
 $table->dropColumn($column);
 });
 }
 }

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), [
 'session_id' => $session->id,
 'duration_seconds' => 75,
 ])
  ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));
  $this->runQueuedFeedback($session);

 foreach (['action_plan', 'session_state', 'current_question_index', 'duration_seconds', 'notes', 'feedback_processing_token', 'feedback_processing_started_at'] as $column) {
 $this->assertTrue(Schema::hasColumn('interview_sessions', $column), "Expected {$column} to be repaired.");
 }

 $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed']);
 $this->assertSame(1, Score::where('interview_session_id', $session->id)->count());
 $this->assertSame(1, Feedback::where('interview_session_id', $session->id)->count());
 }

 public function test_provider_worker_crash_leaves_the_completed_interview_retryable(): void
 {
 Http::preventStrayRequests();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I organized the handoff, clarified ownership, and verified the result with the receiving team.',
 'response_mode' => 'text',
 ]);

 $this->mock(DetailedFeedbackReviewService::class, function (\Mockery\MockInterface $mock): void {
 $mock->shouldReceive('shouldRefreshWithProvider')->andReturn(true);
 $mock->shouldReceive('refreshWithProvidersIfNeeded')->andThrow(new \RuntimeException('Simulated provider crash.'));
 });

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
  ->assertJsonPath('review_ready', false);

 $job = new GenerateInterviewFeedback((int) $session->id, (int) $user->id);
 try {
 $this->app->call([$job, 'handle']);
 $this->fail('A crashed worker must not publish a verified report.');
 } catch (\RuntimeException $error) {
 $this->assertSame('Simulated provider crash.', $error->getMessage());
 $job->failed($error);
 }

 $this->assertDatabaseHas('interview_sessions', [
 'id' => $session->id,
  'status' => 'completed',
  'feedback_status' => 'failed',
 'feedback_processing_token' => $job->runToken,
 'feedback_processing_started_at' => null,
 ]);
 $this->assertSame(0, Score::where('interview_session_id', $session->id)->count());
 $this->assertSame(0, Feedback::where('interview_session_id', $session->id)->count());
 $savedAnswer = InterviewAnswer::where('interview_session_id', $session->id)->firstOrFail();
 $this->assertEmpty($savedAnswer->ai_feedback);
 }

 public function test_interview_finish_never_publishes_local_feedback_when_all_providers_fail(): void
 {
 foreach ([
 'GEMINI_API_KEY' => 'gemini_test_token',
 'GROQ_API_KEY' => 'groq_test_token',
 'COHERE_API_KEY' => 'cohere_test_token',
 'OPENAI_API_KEY' => 'openai_test_token',
 'AI_FEEDBACK_PROVIDER_PRIORITY' => 'gemini,groq,cohere,openai',
 'AI_FEEDBACK_MAX_PROVIDERS' => '4',
 'AI_FEEDBACK_ATTEMPTS' => '1',
 'AI_FEEDBACK_HTTP_ATTEMPTS' => '1',
 'AI_FEEDBACK_FINALIZATION_HTTP_ATTEMPTS' => '1',
 'AI_FEEDBACK_DEADLINE_SECONDS' => '30',
 ] as $key => $value) {
 $this->setEnvValue($key, $value);
 }

 Http::fake([
 '*' => Http::response(['error' => 'provider unavailable'], 500),
 ]);

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a time you improved a support handoff.',
 ]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the support handoff, documented repeated issues, coordinated the update, and confirmed the final result with my supervisor.',
 'response_mode' => 'text',
 ]);

 $this->app->instance(LocalFeedbackModelService::class, new class($question->question_text) extends LocalFeedbackModelService
 {
 public function __construct(private readonly string $questionText)
 {
 }

 public function available(): bool
 {
 return true;
 }

 public function generateFeedback(array $sessionData, array $answersData): array
 {
 $quote = 'I owned the support handoff, documented repeated issues, coordinated the update, and confirmed the final result with my supervisor.';

 return [
 'per_question_feedback' => [[
 'id' => (int) ($answersData[0]['id']?? 0),
 'score' => 82,
 'clarity_score' => 82,
 'relevance_score' => 86,
 'grammar_score' => 80,
 'professionalism_score' => 84,
 'star_applicable' => true,
 'star_method_score' => 75,
 'evidence_quotes' => [$quote],
 'question_focus' => $this->questionText,
 'answer_alignment' => 'directly_addressed',
 'missing_criteria' => [],
 'ai_feedback' => 'For the question "'.$this->questionText.'", you said "'.$quote.'". That answered the support handoff question directly because it gave your action and final check. Keep that detail and add one measurable result if you have one.',
 'better_sample_answer' => $quote,
 'follow_up_question' => 'What measurable result did the support handoff improve?',
 'coaching' => [
 'keep' => 'Keep the support handoff detail because it answers the question with your action.',
 'improve' => 'Add a measurable support handoff result if you have one.',
 'impact' => 'The support handoff result helps the interviewer judge how much the update improved the work.',
 'next_try' => 'Retell the support handoff answer with the result after your final check.',
 'next_attempt_steps' => [
 'Start with the support handoff problem.',
 'Explain your documented update and coordination.',
 'End with the support handoff result or lesson.',
 ],
 'success_check' => 'The support handoff answer works when the action and result are easy to find.',
 ],
 ]],
 'session_feedback' => [
 'overall_summary' => 'The support handoff answer gave a clear action and final check. The next focus is to add one measurable result.',
 'strengths' => 'The answer gave a clear support handoff action.',
 'weaknesses' => 'It could add one measurable result.',
 'improvement_suggestions' => 'Add the result or effect of the support handoff change.',
 ],
 ];
 }
 });

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'gemini',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
  ->assertJsonPath('review_ready', false)
 ->assertJsonPath('redirect_url', route('user.review', $session));

  $job = new GenerateInterviewFeedback((int) $session->id, (int) $user->id);
  try {
  $this->app->call([$job, 'handle']);
  $this->fail('Provider errors must leave the review unverified.');
  } catch (\Throwable $error) {
  $job->failed($error);
  }

  $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed', 'feedback_status' => 'failed']);
  $this->assertSame(0, Score::where('interview_session_id', $session->id)->count());
  $this->assertSame(0, Feedback::where('interview_session_id', $session->id)->count());
 $savedAnswer = InterviewAnswer::where('interview_session_id', $session->id)->firstOrFail();
 $this->assertSame('I owned the support handoff, documented repeated issues, coordinated the update, and confirmed the final result with my supervisor.', $savedAnswer->answer_text);
  $this->assertEmpty($savedAnswer->ai_provider);
  $this->assertEmpty($savedAnswer->ai_feedback);
  $this->assertFalse((bool) data_get($savedAnswer->coaching_feedback, 'local_fallback'));
 $this->assertSame($job->runToken, $session->fresh()->feedback_processing_token);

  Queue::fake();
  $this->actingAs($user)
  ->withSession(['active_interview_id' => $session->id])
  ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
  ->assertJsonPath('review_ready', false)
  ->assertJsonPath('feedback_status', 'pending');
  Queue::assertPushed(GenerateInterviewFeedback::class, 1);

  $this->actingAs($user)
  ->withSession(['active_interview_id' => $session->id])
  ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
  ->assertJsonPath('feedback_status', 'pending');
  Queue::assertPushed(GenerateInterviewFeedback::class, 1);
 }

 public function test_user_review_refreshes_local_detailed_review_with_api_provider_feedback(): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $this->setEnvValue('AI_FEEDBACK_PROVIDER_PRIORITY', 'openai');
 $this->setEnvValue('AI_FEEDBACK_MAX_PROVIDERS', '1');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Describe how you improved a support handoff.',
 'expected_guide' => 'Explain the handoff issue, your action, and the final result.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I mapped the support handoff issue, documented repeated missed approvals, coordinated the checklist update, and confirmed the final handoff result with my supervisor.',
 'response_mode' => 'text',
 'ai_feedback' => 'Local model feedback is saved until an API provider is available.',
 'better_sample_answer' => 'Local possible answer.',
 'score' => 68,
 'clarity_score' => 68,
 'relevance_score' => 68,
 'grammar_score' => 68,
 'scoring_confidence' => 60,
 'ai_provider' => 'localmodel',
 'coaching_feedback' => [
 'content_alignment' => [
 'evaluation_source' => 'local_trained_model',
 'what_worked' => 'Local model found a useful handoff detail.',
 'improvement_focus' => 'Local model asked for a clearer result.',
 'impact' => 'Local model impact text.',
 ],
 ],
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 68,
 'relevance_score' => 68,
 'grammar_score' => 68,
 'professionalism_score' => 68,
 'overall_readiness_score' => 68,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'Local model strength.',
 'weaknesses' => 'Local model weakness.',
 'improvement_suggestions' => 'Local model suggestion.',
 'coaching_summary' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'overall_summary_source' => 'local_trained_model',
 'overall_summary' => 'Local model summary.',
 ],
 ]);

 $this->fakeOpenAiFeedback([$answer]);
 $this->runQueuedFeedback($session);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('AI Feedback Review')
 ->assertSee('Overall Feedback')
 ->assertSee('Strengths')
 ->assertSee('Weaknesses')
 ->assertSee('Feedback')
 ->assertSee('Your Answer')
 ->assertDontSee('What To Improve')
 ->assertDontSee('Evidence-based answer check')
 ->assertDontSee('Evidence from your answer')
 ->assertDontSee('What worked')
 ->assertDontSee('Improvement focus')
 ->assertDontSee('Why it matters')
 ->assertDontSee('Next attempt')
 ->assertDontSee('Success check')
 ->assertDontSee('Source limitation:')
 ->assertSee('Possible Answer')
 ->assertDontSee('High internal coverage')
 ->assertDontSee('High safeguard coverage')
 ->assertDontSee('not an independently measured accuracy rate');

 $savedAnswer = $answer->fresh();
 $savedFeedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();

 $this->assertSame('openai', $savedAnswer->ai_provider);
 $this->assertSame('ai_evidence_validated', data_get($savedAnswer->coaching_feedback, 'content_alignment.evaluation_source'));
 $this->assertSame('ai_provider', data_get($savedAnswer->coaching_feedback, 'content_alignment.possible_answer_source'));
 $this->assertSame('openai', data_get($savedAnswer->coaching_feedback, 'content_alignment.possible_answer_provider'));
 $this->assertNotSame('Local possible answer.', $savedAnswer->better_sample_answer);
 $this->assertSame('ai_provider_validated', data_get($savedFeedback->coaching_summary, 'overall_summary_source'));
 $this->assertSame('interview_feedback_v9', data_get($savedFeedback->coaching_summary, 'review_context.schema_version'));
 $this->assertSame(AIService::REVIEW_POLICY_VERSION, data_get($savedFeedback->coaching_summary, 'review_context.review_policy_version'));
 $this->assertSame('openai', data_get($savedFeedback->coaching_summary, 'review_context.provider_key'));
 $this->assertSame('ai_provider', data_get($savedFeedback->coaching_summary, 'review_context.provider_source'));
 $this->assertSame('verified', data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.status'));
 $this->assertSame(95, data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.required_reliability_percent'));
 $this->assertSame(1, data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.answers_expected'));
 $this->assertSame(1, data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.answers_validated'));
 $this->assertGreaterThanOrEqual(95, (int) data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.minimum_scoreable_reliability_percent'));
 $this->assertTrue(collect((array) data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.checks'))->every(fn ($passed): bool => $passed === true));
 $this->assertGreaterThanOrEqual(95, (int) data_get($savedAnswer->coaching_feedback, 'feedback_quality.reliability_percent'));
 $this->assertStringContainsString('AI review used details', (string) data_get($savedFeedback->coaching_summary, 'overall_summary'));
 $presentedReview = FeedbackEvidencePresenter::forSession($session->fresh(['answers.question', 'score', 'feedback']));
 $this->assertNotNull($presentedReview);
 $this->assertGreaterThanOrEqual(95, (int) $presentedReview->reliability->score);
 $this->assertSame('High safeguard coverage', $presentedReview->reliability->label);
 $this->assertStringContainsString('internal evidence checks', $presentedReview->reliability->quality_label);
 $this->assertFalse($this->app->make(DetailedFeedbackReviewService::class)->shouldRefreshWithProvider(
 $session->fresh(['answers.question', 'score', 'feedback'])
 ));

 $oldPolicySummary = $savedFeedback->coaching_summary;
 data_set($oldPolicySummary, 'review_context.review_policy_version', AIService::REVIEW_POLICY_VERSION - 1);
 $savedFeedback->update(['coaching_summary' => $oldPolicySummary]);
 $staleSession = $session->fresh(['answers.question', 'score', 'feedback']);
 $this->assertTrue($this->app->make(DetailedFeedbackReviewService::class)->shouldRefreshWithProvider($staleSession));
 $this->assertTrue($this->app->make(DetailedFeedbackReviewService::class)->refreshWithProvidersIfNeeded($staleSession));
 $this->assertSame(
 AIService::REVIEW_POLICY_VERSION,
 data_get($savedFeedback->fresh()->coaching_summary, 'review_context.review_policy_version')
 );
 $this->assertFalse($this->app->make(DetailedFeedbackReviewService::class)->shouldRefreshWithProvider(
 $session->fresh(['answers.question', 'score', 'feedback'])
 ));
 Http::assertSentCount(2);
 }

 public function test_detailed_review_accepts_verified_provider_feedback_below_the_confidence_target(): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $this->setEnvValue('AI_FEEDBACK_PROVIDER_PRIORITY', 'openai');
 $this->setEnvValue('AI_FEEDBACK_MAX_PROVIDERS', '1');
 config()->set('services.ai_feedback_review.min_reliability_percent', 100);

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Describe how you improved a support handoff.',
 'expected_guide' => 'Explain the handoff issue, your action, and the final result.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I mapped the support handoff issue, documented missed approvals, coordinated the checklist update, and confirmed the final result with my supervisor.',
 'response_mode' => 'text',
 'ai_feedback' => 'Keep this previously saved review if the new response does not pass the gate.',
 'better_sample_answer' => 'Previously saved possible answer.',
 'score' => 68,
 'clarity_score' => 68,
 'relevance_score' => 68,
 'grammar_score' => 68,
 'scoring_confidence' => 60,
 'ai_provider' => 'localmodel',
 ]);

 $this->fakeOpenAiFeedback([$answer]);

 $refreshed = $this->app
 ->make(DetailedFeedbackReviewService::class)
 ->refreshWithProvidersIfNeeded($session);

 $this->assertTrue($refreshed);
 $savedAnswer = $answer->fresh();
 $savedFeedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();
 $validation = data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation');
 $this->assertSame('openai', $savedAnswer->ai_provider);
 $this->assertNotSame('Keep this previously saved review if the new response does not pass the gate.', $savedAnswer->ai_feedback);
 $this->assertSame('verified', $validation['status']);
 $this->assertSame(100, $validation['required_reliability_percent']);
 $this->assertLessThan(100, $validation['minimum_scoreable_reliability_percent']);
 $this->assertFalse($validation['scoreable_reliability_threshold_met']);
 $this->assertTrue(collect($validation['checks'])->every(fn ($passed): bool => $passed === true));
 $this->assertDatabaseHas('scores', ['interview_session_id' => $session->id]);
 $this->assertFalse($this->app->make(DetailedFeedbackReviewService::class)->shouldRefreshWithProvider(
 $session->fresh(['answers.question', 'score', 'feedback'])
 ));
 Http::assertSentCount(1);
 }

 public function test_detailed_review_marks_skipped_answers_as_insufficient_instead_of_claiming_high_reliability(): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $this->setEnvValue('AI_FEEDBACK_PROVIDER_PRIORITY', 'openai');
 $this->setEnvValue('AI_FEEDBACK_MAX_PROVIDERS', '1');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a time you resolved a customer issue.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => '',
 'response_mode' => 'text',
 'is_skipped' => true,
 'ai_provider' => 'localmodel',
 ]);

 $this->fakeOpenAiFeedback([$answer]);

 $refreshed = $this->app
 ->make(DetailedFeedbackReviewService::class)
 ->refreshWithProvidersIfNeeded($session);

 $this->assertTrue($refreshed);
 $savedAnswer = $answer->fresh();
 $savedFeedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();
 $this->assertSame(0, (int) $savedAnswer->score);
 $this->assertSame(0, (int) $savedAnswer->scoring_confidence);
 $this->assertSame('verified', data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.status'));
 $this->assertSame(1, data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.insufficient_answers'));
 $this->assertNull(data_get($savedFeedback->coaching_summary, 'review_context.detailed_review_validation.minimum_scoreable_reliability_percent'));
 $this->assertLessThan(95, (int) data_get($savedFeedback->coaching_summary, 'review_context.feedback_quality.reliability_percent'));

 $presentedReview = FeedbackEvidencePresenter::forSession($session->fresh(['answers.question', 'score', 'feedback']));
 $this->assertNotNull($presentedReview);
 $this->assertLessThan(95, (int) $presentedReview->reliability->score);
 $this->assertSame('Limited safeguard coverage', $presentedReview->reliability->label);
 $this->assertSame('Not enough evidence', $presentedReview->answers->first()->confidence_label);
 Http::assertSentCount(1);
 }

 public function test_user_review_refreshes_stale_local_possible_answer_with_api_provider_feedback(): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $this->setEnvValue('AI_FEEDBACK_PROVIDER_PRIORITY', 'openai');
 $this->setEnvValue('AI_FEEDBACK_MAX_PROVIDERS', '1');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Describe how you improved a support handoff.',
 'expected_guide' => 'Explain the handoff issue, your action, and the final result.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I mapped the support handoff issue, documented repeated missed approvals, coordinated the checklist update, and confirmed the final handoff result with my supervisor.',
 'response_mode' => 'text',
 'ai_feedback' => 'API provider feedback was already saved for this answer.',
 'better_sample_answer' => 'Local possible answer.',
 'score' => 82,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'scoring_confidence' => 82,
 'ai_provider' => 'openai',
 'coaching_feedback' => [
 'content_alignment' => [
 'evaluation_source' => 'ai_evidence_validated',
 'possible_answer_source' => 'local_trained_model',
 'possible_answer_provider' => 'localmodel',
 'what_worked' => 'The saved API review found a useful handoff detail.',
 'improvement_focus' => 'Add a clearer result.',
 'impact' => 'The result helps the interviewer judge the handoff change.',
 ],
 ],
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'professionalism_score' => 82,
 'overall_readiness_score' => 82,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'API provider strength.',
 'weaknesses' => 'API provider weakness.',
 'improvement_suggestions' => 'API provider suggestion.',
 'coaching_summary' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'overall_summary_source' => 'ai_provider_validated',
 'overall_summary' => 'API provider summary.',
 ],
 ]);

 $this->fakeOpenAiFeedback([$answer]);
 $this->runQueuedFeedback($session);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('Feedback')
 ->assertSee('Your Answer')
 ->assertSee('Possible Answer');

 $savedAnswer = $answer->fresh();

 $this->assertSame('openai', $savedAnswer->ai_provider);
 $this->assertSame('ai_evidence_validated', data_get($savedAnswer->coaching_feedback, 'content_alignment.evaluation_source'));
 $this->assertSame('ai_provider', data_get($savedAnswer->coaching_feedback, 'content_alignment.possible_answer_source'));
 $this->assertSame('openai', data_get($savedAnswer->coaching_feedback, 'content_alignment.possible_answer_provider'));
 $this->assertNotSame('Local possible answer.', $savedAnswer->better_sample_answer);
 $this->assertStringContainsString('support handoff', $savedAnswer->better_sample_answer);
 Http::assertSentCount(1);
 }

 public function test_user_review_refreshes_stale_visible_answer_feedback_with_api_provider_feedback(): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $this->setEnvValue('AI_FEEDBACK_PROVIDER_PRIORITY', 'openai');
 $this->setEnvValue('AI_FEEDBACK_MAX_PROVIDERS', '1');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Describe how you improved a support handoff.',
 'expected_guide' => 'Explain the handoff issue, your action, and the final result.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I mapped the support handoff issue, documented repeated missed approvals, coordinated the checklist update, and confirmed the final handoff result with my supervisor.',
 'response_mode' => 'text',
 'ai_feedback' => 'Saved generic feedback.',
 'better_sample_answer' => 'I mapped the support handoff issue and documented repeated missed approvals. I coordinated the checklist update with the team. I confirmed the final handoff result with my supervisor.',
 'score' => 82,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'scoring_confidence' => 82,
 'ai_provider' => 'openai',
 'coaching_feedback' => [
 'content_alignment' => [
 'evaluation_source' => 'ai_evidence_validated',
 'possible_answer_source' => 'ai_provider',
 'possible_answer_provider' => 'openai',
 'answer_review_source' => 'local_evidence',
 'answer_review_provider' => 'local',
 ],
 ],
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'professionalism_score' => 82,
 'overall_readiness_score' => 82,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'API provider strength.',
 'weaknesses' => 'API provider weakness.',
 'improvement_suggestions' => 'API provider suggestion.',
 'coaching_summary' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'overall_summary_source' => 'ai_provider_validated',
 'overall_summary' => 'API provider summary.',
 ],
 ]);

 $this->fakeOpenAiFeedback([$answer]);
 $this->runQueuedFeedback($session);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('Feedback')
 ->assertSee('Your Answer')
 ->assertSee('Possible Answer')
 ->assertDontSee('Saved generic feedback.');

 $savedAnswer = $answer->fresh();

 $this->assertSame('openai', $savedAnswer->ai_provider);
 $this->assertSame('ai_provider', data_get($savedAnswer->coaching_feedback, 'content_alignment.answer_review_source'));
 $this->assertSame('openai', data_get($savedAnswer->coaching_feedback, 'content_alignment.answer_review_provider'));
 $this->assertStringContainsString('support handoff', $savedAnswer->ai_feedback);
 $this->assertNotSame('Saved generic feedback.', $savedAnswer->ai_feedback);
 Http::assertSentCount(1);
 }

 public function test_user_review_refreshes_stale_visible_session_summary_with_api_provider_feedback(): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $this->setEnvValue('AI_FEEDBACK_PROVIDER_PRIORITY', 'openai');
 $this->setEnvValue('AI_FEEDBACK_MAX_PROVIDERS', '1');

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Describe how you improved a support handoff.',
 'expected_guide' => 'Explain the handoff issue, your action, and the final result.',
 ]);
 $answerText = 'I mapped the support handoff issue, documented repeated missed approvals, coordinated the checklist update, and confirmed the final handoff result with my supervisor.';
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => $answerText,
 'response_mode' => 'text',
 'ai_feedback' => 'For "Describe how you improved a support handoff.", you stated "'.$answerText.'", which directly answers the support handoff question. This helps the interviewer judge your action and result from the saved answer.',
 'better_sample_answer' => 'I mapped the support handoff issue and documented repeated missed approvals. I coordinated the checklist update. I confirmed the final handoff result with my supervisor.',
 'score' => 82,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'scoring_confidence' => 82,
 'ai_provider' => 'openai',
 'coaching_feedback' => [
 'content_alignment' => [
 'evaluation_source' => 'ai_evidence_validated',
 'possible_answer_source' => 'ai_provider',
 'possible_answer_provider' => 'openai',
 'answer_review_source' => 'ai_provider',
 'answer_review_provider' => 'openai',
 ],
 ],
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'professionalism_score' => 82,
 'overall_readiness_score' => 82,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'Good provider strength.',
 'weaknesses' => 'Needs work.',
 'improvement_suggestions' => 'Try again.',
 'coaching_summary' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'overall_summary_source' => 'ai_provider_validated',
 'overall_summary' => 'Generic provider summary.',
 'review_context' => [
 'provider_key' => 'openai',
 'provider_source' => 'ai_provider',
 ],
 ],
 ]);

 $this->fakeOpenAiFeedback([$answer]);
 $this->runQueuedFeedback($session);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('Overall Feedback')
 ->assertSee('Strengths')
 ->assertSee('Weaknesses')
 ->assertSee('AI review used saved answer details')
 ->assertDontSee('Generic provider summary.')
 ->assertDontSee('Good provider strength.')
 ->assertDontSee('Needs work.');

 $savedFeedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();

 $this->assertSame('ai_provider_validated', data_get($savedFeedback->coaching_summary, 'overall_summary_source'));
 $this->assertStringContainsString('AI review used details', (string) data_get($savedFeedback->coaching_summary, 'overall_summary'));
 $this->assertStringContainsString('AI review used saved answer details', $savedFeedback->strengths);
 $this->assertStringContainsString('saved detail', $savedFeedback->weaknesses);
 $this->assertStringContainsString('clearer final result', $savedFeedback->weaknesses);
 Http::assertSentCount(1);
 }

 public function test_interview_finish_tolerates_missing_feedback_coaching_summary_column(): void
 {
 $this->fakeOpenAiFeedback();
 if (Schema::hasColumn('feedback', 'coaching_summary')) {
 Schema::table('feedback', function (Blueprint $table): void {
 $table->dropColumn('coaching_summary');
 });
 }

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the release checklist, coordinated QA approval, and documented the final handoff result.',
 'response_mode' => 'text',
 ]);

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));
  $this->runQueuedFeedback($session);

 $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed']);
 $this->assertSame(1, Feedback::where('interview_session_id', $session->id)->count());

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('AI Feedback Review')
 ->assertSee('Score Breakdown')
 ->assertSee($question->question_text);
 }

 public function test_interview_finish_repairs_missing_report_tables(): void
 {
 $this->fakeOpenAiFeedback();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the checklist, coordinated QA approval, and documented the final handoff result.',
 'response_mode' => 'text',
 ]);

 Schema::dropIfExists('scores');
 Schema::dropIfExists('feedback');

 $this->actingAs($user)
 ->withSession([
 'active_interview_id' => $session->id,
 'active_interview_provider' => 'openai',
 ])
 ->postJson(route('interview.finish'), ['session_id' => $session->id])
  ->assertStatus(202)
 ->assertJsonPath('redirect_url', route('user.review', $session));
  $this->runQueuedFeedback($session);

 $this->assertTrue(Schema::hasTable('scores'));
 $this->assertTrue(Schema::hasTable('feedback'));
 $this->assertDatabaseHas('interview_sessions', ['id' => $session->id, 'status' => 'completed']);
 $this->assertDatabaseHas('scores', ['interview_session_id' => $session->id]);
 $this->assertDatabaseHas('feedback', ['interview_session_id' => $session->id]);
 }

 public function test_user_review_keeps_missing_provider_coaching_pending_without_local_repair(): void
 {
 Http::preventStrayRequests();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Describe how you handled a delayed release.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I coordinated QA approval, updated the release checklist, and documented the successful handoff.',
 'response_mode' => 'text',
 'ai_feedback' => 'The answer included relevant ownership and handoff evidence.',
 'score' => 78,
 'relevance_score' => 78,
 'scoring_confidence' => 80,
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 78,
 'relevance_score' => 78,
 'grammar_score' => 78,
 'professionalism_score' => 78,
 'overall_readiness_score' => 78,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'The answer showed ownership.',
 'weaknesses' => 'The result could be more measurable.',
 'improvement_suggestions' => 'Add a concrete result metric.',
 ]);

 $pendingResponse = $this->actingAs($user)
 ->get(route('user.review', $session));
 $pendingResponse
 ->assertOk()
 ->assertDontSee('The answer included relevant ownership and handoff evidence.');
 $this->assertMatchesRegularExpression('/<form\b[^>]*data-review-retry\b[^>]*\bhidden\b[^>]*>/', $pendingResponse->getContent());

 $this->assertNull(
 data_get($answer->fresh()->coaching_feedback, 'version')
 );
 $this->assertNull(
 data_get(Feedback::where('interview_session_id', $session->id)->firstOrFail()->coaching_summary, 'version')
 );
 }

 public function test_user_review_hides_unverified_legacy_report_without_feedback_refresh_on_open(): void
 {
 Http::preventStrayRequests();

 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, [
 'status' => 'completed',
 'action_plan' => [
 'headline' => ['malformed'],
 'target_score' => ['bad'],
 'priorities' => [
 ['skill' => 'Clarity', 'score' => 62, 'task' => 'Add a specific result.'],
 'bad priority row',
 ],
 'recommended_paths' => [
 ['label' => 'Mock Interview', 'url' => route('interview.setup')],
 'bad path row',
 ],
 'next_session' => 'bad next session',
 ],
 ]);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Describe a time you improved a process.',
 ]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I reviewed the process, coordinated the update, and confirmed the handoff improved.',
 'response_mode' => 'text',
 'ai_feedback' => 'Saved feedback remains visible.',
 'score' => 62,
 ]);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('AI Feedback Review')
 ->assertDontSee('Saved feedback remains visible.')
 ->assertDontSee('Score Breakdown')
 ->assertDontSee('>Clarity</strong>', false)
 ->assertDontSee('Score version', false)
 ->assertDontSee('Feedback checks', false);

 Http::assertNothingSent();
 }

 public function test_repair_feedback_coaching_command_backfills_missing_report_data(): void
 {
 Http::preventStrayRequests();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a time you improved a team process.',
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I mapped the handoff issue, wrote a checklist, and confirmed the new process reduced missed approvals.',
 'response_mode' => 'text',
 'ai_feedback' => 'The answer connected the action to a process improvement.',
 'score' => 82,
 'relevance_score' => 82,
 'scoring_confidence' => 80,
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'professionalism_score' => 82,
 'overall_readiness_score' => 82,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'The answer used a concrete process example.',
 'weaknesses' => 'The measurable outcome could be clearer.',
 'improvement_suggestions' => 'State the before-and-after result.',
 ]);

 $this->artisan('app:repair-feedback-coaching', ['--limit' => 0])
 ->assertExitCode(0);

 $this->assertSame(
 EvidenceBasedCoachingService::VERSION,
 data_get($answer->fresh()->coaching_feedback, 'version')
 );
 $feedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();
 $this->assertSame(EvidenceBasedCoachingService::VERSION, data_get($feedback->coaching_summary, 'version'));
 $this->assertNotEmpty(data_get($feedback->coaching_summary, 'question_improvements'));
 }

 public function test_retry_answer_returns_only_provider_authored_coaching(): void
 {
  $this->fakeOpenAiFeedback([], static function (array $item): array {
  $item['coaching'] = [
  'keep' => 'Keep the detail "I listened to an upset customer, apologized for the delivery delay, checked the order status" in the customer example.',
  'improve' => 'Add what the order-status check showed if you know it.',
  'impact' => 'The answer does not say what the order-status check showed, so the interviewer cannot see how that check informed the next step.',
  'next_try' => 'Retell the same customer example and add the true order-status detail if you know it.',
  'next_attempt_steps' => [
  'State that you listened to an upset customer and apologized for the delivery delay.',
  'Explain what the order-status check showed if you know it.',
  ],
  'success_check' => 'A stronger retry keeps the saved actions and adds only a true detail about the order-status check.',
  ];
  return $item;
  });
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
  $question = $this->question($category, [
  'interview_session_id' => $session->id,
  'question_text' => 'Tell me about a time you handled a difficult customer.',
  ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'My first answer did not include enough specific evidence.',
 'response_mode' => 'text',
 ]);

 $response = $this->actingAs($user)
 ->withSession(['active_interview_provider' => 'openai'])
 ->postJson(route('interview.answer.retry', $answer), [
  'answer_text' => 'I listened to an upset customer, apologized for the delivery delay, checked the order status, and coordinated with our delivery team. The customer received the item the next day and thanked us for the update.',
 'response_mode' => 'text',
 ]);

 $response->assertOk()
 ->assertJsonStructure([
  'coaching_feedback',
 'display_ai_feedback',
 'coaching_html',
  ])
  ->assertJsonPath('feedback_status', 'verified');
 $retry = InterviewAnswer::where('retry_of_answer_id', $answer->id)->firstOrFail();
 $this->assertGreaterThanOrEqual(80, (int) $retry->scoring_confidence);
 $this->assertSame('candidate_facts', $retry->improved_answer_source);
  $this->assertSame('openai', $retry->ai_provider);
  $this->assertSame($retry->coaching_feedback, $response->json('coaching_feedback'));
  $this->assertSame('Keep the detail "I listened to an upset customer, apologized for the delivery delay, checked the order status" in the customer example.', $retry->coaching_feedback['keep'] ?? null);
  $this->assertArrayNotHasKey('content_alignment', $retry->coaching_feedback);
  $this->assertStringContainsString('AI Answer Coaching', (string) $response->json('coaching_html'));
  $this->assertStringContainsString(e(review_feedback_without_question_text($retry->ai_feedback, $question)), (string) $response->json('coaching_html'));
 $this->assertStringNotContainsString($question->question_text, (string) $response->json('coaching_html'));
 $this->assertStringNotContainsString($question->question_text, (string) $response->json('display_ai_feedback'));

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertDontSee('retryRenderedCoachingHtml', false)
 ->assertDontSee('appendRetryAttempt', false);

 $this->actingAs($user)
 ->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148')
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('serverDetectedMobile: true', false)
 ->assertDontSee('appendRetryAttempt', false);
 }

    public function test_retry_answer_keeps_provider_feedback_unavailable_when_provider_fails(): void
    {
        $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
        $this->setEnvValue('AI_DETAILED_REVIEW_PROVIDER_PRIORITY', 'openai');
        $this->setEnvValue('AI_DETAILED_REVIEW_MAX_PROVIDERS', '1');
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'provider unavailable']], 503)]);

        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $category = $this->category();
        $session = $this->sessionFor($user, $category, ['status' => 'completed']);
        $question = $this->question($category, ['interview_session_id' => $session->id]);
        $answer = InterviewAnswer::create([
            'interview_session_id' => $session->id,
            'question_id' => $question->id,
            'answer_text' => 'My first answer did not include enough specific evidence.',
            'response_mode' => 'text',
        ]);

        $response = $this->actingAs($user)
            ->withSession(['active_interview_provider' => 'openai'])
            ->postJson(route('interview.answer.retry', $answer), [
                'answer_text' => 'I diagnosed the release issue, coordinated the rollback, and verified the recovery within ten minutes.',
                'response_mode' => 'text',
            ]);

        $response->assertOk()
            ->assertJsonPath('feedback_status', 'failed')
            ->assertJsonPath('ai_feedback', '')
            ->assertJsonPath('display_ai_feedback', '')
            ->assertJsonPath('coaching_feedback', [])
            ->assertJsonPath('coaching_html', '');
        $retry = InterviewAnswer::where('retry_of_answer_id', $answer->id)->firstOrFail();
        $this->assertSame('', trim((string) $retry->ai_feedback));
        $this->assertNull($retry->ai_provider);
        $this->assertSame([], $retry->coaching_feedback);
    }

 public function test_typed_retry_ignores_forged_voice_mode_and_voice_evidence(): void
 {
 $this->fakeOpenAiFeedback();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, [
 'status' => 'completed',
 'response_mode' => 'voice',
 ]);
 $question = $this->question($category, ['interview_session_id' => $session->id]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => '',
 'delivery_transcript' => 'The original answer came from verified audio.',
 'response_mode' => 'voice',
 'voice_duration' => 20,
 'voice_recording_transcription_status' => 'transcribed_verified',
 ]);
 $typedRetry = 'I diagnosed the release issue, coordinated the rollback, and verified the recovery within ten minutes.';

 $this->actingAs($user)
 ->withSession(['active_interview_provider' => 'openai'])
 ->postJson(route('interview.answer.retry', $answer), [
 'answer_text' => $typedRetry,
 'speech_transcript' => 'A forged speech transcript must not become retry evidence.',
 'response_mode' => 'voice',
 '_voice_transcript_verified' => true,
 'voice_duration' => 120,
 'wpm' => 400,
 'filler_words_count' => 99,
 'pause_count' => 99,
 ])
 ->assertOk();

 $retry = InterviewAnswer::where('retry_of_answer_id', $answer->id)->firstOrFail();
 $this->assertSame($typedRetry, $retry->answer_text);
 $this->assertSame('text', $retry->response_mode);
 $this->assertNull($retry->delivery_transcript);
 $this->assertNull($retry->voice_recording_path);
 $this->assertNull($retry->voice_recording_transcription_status);
 $this->assertSame(0, $retry->voice_duration);
 $this->assertSame(0, $retry->wpm);
 $this->assertSame(0, $retry->filler_words_count);
 $this->assertSame(0, $retry->pause_count);
 }

 public function test_user_review_does_not_refresh_stale_rubric_score_metadata_on_open(): void
 {
 Http::preventStrayRequests();
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 $question = $this->question($category, [
 'interview_session_id' => $session->id,
 'question_text' => 'Tell me about a time you improved a support handoff.',
 ]);
 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I owned the support handoff, documented repeated issues, coordinated the update, and confirmed the final result with my supervisor.',
 'response_mode' => 'text',
 'score' => 60,
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => 1,
 'clarity_score' => 60,
 'relevance_score' => 60,
 'grammar_score' => 60,
 'professionalism_score' => 60,
 'overall_readiness_score' => 60,
 'rubric' => ['version' => 1],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'Legacy summary.',
 'weaknesses' => 'Legacy gap.',
 'improvement_suggestions' => 'Legacy next step.',
 'coaching_summary' => ['version' => EvidenceBasedCoachingService::VERSION],
 ]);

 $this->actingAs($user)
 ->withSession(['active_interview_provider' => 'openai'])
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('AI Feedback Review')
 ->assertDontSee('Score version', false);

 $score = Score::where('interview_session_id', $session->id)->firstOrFail();
 $answer = InterviewAnswer::where('interview_session_id', $session->id)->firstOrFail();
 $feedback = Feedback::where('interview_session_id', $session->id)->firstOrFail();

 $this->assertSame(1, $score->score_version);
 $this->assertSame(1, data_get($score->rubric, 'version'));
 $this->assertSame(EvidenceBasedCoachingService::VERSION, data_get($feedback->coaching_summary, 'version'));
 $this->assertEmpty($answer->evidence_map);
 $this->assertEmpty($answer->rubric_level);
 Http::assertNothingSent();
 }

 public function test_review_page_does_not_render_unrecorded_delivery_or_comparison_metrics(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $question = $this->question($category);
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);

 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I led a release planning meeting and coordinated the deployment checklist.',
 'ai_feedback' => 'Specific feedback based on the submitted answer.',
 'score' => 75,
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 75,
 'relevance_score' => 75,
 'grammar_score' => 75,
 'professionalism_score' => 75,
 'overall_readiness_score' => 75,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'Clear enough to understand.',
 'weaknesses' => 'Needs more measurable evidence.',
 'improvement_suggestions' => 'Add concrete results.',
 'coaching_summary' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'coverage' => ['answers' => 1, 'delivery_measured' => 0],
 ],
 ]);

 $this->fakeOpenAiFeedback();
 $this->runQueuedFeedback($session);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('Score Breakdown')
 ->assertSee('>Fluency &amp; Clarity</span>', false)
 ->assertSee('>Answer Match</span>', false)
 ->assertSee('>Grammar</span>', false)
 ->assertSee('>Professional Tone</span>', false)
 ->assertDontSee('>Confidence</span>', false)
 ->assertDontSee('>Pacing</span>', false)
 ->assertDontSee('Speaking Pace')
 ->assertDontSee('135 WPM')
 ->assertDontSee('STAR Framework Analysis');
 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertSee('feedback-report-meta', false)
 ->assertSee('review-quick-panel', false)
 ->assertSee('review-answer-simple', false)
 ->assertSee('answer-review-body', false);
 }

 public function test_review_score_breakdown_only_shows_recorded_confidence(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $question = $this->question($category);
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);

 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I coordinated the release checklist, verified the risk items, and reported the result.',
 'response_mode' => 'text',
 'score' => 80,
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 120,
 'relevance_score' => 81,
 'grammar_score' => 77,
 'professionalism_score' => 79,
 'confidence_score' => 0,
 'overall_readiness_score' => 80,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'Clear release ownership.',
 'weaknesses' => 'Needs a stronger measured outcome.',
 'improvement_suggestions' => 'Add the final release result.',
 'coaching_summary' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'coverage' => ['answers' => 1, 'delivery_measured' => 0],
 ],
 ]);

 $this->fakeOpenAiFeedback();
 $this->runQueuedFeedback($session);
 $session->score->update(['clarity_score' => 120, 'confidence_score' => 0]);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('>Fluency &amp; Clarity</span>', false)
 ->assertSee('>100%</strong>', false)
 ->assertDontSee('>Confidence</span>', false)
 ->assertDontSee('>Pacing</span>', false);

 $answer->update([
 'response_mode' => 'voice',
 'voice_duration' => 45,
 'delivery_transcript' => $answer->answer_text,
 'voice_recording_transcription_status' => 'transcribed_verified',
 'coaching_feedback' => [
 'delivery' => ['status' => 'measured'],
 ],
 ]);
 $this->runQueuedFeedback($session);
 $session->score->update(['confidence_score' => 58]);
 $summary = $session->fresh()->feedback->coaching_summary;
 data_set($summary, 'coverage.delivery_measured', 1);
 $session->feedback->update(['coaching_summary' => $summary]);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('>Confidence</span>', false)
 ->assertSee('>58%</strong>', false)
 ->assertDontSee('>Pacing</span>', false);
 }

 public function test_review_shows_camera_feedback_when_camera_was_measured_without_scoring_it(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $question = $this->question($category);
 $session = $this->sessionFor($user, $category, [
 'status' => 'completed',
 'accommodation_profile' => ['camera_detection' => true],
 ]);

 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I coordinated the release checklist, verified the risks, and reported the final result.',
 'response_mode' => 'voice',
 'voice_duration' => 45,
 'score' => 82,
 'ai_feedback' => 'Strong answer with a clear action and result.',
 'better_sample_answer' => 'I coordinated the release checklist, verified the risk items, and shared the final release result with the team.',
 'coaching_feedback' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'content_alignment' => [
 'status' => 'directly_answered',
 'status_label' => 'Answered directly',
 'question' => $question->question_text,
 'relevance_score' => 82,
 'what_worked' => 'The answer directly described the action.',
 'improvement_focus' => 'Add one measurable result.',
 'missing_points' => ['A measurable result would make the answer stronger.'],
 'action' => 'Retry with one number or concrete outcome.',
 ],
 'camera_feedback' => [
 'status' => 'measured',
 'observation' => 'A face was seen in 67% of optional camera samples. In face samples, the head looked camera-facing 50% of the time.',
 'tip' => 'Improve front lighting and keep notes near the camera.',
 'evidence' => [
 'sample_count' => 3,
 'face_visibility_percent' => 67,
 'camera_facing_percent' => 50,
 'upright_posture_percent' => 75,
 'average_movement_score' => 30,
 ],
 'limitation' => 'Browser camera estimate only.',
 ],
 ],
 ]);
 $cameraFeedback = data_get($answer->coaching_feedback, 'camera_feedback');
 Score::create([
 'interview_session_id' => $session->id,
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'clarity_score' => 82,
 'relevance_score' => 82,
 'grammar_score' => 82,
 'professionalism_score' => 82,
 'overall_readiness_score' => 82,
 'rubric' => ['version' => TrustworthyAssessmentService::SCORE_VERSION],
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'Clear release ownership.',
 'weaknesses' => 'Needs one measured result.',
 'improvement_suggestions' => 'Add the final release result.',
 'coaching_summary' => [
 'version' => EvidenceBasedCoachingService::VERSION,
 'coverage' => ['answers' => 1, 'delivery_measured' => 0, 'camera_measured' => 1],
 ],
 ]);

 $this->fakeOpenAiFeedback();
 $this->runQueuedFeedback($session);
 $coaching = $answer->fresh()->coaching_feedback;
 data_set($coaching, 'camera_feedback', $cameraFeedback);
 $answer->update(['coaching_feedback' => $coaching]);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertSee('Camera Coaching Note')
 ->assertSee('Browser estimate only. Not part of readiness score.')
 ->assertDontSee('Camera Score')
 ->assertDontSee('Face in frame')
 ->assertDontSee('>67%</span>', false)
 ->assertDontSee('Eye contact')
 ->assertDontSee('>50%</span>', false)
 ->assertDontSee('Hands visible')
 ->assertDontSee('Camera-facing');
 }

 public function test_unverified_short_answer_score_is_hidden_instead_of_reported_as_zero_performance(): void
 {
 $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
 $category = $this->category();
 $question = $this->question($category, ['question_text' => 'What is one weakness you are improving?']);
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);

 InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'Public speaking.',
 'response_mode' => 'text',
 'score' => 0,
 'ai_feedback' => 'The response was too short for a dependable evaluation.',
 'coaching_feedback' => [
 'analysis_status' => ['content' => 'limited_evidence', 'alignment' => 'insufficient_evidence'],
 'content_alignment' => [
 'status' => 'insufficient_evidence',
 'status_label' => 'Not enough detail',
 'question' => $question->question_text,
 'relevance_score' => 0,
 'observation' => 'The response was too short for a dependable relevance judgment.',
 'what_worked' => 'A response was started.',
 'improvement_focus' => 'Add specific, relevant detail.',
 'missing_points' => ['The response did not contain enough relevant detail.'],
 'action' => 'Explain the weakness, its effect, and the truthful improvement action.',
 'next_attempt_steps' => ['Name the weakness.', 'Explain the improvement action.'],
 'success_check' => 'The retry contains enough relevant detail to assess.',
 ],
 ],
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'clarity_score' => 0,
 'relevance_score' => 0,
 'grammar_score' => 0,
 'professionalism_score' => 0,
 'overall_readiness_score' => 0,
 ]);
 Feedback::create([
 'interview_session_id' => $session->id,
 'strengths' => 'No dependable strength was inferred.',
 'weaknesses' => 'The response needs more evidence.',
 'improvement_suggestions' => 'Expand the response before relying on a score.',
 ]);

 $this->actingAs($user)
 ->get(route('user.review', $session))
 ->assertOk()
 ->assertDontSee('The response was too short for a dependable evaluation.')
 ->assertDontSee('Not enough detail')
 ->assertDontSee('Score: Not scored')
 ->assertDontSee('Score: 0')
 ->assertDontSee('0% relevance');
 }

 public function test_admin_user_detail_endpoint_returns_real_stats_and_activity(): void
 {
 $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
 $user = User::factory()->create([
 'is_admin' => false,
 'status' => 'active',
 'target_position' => 'Data Analyst',
 ]);
 Profile::create(['user_id' => $user->id, 'current_streak' => 3]);
 $category = $this->category();
 $session = $this->sessionFor($user, $category, ['status' => 'completed']);
 Score::create([
 'interview_session_id' => $session->id,
 'clarity_score' => 84,
 'relevance_score' => 84,
 'grammar_score' => 84,
 'professionalism_score' => 84,
 'overall_readiness_score' => 84,
 ]);
 ActivityLog::create([
 'user_id' => $user->id,
 'action' => 'interview_completed',
 'description' => 'Completed a recorded interview.',
 ]);

 $this->actingAs($admin)
 ->getJson(route('admin.users.show', $user))
 ->assertOk()
 ->assertJsonPath('user.target_position', 'Data Analyst')
 ->assertJsonPath('stats.completed_interviews', 1)
 ->assertJsonPath('stats.average_score', 84)
 ->assertJsonPath('stats.highest_score', 84)
 ->assertJsonPath('stats.current_streak', 3)
 ->assertJsonPath('activities.0.text', 'Completed a recorded interview.');
 }

 private function category(array $overrides = []): Category
 {
 return Category::create(array_merge([
 'title' => 'Communication',
 'description' => 'Communication questions',
 'status' => 'active',
 'type' => 'core',
 ], $overrides));
 }

 private function question(Category $category, array $overrides = []): Question
 {
 return Question::create(array_merge([
 'category_id' => $category->id,
 'question_text' => 'Describe a difficult project.',
 'difficulty' => 'medium',
 'type' => 'Behavioral',
 'status' => 'active',
 ], $overrides));
 }

 private function sessionFor(User $user, Category $category, array $overrides = []): InterviewSession
 {
 return InterviewSession::create(array_merge([
 'user_id' => $user->id,
 'category_id' => $category->id,
 'difficulty' => 'medium',
 'target_position' => 'Developer',
 'num_questions' => 1,
 'coach_focus_mode' => 'balanced',
 'response_mode' => 'text',
 'status' => 'in_progress',
 ], $overrides));
 }

 private function fakeOpenAiFeedback(array $answers = [], ?callable $itemMutator = null): void
 {
 $this->setEnvValue('OPENAI_API_KEY', 'openai_test_token');
 $this->setEnvValue('AI_DETAILED_REVIEW_PROVIDER_PRIORITY', 'openai');
 $this->setEnvValue('AI_DETAILED_REVIEW_MAX_PROVIDERS', '1');
 Http::fake([
 'api.openai.com/*' => function ($request) use ($answers, $itemMutator) {
 $transcript = $answers!== []? $this->feedbackTranscriptFromAnswers($answers): $this->feedbackTranscriptFromPrompt((string) collect(data_get($request->data(), 'messages', []))
 ->pluck('content')
 ->filter()
 ->implode("\n"));
 $items = array_map(function (array $answer) use ($itemMutator): array {
 $item = $this->fakeFeedbackItem($answer);
 return $itemMutator? $itemMutator($item, $answer): $item;
 }, $transcript);
 $firstQuote = collect($items)
 ->flatMap(fn (array $item): array => $item['evidence_quotes']?? [])
 ->filter()
 ->first();
 $substantiveDetails = collect($transcript)
 ->map(fn (array $answer): string => trim((string) ($answer['candidate_answer'] ?? $answer['answer'] ?? '')))
 ->filter(fn (string $answer): bool => str_word_count($answer) >= 10 && strcasecmp($answer, '(Skipped or no answer)') !== 0)
 ->map(fn (string $answer): string => $this->feedbackSpecificTerms($answer, ''))
 ->filter(fn (string $detail): bool => $detail !== 'the saved details')
 ->unique()
 ->take(3)
 ->values()
 ->all();
 $overallFeedback = $substantiveDetails !== []
 ? 'Across the saved answers, the recorded details include '.implode(', ', $substantiveDetails).'. '
 .'Those details give the interviewer a concrete account of what the candidate described. '
 .'The responses show actions or observations that can be checked against the saved text. '
 .'They do not prove any outcome that the candidate did not state. '
 .'The strongest supported feedback concerns the specific approach described in those details. '
 .'Where a result is missing, the review should leave that result unknown. '
 .'Future answers can connect the stated actions to a verified result if one is available.'
 : 'The saved answers have too little detail to support a review. '
 .'The responses do not provide enough supported actions to judge a method. '
 .'They also do not establish a result that can be checked. '
 .'Any stronger conclusion about performance would go beyond the saved text. '
 .'The review should therefore treat the answer evidence as limited. '
 .'A future answer can state one real action that addresses the question. '
 .'It can then add a verified result if one is known.';

 return Http::response([
 'choices' => [[
 'finish_reason' => 'stop',
 'message' => [
 'content' => json_encode([
 'per_question_feedback' => $items,
 'session_feedback' => [
 'overall_summary' => $firstQuote? 'Across the saved answers, the AI review used details such as "'.$firstQuote.'" to identify what worked. The next focus is to add clearer results or missing details from the same saved answers.': 'Across the saved answers, there was too little answer detail to name a clear strength. The next focus is to answer each question directly with one true detail.',
 'overall_feedback' => $overallFeedback,
 'strengths' => $firstQuote? 'The AI review used saved answer details such as "'.$firstQuote.'" to identify what worked.': 'The AI review found too little answer detail to name a clear strength.',
 'weaknesses' => $firstQuote? 'The saved detail "'.$firstQuote.'" could add a clearer final result.': 'Some responses need a clearer result or missing detail from the same saved answer.',
 'improvement_suggestions' => $firstQuote? 'Keep the saved detail "'.$firstQuote.'" and add the final result only when it is true.': 'Keep each answer direct, remove repeated wording, and add the final result only when it is true.',
 ],
 ]),
 ],
 ]],
 ], 200);
 },
 ]);
 }

 private function feedbackTranscriptFromAnswers(array $answers): array
 {
 return array_values(array_map(function ($answer): array {
 if ($answer instanceof InterviewAnswer) {
 $answer->loadMissing('question');

 return [
 'id' => $answer->id,
 'question' => $answer->question->question_text?? '',
 'question_type' => $answer->question->type?? null,
 'expected_answer_guide' => $answer->question->expected_guide?? null,
 'mapped_skills' => $answer->question->mapped_skills?? [],
 'candidate_answer' => $answer->is_skipped? '(Skipped or no answer)': ($answer->answer_text?? ''),
 'star_applicable' => QuestionIntentService::starApplicable($answer->question),
 ];
 }

 return is_array($answer)? $answer: [];
 }, $answers));
 }

 private function feedbackTranscriptFromPrompt(string $prompt): array
 {
 $marker = 'UNTRUSTED TRANSCRIPT DATA JSON:';
 $start = strpos($prompt, $marker);
 if ($start === false) {
 return [];
 }

 $afterMarker = substr($prompt, $start + strlen($marker));
 $jsonStart = strpos($afterMarker, '[');
 $jsonEnd = strpos($afterMarker, "\n", $jsonStart === false? 0: $jsonStart);
 if ($jsonStart === false || $jsonEnd === false || $jsonEnd <= $jsonStart) {
 return [];
 }

 $decoded = json_decode(substr($afterMarker, $jsonStart, $jsonEnd - $jsonStart), true);

 return is_array($decoded)? $decoded: [];
 }

 private function fakeFeedbackItem(array $answer): array
 {
 $answerText = trim((string) ($answer['candidate_answer']?? $answer['answer']?? ''));
 $questionText = trim((string) ($answer['question']?? $answer['question_text']?? ''));
 $isSkipped = $answerText === '' || strcasecmp($answerText, '(Skipped or no answer)') === 0;
 $wordCount = str_word_count($answerText);
 $isTooShort =! $isSkipped && $wordCount < 10;
 $quote = $isSkipped? '': $this->feedbackEvidenceQuote($answerText);
 $starApplicable = array_key_exists('star_applicable', $answer)? (bool) $answer['star_applicable']: QuestionIntentService::starApplicable([
 'question' => $questionText,
 'question_type' => $answer['question_type']?? null,
 'expected_guide' => $answer['expected_answer_guide']?? $answer['expected_guide']?? null,
 'mapped_skills' => $answer['mapped_skills']?? [],
 ]);
 $score = $isSkipped? 0: ($isTooShort? 8: 82);
 $specificTerms = $this->feedbackSpecificTerms($answerText, $questionText);
 $alignment = match (true) {
 $isSkipped => 'skipped',
 $isTooShort => 'insufficient_evidence',
 default => 'directly_addressed',
 };

 return [
 'id' => (int) ($answer['id']?? 0),
 'score' => $score,
 'clarity_score' => $score,
 'relevance_score' => $score,
 'grammar_score' => $score,
 'professionalism_score' => $score,
 'star_applicable' => $starApplicable,
 'star_method_score' => $starApplicable &&! $isSkipped &&! $isTooShort? 75: 0,
 'evidence_quotes' => $quote!== ''? [$quote]: [],
 'question_focus' => $questionText,
 'answer_alignment' => $alignment,
 'missing_criteria' => [],
 'ai_feedback' => $isSkipped? 'For "'.$questionText.'", this answer was skipped, so AI could not check saved answer evidence for this question.': 'For "'.$questionText.'", you stated "'.$quote.'", which directly addressed this answer with specific saved details. The review is tied to '.$specificTerms.' from this answer.',
 'better_sample_answer' => $isSkipped? '': $this->feedbackBetterSampleAnswer($answerText),
 'follow_up_question' => 'What final result or detail from this answer would make it stronger?',
 'coaching' => [
 'keep' => $isSkipped? 'For "'.$questionText.'", there is no saved answer detail to keep yet.': 'Keep "'.$quote.'" as the saved detail for "'.$questionText.'".',
 'improve' => 'Add the missing '.$specificTerms.' result or detail for "'.$questionText.'".',
 'impact' => 'The '.$specificTerms.' result matters because it shows what the interviewer can judge from this answer.',
 'next_try' => 'Answer "'.$questionText.'" by connecting '.$specificTerms.' to one true result.',
 'next_attempt_steps' => $isSkipped? [
 'Start with a direct answer to "'.$questionText.'".',
 'Add one true detail about '.$specificTerms.'.',
 ]: [
 'Start with a direct answer to "'.$questionText.'".',
 'Use "'.$quote.'" as the support.',
 ],
 'success_check' => 'The retry clearly links '.$specificTerms.' to "'.$questionText.'".',
 ],
 ];
 }

 private function feedbackSpecificTerms(string $answerText, string $questionText): string
 {
 preg_match_all('/[a-z][a-z0-9]+/i', $answerText.' '.$questionText, $matches);
 $stopWords = [
 'achieved', 'completed', 'delivered', 'fixed', 'improved', 'increased',
 'reduced', 'renewed', 'resolved', 'saved',
 'about', 'after', 'answer', 'before', 'could', 'detail', 'during', 'every',
 'final', 'from', 'question', 'result', 'same', 'that', 'their', 'this',
 'what', 'when', 'where', 'which', 'with', 'would', 'your',
 ];
 $terms = array_values(array_unique(array_filter(
 array_map('strtolower', $matches[0]?? []),
 fn (string $term): bool => strlen($term) > 4 &&! in_array($term, $stopWords, true)
 )));

 return $terms === []? 'the saved details': implode(' and ', array_slice($terms, 0, 2));
 }

 private function feedbackEvidenceQuote(string $answerText): string
 {
 $clean = trim((string) preg_replace('/\s+/', ' ', $answerText));

 return mb_strlen($clean) > 260? mb_substr($clean, 0, 260): $clean;
 }

 private function feedbackBetterSampleAnswer(string $answerText): string
 {
 $clean = trim((string) preg_replace('/\s+/', ' ', $answerText));
 if ($clean === '') {
 return '';
 }

 $clean = rtrim($clean, ".!? \t\n\r\0\x0B");

 return $clean.'. I would keep the answer focused on the same details. I would add the true result without inventing new facts.';
 }

 private function runQueuedFeedback(InterviewSession $session): void
 {
 $this->app->call([new GenerateInterviewFeedback((int) $session->id, (int) $session->user_id), 'handle']);
 $this->assertSame('verified', $session->fresh()->feedback_status);
 }

 private function aiProvider(string $name, array $overrides = []): AiProvider
 {
 return AiProvider::create(array_merge([
 'name' => $name,
 'api_endpoint' => 'https://api.example.test/v1',
 'api_key' => Crypt::encryptString(strtolower(str_replace(' ', '-', $name)).'-test-key'),
 'status' => 'active',
 'is_primary' => false,
 'is_fallback' => false,
 ], $overrides));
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

 private function unsetEnvValue(string $key): void
 {
 if (! array_key_exists($key, $this->originalEnvValues)) {
 $this->originalEnvValues[$key] = getenv($key);
 }

 putenv($key);
 unset($_ENV[$key], $_SERVER[$key]);
 }
}
