<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FeedbackAuditLog;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Models\Score;
use App\Models\User;
use App\Services\AIService;
use App\Services\LocalFeedbackModelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FeedbackModelTrainingPipelineTest extends TestCase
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

 public function test_reviewed_answers_export_as_feedback_training_jsonl(): void
 {
 $category = Category::create(['title' => 'Job Interview']);
 $question = Question::create([
 'category_id' => $category->id,
 'question_text' => 'Tell me about a time you solved a customer issue.',
 'difficulty' => 'Medium',
 'type' => 'Behavioral',
 'expected_guide' => 'Use STAR and explain the final result.',
 'mapped_skills' => ['Customer Service', 'STAR Method'],
 ]);
 $session = InterviewSession::create([
 'user_id' => User::factory()->create()->id,
 'category_id' => $category->id,
 'difficulty' => 'Medium',
 'target_position' => 'Customer Service Representative',
 'status' => 'completed',
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'clarity_score' => 82,
 'relevance_score' => 86,
 'grammar_score' => 80,
 'professionalism_score' => 88,
 'overall_readiness_score' => 84,
 'star_method_score' => 75,
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I listened to the customer, checked the account, explained the delay, and resolved the issue before the end of the call.',
 'response_mode' => 'text',
 'ai_feedback' => 'The answer gave a clear action and result.',
 'score' => 84,
 'clarity_score' => 82,
 'relevance_score' => 86,
 'grammar_score' => 80,
 'audit_status' => 'approved',
 'star_analysis' => ['situation' => 'clear', 'task' => 'clear', 'action' => 'clear', 'result' => 'clear'],
 ]);

 $path = 'normalized/training/phpunit_feedback_train.jsonl';
 Storage::disk('datasets')->delete($path);
 Storage::disk('datasets')->delete('normalized/training/phpunit_feedback_train_manifest.json');

 FeedbackAuditLog::create([
 'interview_answer_id' => $answer->id,
 'action' => 'status_updated',
 'new_status' => 'approved',
 ]);

 $this->artisan('ai:export-feedback-training', ['--output' => $path])
 ->expectsOutput('Exported 0 feedback training rows to datasets:'.$path)
 ->assertSuccessful();

 $this->artisan('ai:export-feedback-training', ['--output' => $path, '--include-unreviewed' => true])
 ->expectsOutput('Exported 1 feedback training rows to datasets:'.$path)
 ->assertSuccessful();

 $unreviewed = json_decode(trim(Storage::disk('datasets')->get($path)), true);
 $this->assertSame('unreviewed_interview_answer', data_get($unreviewed, 'metadata.data_origin'));
 $this->assertSame([], data_get($unreviewed, 'metadata.human_verified_score_fields'));

 FeedbackAuditLog::create([
 'interview_answer_id' => $answer->id,
 'action' => 'verified_scores',
 'new_status' => 'approved',
 ]);

 $this->artisan('ai:export-feedback-training', ['--output' => $path])
 ->expectsOutput('Exported 1 feedback training rows to datasets:'.$path)
 ->assertSuccessful();

 $row = json_decode(trim(Storage::disk('datasets')->get($path)), true);

 $this->assertSame('Tell me about a time you solved a customer issue.', data_get($row, 'input.question'));
 $this->assertSame('Customer Service Representative', data_get($row, 'input.target_position'));
 $this->assertSame(84, data_get($row, 'output.score'));
 $this->assertSame(88, data_get($row, 'output.professionalism_score'));
 $this->assertSame(100, data_get($row, 'output.star_method_score'));
 $this->assertSame('partially_human_verified_interview_answer', data_get($row, 'metadata.data_origin'));
 $this->assertSame(['clarity_score', 'relevance_score', 'grammar_score'], data_get($row, 'metadata.human_verified_score_fields'));
 }

 public function test_trained_local_model_is_not_used_for_ai_only_feedback_provider(): void
 {
 foreach ([
 'AI_FEEDBACK_PROVIDER_PRIORITY' => 'localmodel,openai',
 'OPENAI_API_KEY' => '',
 'GEMINI_API_KEY' => '',
 'GROQ_API_KEY' => '',
 'COHERE_API_KEY' => '',
 ] as $key => $value) {
 $this->setEnvValue($key, $value);
 }

 $modelPath = storage_path('framework/testing/local-feedback-model.json');
 if (! is_dir(dirname($modelPath))) {
 mkdir(dirname($modelPath), 0775, true);
 }
 file_put_contents($modelPath, json_encode([
 'schema_version' => 1,
 'models' => ['score' => ['weights' => ['bias' => 0.8], 'fallback' => 80]],
 ]));

 config([
 'services.local_feedback_model.enabled' => true,
 'services.local_feedback_model.model_path' => $modelPath,
 'services.local_feedback_model.predict_script' => 'scripts/predict_feedback.py',
 ]);

 $method = new \ReflectionMethod(AIService::class, 'feedbackProviderPriority');
 $method->setAccessible(true);

 $providers = $method->invoke(null, 'openai');

 $this->assertSame('openai', $providers[0]?? null);
 $this->assertNotContains('localmodel', $providers);
 }

 public function test_local_feedback_fallback_uses_available_trained_model(): void
 {
 $question = 'Tell me about a time you solved a customer issue.';
 $answerText = 'I checked the account, explained the delay, and resolved the issue before the end of the call.';

 $this->app->instance(LocalFeedbackModelService::class, new class extends LocalFeedbackModelService
 {
 public function available(): bool
 {
 return true;
 }

 public function generateFeedback(array $sessionData, array $answersData): array
 {
 $question = (string) ($answersData[0]['question']?? '');
 $quote = 'I checked the account, explained the delay, and resolved the issue before the end of the call.';

 return [
 'per_question_feedback' => [
 [
 'id' => 1,
 'score' => 88,
 'clarity_score' => 86,
 'relevance_score' => 90,
 'grammar_score' => 84,
 'professionalism_score' => 89,
 'star_applicable' => true,
 'star_method_score' => 75,
 'evidence_quotes' => [$quote],
 'question_focus' => $question,
 'answer_alignment' => 'directly_addressed',
 'missing_criteria' => [],
 'ai_feedback' => 'For the question "'.$question.'", you said "'.$quote.'". That answered the question directly because it gave a clear action and result. Keep the same focus and add one number if available.',
 'better_sample_answer' => $quote,
 'follow_up_question' => 'What result would you add to make this answer stronger?',
 ],
 ],
 'session_feedback' => [
 'overall_summary' => 'Across the customer service answer, the response gave a clear action and result. The next focus is to add one measurable customer impact.',
 'strengths' => 'The answer gave a clear action and result.',
 'weaknesses' => 'It could add one measurable detail.',
 'improvement_suggestions' => 'Add a number or final customer impact.',
 ],
 ];
 }
 });

 $feedback = AIService::generateLocalFeedback(
 ['target_position' => 'Customer Service Representative', 'difficulty' => 'Medium'],
 [
 [
 'id' => 1,
 'question' => $question,
 'question_type' => 'Behavioral',
 'expected_guide' => 'Use STAR and explain the final result.',
 'mapped_skills' => ['Customer Service', 'STAR Method'],
 'category' => 'Job Interview',
 'target_position' => 'Customer Service Representative',
 'difficulty' => 'Medium',
 'answer' => $answerText,
 ],
 ]
 );

 $this->assertSame('localmodel', $feedback['_provider_key']);
 $this->assertSame(['localmodel'], $feedback['_providers_attempted']);
 $this->assertSame(1, data_get($feedback, 'per_question_feedback.0.id'));
 $this->assertSame('local_trained_model', data_get($feedback, 'per_question_feedback.0.evaluation_source'));
 $this->assertSame('verified', data_get($feedback, 'feedback_quality.status'));
 }

 public function test_unvalidated_local_model_is_blocked_from_runtime_scoring(): void
 {
 $modelPath = storage_path('framework/testing/phpunit-unvalidated-feedback-model.json');
 file_put_contents($modelPath, json_encode([
 'schema_version' => 2,
 'model_type' => 'hashed_linear_feedback_scorer_v2',
 'training_examples' => 2000,
 'models' => ['score' => ['weights' => ['bias' => 0.8], 'fallback' => 80]],
 'metrics' => ['score' => ['validation_mean_absolute_error' => null]],
 ]));

 config([
 'services.local_feedback_model.enabled' => true,
 'services.local_feedback_model.require_validation' => true,
 'services.local_feedback_model.model_path' => $modelPath,
 'services.local_feedback_model.predict_script' => 'scripts/predict_feedback.py',
 ]);

 $service = app(LocalFeedbackModelService::class);
 $quality = $service->qualityStatus();

 $this->assertFalse($service->available());
 $this->assertFalse($quality['production_ready']);
 $this->assertContains('missing_field_validation_metrics', $quality['reasons']);
 }

 public function test_only_validated_human_reviewed_model_passes_runtime_gate(): void
 {
 $modelPath = storage_path('framework/testing/phpunit-validated-feedback-model.json');
 $metrics = [];
 $models = [];
 foreach (['score', 'clarity_score', 'relevance_score', 'grammar_score', 'professionalism_score', 'star_method_score'] as $field) {
 $metrics[$field] = [
 'validation' => [
 'examples' => 100,
 'mean_absolute_error' => 4.5,
 'within_10_rate' => 0.97,
 'skill_score' => 0.35,
 ],
 ];
 $models[$field] = [
 'algorithm' => 'scaled_bagged_elastic_net_sgd',
 'fallback' => 80,
 'confidence' => 0.85,
 'weights' => ['bias' => 0.8],
 ];
 }
 file_put_contents($modelPath, json_encode([
 'schema_version' => 3,
 'model_type' => 'hashed_linear_feedback_scorer_v3',
 'validation_examples' => 100,
 'dataset_summary' => [
 'human_reviewed_ratio' => 1.0,
 'human_verified_field_ratios' => array_fill_keys(['score', 'clarity_score', 'relevance_score', 'grammar_score', 'professionalism_score', 'star_method_score'], 1.0),
 ],
 'quality_summary' => ['production_ready' => true],
 'models' => $models,
 'metrics' => $metrics,
 ]));

 config([
 'services.local_feedback_model.enabled' => true,
 'services.local_feedback_model.require_validation' => true,
 'services.local_feedback_model.model_path' => $modelPath,
 'services.local_feedback_model.predict_script' => 'scripts/predict_feedback.py',
 'services.local_feedback_model.min_validation_examples' => 20,
 'services.local_feedback_model.max_validation_mae' => 10,
 'services.local_feedback_model.min_validation_within_10_rate' => 0.95,
 'services.local_feedback_model.min_validation_skill' => 0.10,
 'services.local_feedback_model.min_human_reviewed_ratio' => 0.80,
 ]);

 $service = app(LocalFeedbackModelService::class);

 $this->assertTrue($service->available());
 $this->assertTrue($service->qualityStatus()['production_ready']);
 $this->assertTrue($service->qualityStatus()['quality_gate']['passed']);
 $this->assertSame(100, $service->qualityStatus()['thresholds']['minimum_validation_examples']);
 $this->assertSame(5.0, $service->qualityStatus()['thresholds']['maximum_validation_mae']);
 $this->assertSame(1.0, $service->qualityStatus()['thresholds']['minimum_human_reviewed_ratio']);
 $this->assertFalse($service->qualityStatus()['accuracy_guaranteed']);

 $artifact = json_decode((string) file_get_contents($modelPath), true);
 unset($artifact['dataset_summary']['human_verified_field_ratios']['star_method_score']);
 file_put_contents($modelPath, json_encode($artifact));

 $this->assertFalse($service->available());
 $this->assertContains('insufficient_human_verified_score_fields', $service->qualityStatus()['reasons']);

 $artifact['dataset_summary']['human_verified_field_ratios']['star_method_score'] = 1.0;
 unset($artifact['models']['grammar_score']);
 file_put_contents($modelPath, json_encode($artifact));

 $this->assertFalse($service->available());
 $this->assertContains('missing_field_models', $service->qualityStatus()['reasons']);
 }

 public function test_auto_train_command_exports_and_detects_pending_training(): void
 {
 $category = Category::create(['title' => 'Job Interview']);
 $question = Question::create([
 'category_id' => $category->id,
 'question_text' => 'Describe a time you improved a team process.',
 'difficulty' => 'Medium',
 'type' => 'Behavioral',
 'expected_guide' => 'Explain your action and the final result.',
 'mapped_skills' => ['Process Improvement'],
 ]);
 $session = InterviewSession::create([
 'user_id' => User::factory()->create()->id,
 'category_id' => $category->id,
 'difficulty' => 'Medium',
 'target_position' => 'Team Lead',
 'status' => 'completed',
 ]);
 Score::create([
 'interview_session_id' => $session->id,
 'clarity_score' => 78,
 'relevance_score' => 80,
 'grammar_score' => 82,
 'professionalism_score' => 84,
 'overall_readiness_score' => 80,
 'star_method_score' => 75,
 ]);
 $answer = InterviewAnswer::create([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'answer_text' => 'I reviewed the handoff notes, found repeated missing details, made a checklist, and the team finished reviews faster.',
 'response_mode' => 'text',
 'ai_feedback' => 'The answer showed action and a result.',
 'score' => 80,
 'clarity_score' => 78,
 'relevance_score' => 80,
 'grammar_score' => 82,
 'audit_status' => 'approved',
 ]);
 FeedbackAuditLog::create([
 'interview_answer_id' => $answer->id,
 'action' => 'verified_scores',
 'new_status' => 'approved',
 ]);

 $path = 'normalized/training/phpunit_auto_feedback_train.jsonl';
 Storage::disk('datasets')->delete($path);
 Storage::disk('datasets')->delete('normalized/training/phpunit_auto_feedback_train_manifest.json');

 $this->artisan('ai:auto-train-feedback-model', [
 '--dataset' => $path,
 '--output' => storage_path('framework/testing/phpunit-auto-feedback-model.json'),
 '--min-examples' => 1,
 '--dry-run' => true,
 '--force' => true,
 ])
 ->expectsOutput('Dry run complete: training would run now.')
 ->assertSuccessful();

 $this->assertTrue(Storage::disk('datasets')->exists($path));
 }

 public function test_train_command_writes_schema_v3_model_artifact(): void
 {
 $path = 'normalized/training/phpunit_stronger_feedback_train.jsonl';
 Storage::disk('datasets')->put($path, json_encode([
 'schema_version' => 1,
 'source' => 'interview_answers',
 'input' => [
 'question' => 'Tell me about a time you solved a customer issue.',
 'question_type' => 'Behavioral',
 'expected_guide' => 'Use STAR and explain the final result.',
 'mapped_skills' => ['Customer Service', 'STAR Method'],
 'category' => 'Job Interview',
 'target_position' => 'Customer Service Representative',
 'difficulty' => 'Medium',
 'answer' => 'I listened to the customer, checked the account, explained the delay, and resolved the issue before the end of the call.',
 'response_mode' => 'text',
 'voice_duration' => 0,
 'wpm' => 0,
 'filler_words_count' => 0,
 'pause_count' => 0,
 ],
 'output' => [
 'score' => 84,
 'clarity_score' => 82,
 'relevance_score' => 86,
 'grammar_score' => 80,
 'professionalism_score' => 88,
 'star_method_score' => 100,
 ],
 'metadata' => [
 'audit_status' => 'approved',
 'data_origin' => 'partially_human_verified_interview_answer',
 'label_policy' => 'admin_verified_clarity_relevance_grammar',
 'human_verified_score_fields' => ['clarity_score', 'relevance_score', 'grammar_score'],
 ],
 ], JSON_UNESCAPED_SLASHES)."\n");

 $modelPath = storage_path('framework/testing/phpunit-stronger-feedback-model.json');
 if (is_file($modelPath)) {
 unlink($modelPath);
 }

 $this->artisan('ai:train-feedback-model', [
 '--dataset' => $path,
 '--output' => $modelPath,
 '--min-examples' => 1,
 '--epochs' => 5,
 '--force' => true,
 ])->assertSuccessful();

 $model = json_decode((string) file_get_contents($modelPath), true);

 $this->assertSame(3, $model['schema_version']);
 $this->assertSame('hashed_linear_feedback_scorer_v3', $model['model_type']);
 $this->assertSame('scaled_bagged_elastic_net_sgd', data_get($model, 'models.score.algorithm'));
 $this->assertSame('sparse_rms_no_centering', data_get($model, 'feature_pipeline.scaling'));
 $this->assertGreaterThan(0, data_get($model, 'models.score.feature_count'));
 $this->assertNotEmpty(data_get($model, 'models.score.members'));
 $this->assertSame(0, data_get($model, 'validation_examples'));
 $this->assertFalse(data_get($model, 'quality_summary.production_ready'));
 $this->assertSame(0.0, data_get($model, 'dataset_summary.human_reviewed_ratio'));
 $this->assertSame(1.0, data_get($model, 'dataset_summary.human_verified_field_ratios.clarity_score'));
 $this->assertSame(0.0, data_get($model, 'dataset_summary.human_verified_field_ratios.professionalism_score'));
 $this->assertContains('insufficient_human_verified_score_fields', data_get($model, 'quality_summary.reasons'));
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
