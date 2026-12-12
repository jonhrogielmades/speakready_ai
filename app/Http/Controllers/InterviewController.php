<?php

namespace App\Http\Controllers;

use App\Exceptions\AiFeedbackProviderFailureException;
use App\Exceptions\InterviewFollowUpProviderFailureException;
use App\Exceptions\InterviewFeedbackLeaseLostException;
use App\Helpers\ActivityLogger;
use App\Jobs\GenerateInterviewFeedback;
use App\Jobs\GenerateAnswerProviderFeedback;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\GameLevel;
use App\Models\GameProgress;
use App\Models\InterviewAnswer;
use App\Models\InterviewSession;
use App\Models\Profile;
use App\Models\Question;
use App\Models\Score;
use App\Models\Setting;
use App\Models\UserOnboardingProgress;
use App\Services\AIService;
use App\Services\AiProviderEvaluationService;
use App\Services\AudioAcousticAnalysisService;
use App\Services\AudioDurationService;
use App\Services\ChallengePositionService;
use App\Services\CareerRoleSuggestionService;
use App\Services\DetailedFeedbackReviewService;
use App\Services\EvidenceBasedCoachingService;
use App\Services\InterviewConversationService;
use App\Services\InterviewCvParser;
use App\Services\InterviewQuestionAlignmentService;
use App\Services\JobPositionCategoryService;
use App\Services\LearningGameCertificateService;
use App\Services\LocalSpeechAssessmentService;
use App\Services\PendingVoiceRecordingService;
use App\Services\QuestionDatasetProvider;
use App\Services\QuestionIntentService;
use App\Services\TranscriptService;
use App\Services\TrustworthyAssessmentService;
use App\Services\VoiceTranscriptionProofService;
use App\Support\FeedbackCoachingRepair;
use App\Support\FeedbackSchema;
use App\Support\GameSchema;
use App\Support\InterviewAnswerSchema;
use App\Support\InterviewerAvatar;
use App\Support\InterviewSessionSchema;
use App\Support\InterviewScope;
use App\Support\QuestionSchema;
use App\Support\RuntimeConfiguration;
use App\Support\ScoreSchema;
use App\Support\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InterviewController extends Controller
{
 private const FEEDBACK_PROCESSING_LEASE_GRACE_SECONDS = 60;

 private const ACCEPTED_RESPONSE_MODES = ['text', 'voice', 'hybrid', 'voice_and_text'];

 private const VOICE_RESPONSE_MODES = ['voice', 'hybrid'];

 private const VOICE_RECORDING_MAX_KILOBYTES = 25600;

 private const VOICE_RECORDING_MIME_TYPES = 'audio/webm,audio/mp4,audio/mpeg,audio/mpga,audio/m4a,audio/x-m4a,audio/wav,audio/x-wav,audio/ogg,video/webm,video/mp4,application/octet-stream';

 public function suggestRoles(Request $request, CareerRoleSuggestionService $suggestions)
 {
  if (! SystemSettings::userCan('view_interview_content')) {
   abort(403);
  }

  foreach (['skills', 'interests'] as $field) {
   if (is_string($request->input($field))) {
    $request->merge([$field => preg_split('/[,;\n]+/', (string) $request->input($field), -1, PREG_SPLIT_NO_EMPTY) ?: []]);
   }
  }

  $validated = $request->validate([
   'skills' => ['nullable', 'array', 'max:12'],
   'skills.*' => ['string', 'max:60'],
   'interests' => ['nullable', 'array', 'max:12'],
   'interests.*' => ['string', 'max:60'],
   'qualifications' => ['nullable', 'string', 'max:500'],
   'experience_level' => ['nullable', Rule::in(['entry', 'mid', 'senior'])],
  ]);

  foreach (['skills', 'interests'] as $field) {
   $validated[$field] = array_values(array_unique(array_filter(array_map(
    fn ($value): string => trim((string) $value),
    $validated[$field] ?? []
   ))));
  }
  $validated['qualifications'] = trim((string) ($validated['qualifications'] ?? ''));
  $validated['experience_level'] = (string) ($validated['experience_level'] ?? '');

  if ($validated['skills'] === [] && $validated['interests'] === [] && $validated['qualifications'] === '') {
   return response()->json([
    'message' => 'Enter at least one skill, interest, or qualification to find role suggestions.',
    'errors' => ['skills' => ['Enter a skill, interest, or qualification.']],
   ], 422);
  }

  return response()->json($suggestions->suggest($validated));
 }

 public function start(Request $request)
 {
 if (! Auth::check()) {
 abort(403);
 }

 if (! SystemSettings::userCan('take_interview')) {
 return back()->with('error', 'Starting interviews is currently disabled by the administrator.');
 }

 $this->ensureInterviewRuntimeSchema();

 if (! Schema::hasTable('categories')) {
 return back()
 ->withErrors(['category_id' => 'Interview setup is not ready yet. Ask an admin to run the category setup first.'])
 ->withInput();
 }

 $validated = $request->validate([
 'category_id' => [
 'nullable',
 Rule::exists('categories', 'id')->where('status', 'active')->where('type', 'core'),
 ],
 'difficulty' => ['required', Rule::in(['easy', 'medium', 'hard'])],
 'target_position' => 'required|string|max:255',
 'job_category' => 'nullable|string|max:100',
 'question_seniority' => ['nullable', Rule::in(['all', 'entry', 'mid', 'senior'])],
 'custom_position' => 'nullable|string|max:255',
 'resume_text' => 'nullable|string|max:20000',
  'resume_file' => ['nullable', 'file', 'mimes:pdf,docx,txt', 'max:5120'],
 'job_description' => 'nullable|string|max:20000',
 'num_questions' => ['nullable', 'integer', Rule::in([1, 3, 5, 10])],
 'coach_focus_mode' => 'nullable|string|max:80',
 'response_mode' => ['nullable', Rule::in(self::ACCEPTED_RESPONSE_MODES)],
 'interviewer_avatar' => ['required', 'string', Rule::in(InterviewerAvatar::keys())],
 'interview_focus' => 'nullable|string|max:120',
 'time_limit' => ['nullable', 'integer', Rule::in([0, 1, 2, 3])],
 'question_types' => 'nullable|array',
 'question_types.*' => ['string', Rule::in(['Behavioral', 'Situational', 'Technical', 'Personal'])],
 'ai_provider' => 'nullable|string|max:40',
 'live_feedback_mode' => ['nullable', Rule::in(['coaching', 'real_interview'])],
 'camera_detection' => 'nullable|boolean',
 'camera_coaching' => 'nullable|boolean',
 'separate_language_scoring' => 'nullable|boolean',
 'extended_time' => 'nullable|boolean',
 'captions' => 'nullable|boolean',
 'reduced_distraction' => 'nullable|boolean',
 'simplified_questions' => 'nullable|boolean',
 ]);

  if ($request->hasFile('resume_file')) {
   $validated['resume_text'] = app(InterviewCvParser::class)->parse($request->file('resume_file'));
  }
  unset($validated['resume_file']);

 $validated['response_mode'] = $this->normalizeResponseMode($validated['response_mode']?? 'voice');
 $questionOptions = collect([1, 3, 5, 10]);
 $maxQuestions = (int) SystemSettings::value('int_max_questions', 10);
 $maxQuestions = $questionOptions->contains($maxQuestions)? $maxQuestions: 10;
 $defaultQuestions = (int) SystemSettings::value('int_default_questions', 10);
 if (! $questionOptions->contains($defaultQuestions) || $defaultQuestions > $maxQuestions) {
 $defaultQuestions = (int) ($questionOptions->filter(fn (int $count): bool => $count <= $maxQuestions)->last()?: 10);
 }
 $requestedQuestionCount = (int) ($validated['num_questions']?? $defaultQuestions);
 if ($requestedQuestionCount > $maxQuestions) {
 return back()
 ->withErrors(['num_questions' => "The maximum questions allowed by the administrator is {$maxQuestions}."])
 ->withInput();
 }
 $validated['num_questions'] = $requestedQuestionCount;
 $validated['time_limit'] = (int) ($validated['time_limit']?? SystemSettings::value('int_time_limit', 0));

 $category = $this->resolveInterviewCategory($validated['category_id']?? null);

 if (! $category ||! $this->isSupportedInterviewCategory($category)) {
 return back()
 ->withErrors(['category_id' => 'Only job interview practice is available.'])
 ->withInput();
 }

 $position = trim((string) $validated['target_position']);
 if (strcasecmp($position, 'Other') === 0) {
  $position = trim((string) ($validated['custom_position']?? ''));
  if ($position === '') {
   return back()
    ->withErrors(['custom_position' => 'Enter the job title you want to practise for.'])
    ->withInput();
  }
 }

 if ($message = $this->scenarioTargetMismatchMessage($category, $position)) {
 return back()
 ->withErrors(['target_position' => $message])
 ->withInput();
 }

 $submittedJobCategory = trim((string) ($validated['job_category']?? ''));
 $positionCategories = app(JobPositionCategoryService::class);
 if ($submittedJobCategory !== '' && ! $positionCategories->isAvailableCategory($submittedJobCategory)) {
  return back()
   ->withErrors(['job_category' => 'Choose a valid job category.'])
   ->withInput();
 }
 $matchedJobCategory = $positionCategories->categoryFor($position);
 if ($matchedJobCategory !== null && $submittedJobCategory !== '' && $submittedJobCategory !== $matchedJobCategory) {
  return back()
   ->withErrors(['job_category' => "{$position} belongs to {$matchedJobCategory}. Choose that job category to continue."])
   ->withInput();
 }
 $jobCategory = $matchedJobCategory?? ($submittedJobCategory?: JobPositionCategoryService::OTHER_CATEGORY);

 $questionTypes = $validated['question_types']?? [];

 $validated['interview_focus'] = $this->interviewFocus(
 $this->interviewFocusForCategory($category, $validated['interview_focus']?? null)
 );
 $pressureMode = false;

 $profilePreferences = Profile::forUser((int) Auth::id())->inclusive_preferences?? [];
 $cameraDetectionEnabled = filter_var(
 $validated['camera_detection']?? $validated['camera_coaching']?? data_get($profilePreferences, 'camera_detection', data_get($profilePreferences, 'camera_coaching', false)),
 FILTER_VALIDATE_BOOLEAN
 );
 $accommodationProfile = [
 'camera_detection' => $cameraDetectionEnabled,
 'camera_coaching' => $cameraDetectionEnabled,
 'separate_language_scoring' => filter_var($validated['separate_language_scoring']?? data_get($profilePreferences, 'separate_language_scoring', false), FILTER_VALIDATE_BOOLEAN),
 'extended_time' => filter_var($validated['extended_time']?? data_get($profilePreferences, 'extended_time', false), FILTER_VALIDATE_BOOLEAN),
 'captions' => filter_var($validated['captions']?? data_get($profilePreferences, 'captions', false), FILTER_VALIDATE_BOOLEAN),
 'reduced_distraction' => filter_var($validated['reduced_distraction']?? data_get($profilePreferences, 'reduced_distraction', false), FILTER_VALIDATE_BOOLEAN),
 'simplified_questions' => filter_var($validated['simplified_questions']?? data_get($profilePreferences, 'simplified_questions', false), FILTER_VALIDATE_BOOLEAN),
 ];
 if ($accommodationProfile['extended_time'] && (int) ($validated['time_limit']?? 0) > 0) {
 $validated['time_limit'] = min(3, (int) $validated['time_limit'] + 1);
 }
 $assessmentMode = ($validated['live_feedback_mode']?? 'coaching') === 'real_interview'? 'assessment': 'coached';

 $userId = (int) Auth::id();
 $startFingerprint = hash('sha256', serialize([
  'category_id' => (int) $category->id,
  'validated' => $validated,
  'position' => $position,
  'job_category' => $jobCategory,
  'question_types' => $questionTypes,
  'accommodations' => $accommodationProfile,
 ]));
 $recentStartKey = "interview:start:recent:{$userId}:{$startFingerprint}";
 $startLock = Cache::lock("interview:start:user:{$userId}", 600);

 try {
  $startLock->block(10);
 } catch (LockTimeoutException) {
  return back()
   ->withErrors(['interview' => 'Your interview is still being prepared. Please wait a moment before trying again.'])
   ->withInput();
 }

 try {
 $recentSessionId = (int) Cache::get($recentStartKey, 0);
 if ($recentSessionId > 0) {
  $recentSession = InterviewSession::query()
   ->whereKey($recentSessionId)
   ->where('user_id', $userId)
   ->where('status', 'in_progress')
   ->first();

  if ($recentSession) {
   session()->forget([
    'game_level_id',
    'active_interview_provider',
    'active_interview_feedback_provider',
   ]);
   session([
    'active_interview_id' => $recentSession->id,
    'active_interview_context' => 'interview',
   ]);

   return redirect()->route('interview.session');
  }

  Cache::forget($recentStartKey);
 }

 $sessionAttributes = [
 'user_id' => Auth::id(),
 'category_id' => $category->id,
 'difficulty' => $validated['difficulty'],
 'target_position' => $position,
 'job_category' => $jobCategory,
 'question_seniority' => $validated['question_seniority']?? 'all',
 'resume_text' => $validated['resume_text']?? null,
 'job_description' => $validated['job_description']?? null,
 'num_questions' => $validated['num_questions'],
 'coach_focus_mode' => $validated['coach_focus_mode']?? 'balanced',
 'response_mode' => $validated['response_mode']?? 'text',
 'interviewer_avatar' => $validated['interviewer_avatar'],
 'interview_focus' => $validated['interview_focus']?? 'Job Interview',
 'time_limit' => $validated['time_limit'],
 'question_types' =>! empty($questionTypes)? json_encode($questionTypes): null,
 'ai_assistance_level' => 'standard',
 'live_feedback_mode' => $validated['live_feedback_mode']?? 'coaching',
 'pressure_mode' => $pressureMode,
 'assessment_mode' => $assessmentMode,
 'accommodation_profile' => $accommodationProfile,
 'score_eligible' => $assessmentMode === 'assessment',
 'status' => 'in_progress',
 ];

 $requestedProvider = AIService::normalizeProviderKey($validated['ai_provider']?? null);
 $questionProvider = AIService::defaultProviderKey($requestedProvider);
 if ($questionProvider === 'local') {
  $questionProvider = AIService::defaultProviderKey();
 }
 $openingSession = new InterviewSession($sessionAttributes);
 $openingSession->setRelation('category', $category);
 $questionPreparationDeadlineAt = microtime(true) + 220;
 $questionDataset = $this->datasetForSession($openingSession);
 $spokenPosition = trim(preg_replace('/\s+/u', ' ', $position)?? $position);
 $openingIntroText = "Hi, nice to meet you. I will be your AI interviewer for the {$spokenPosition} interview. Tell me about yourself.";

 $preparedQuestions = $this->prepareInterviewQuestionSet(
  $openingSession,
  $questionProvider,
  $questionDataset,
  $openingIntroText,
  $questionPreparationDeadlineAt
 );
 if (count($preparedQuestions) !== $requestedQuestionCount) {
  $providerAvailable = AIService::providerIsConfigured(AIService::defaultProviderKey());
  return back()->withErrors([
   'ai_provider' => $providerAvailable
    ? "The AI providers could not prepare all {$requestedQuestionCount} role-specific questions. Please try again."
    : 'No AI provider is configured to generate the remaining role-specific questions. Ask an admin to enable a provider.',
  ])->withInput();
 }

 try {
  $session = DB::transaction(function () use ($sessionAttributes, $category, $openingIntroText, $validated, $preparedQuestions, $questionTypes) {
   $session = InterviewSession::create($sessionAttributes);
   $openingQuestion = $this->createInterviewQuestion(
    $session,
    $category,
    $openingIntroText,
    $validated['difficulty'],
    ['Personal'],
    0,
    [
     'question_type' => 'Personal',
     'expected_guide' => 'Give a concise overview of who you are, your relevant background or experience, and how it connects to the role or opportunity. Share only interview-appropriate personal details.',
     'mapped_skills' => ['self_introduction', 'communication_clarity', 'professional_presence'],
     'source_name' => 'SpeakReady interview opening',
     'source_url' => null,
     'source_type' => 'real_interview_opening',
     'ai_provider' => null,
    ]
   );
   if (! $openingQuestion) {
    throw new \RuntimeException('The AI interview opening could not be saved.');
   }

   foreach ($preparedQuestions as $index => $preparedQuestion) {
    $metadata = $this->aiGeneratedQuestionSourceMetadata($preparedQuestion['provider']);
    $metadata['target_position'] = trim((string) $session->target_position);
    $metadata['position_key'] = $this->questionBankPositionKey($session->target_position);
    $metadata['language_code'] = $this->questionBankLanguageCode();
    $metadata['reuse_context_key'] = $this->questionBankContextKey($session);
    $metadata['is_reusable'] = $this->questionBankSourceIsReusable($session);
    if ($preparedQuestion['type'] !== null) {
     $metadata['question_type'] = $preparedQuestion['type'];
    }
    foreach (['expected_guide', 'mapped_skills', 'exemplar_answer'] as $field) {
     if (array_key_exists($field, $preparedQuestion)) {
      $metadata[$field] = $preparedQuestion[$field];
     }
    }
    $question = $this->createInterviewQuestion(
     $session,
     $category,
     $preparedQuestion['text'],
     $validated['difficulty'],
     $questionTypes,
     $index + 1,
     $metadata,
     ! isset($preparedQuestion['bank_question_id'])
    );
    if (! $question) {
     throw new \RuntimeException('An AI interview question could not be saved.');
    }
   }

   return $session;
  }, 3);
 } catch (\Throwable $error) {
  Log::error('AI interview question set could not be saved.', [
   'user_id' => Auth::id(),
   'error_type' => $error::class,
  ]);

  return back()->withErrors(['ai_provider' => 'The AI interview questions could not be saved. Please try again.'])->withInput();
 }

 $this->discardActiveInterviewSessions(Auth::id(), $session->id);

 session()->forget([
 'game_level_id',
 'active_interview_provider',
 'active_interview_feedback_provider',
 ]);
 session([
 'active_interview_id' => $session->id,
 'active_interview_context' => 'interview',
 ]);

 ActivityLogger::log(
 Auth::user(),
 'interview_started',
 Auth::user()->name." started a new mock interview session in category '{$category->title}'.",
 $request->ip(),
 true,
 [
 'title' => 'Interview Started',
 'message' => "You started a new mock interview session in category '{$category->title}'.",
 'icon' => 'fa-play',
 'type' => 'info',
 ]
 );

 Cache::put($recentStartKey, (int) $session->id, now()->addSeconds(30));

 return redirect()->route('interview.session');
 } finally {
  $startLock->release();
 }
 }

 public function answer(Request $request)
 {
 $this->ensureInterviewRuntimeSchema();

  if ($error = $this->restoreReferencedVoiceRecording($request)) {
   return $error;
  }

 $validated = $request->validate([
 'session_id' => 'nullable|exists:interview_sessions,id',
 'question_id' => 'required|exists:questions,id',
 'answer_text' => 'nullable|string|max:20000',
 'speech_transcript' => 'nullable|string|max:20000',
 'transcript_timeline' => 'nullable|string|max:50000',
 'observation_data' => 'nullable|string|max:250000',
 'pronunciation_analysis' => 'nullable|string|max:100000',
 'paste_event_count' => 'nullable|integer|min:0|max:500',
 'pasted_character_count' => 'nullable|integer|min:0|max:20000',
 'response_mode' => ['nullable', Rule::in(self::ACCEPTED_RESPONSE_MODES)],
 'is_skipped' => 'nullable',
 'timed_out' => 'nullable',
 'elapsed_seconds' => 'nullable|integer|min:0|max:7200',
 'wpm' => 'nullable|integer|min:0|max:400',
 'voice_duration' => 'nullable|integer|min:0|max:7200',
 'voice_audio' => $this->voiceRecordingUploadRules(),
  'voice_recording_reference' => 'nullable|string|max:4096',
 'voice_recording_duration_seconds' => 'nullable|integer|min:0|max:7200',
 'voice_recording_transcription_status' => 'nullable|string|max:40',
 'voice_transcription_proof' => 'nullable|string|max:4096',
 'filler_words_count' => 'nullable|integer|min:0|max:500',
 'pause_count' => 'nullable|integer|min:0|max:500',
 'confidence_score' => 'nullable|integer|min:0|max:100',
 'self_reported_confidence' => 'nullable|integer|min:0|max:100',
 'eye_contact_score' => 'nullable|integer|min:0|max:100',
 'posture_score' => 'nullable|integer|min:0|max:100',
 'notes' => 'nullable|string|max:10000',
 ]);

 $session = $this->activeInterviewSession($validated['session_id']?? null, $validated['question_id']);
 if (! $session) {
 return response()->json(['error' => 'No active session'], session('active_interview_id')? 403: 400);
 }

 $question = $this->questionForSession($validated['question_id'], $session);
 if (! $question) {
 return response()->json(['error' => 'Question does not belong to this interview session.'], 403);
 }
 if ($this->hasPreparedInterviewQuestionSet($session) && ! $this->canSubmitPreparedInterviewQuestion($session, $question)) {
  return response()->json(['error' => 'Answer the current interview question before moving ahead.'], 409);
 }

 $validated['response_mode'] = $this->normalizeResponseMode($session->response_mode?? 'text');

 $answerText = $this->cleanTranscribedAnswer($validated['answer_text']?? '');
 if (! $this->answerSubmissionHasContent($validated, $answerText)) {
 return response()->json([
 'message' => 'Please record, transcribe, type, skip, or wait for the timer before submitting this answer.',
 'errors' => [
 'answer_text' => ['Please provide an answer before submitting.'],
 ],
 ], 422);
 }

 try {
 $this->persistInterviewAnswer($session, $question, $validated, $answerText);
 } catch (\Throwable $error) {
 Log::error('Interview answer save failed.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'error_type' => $error::class,
 'message' => Str::limit($this->safeDatabaseErrorMessage($error), 300),
 ]);

 return response()->json([
 'error' => 'We could not save your answer. Please try again.',
 ], 500);
 }

 if (array_key_exists('notes', $validated)) {
 InterviewSession::whereKey($session->id)
 ->where('user_id', Auth::id())
 ->where('status', 'in_progress')
 ->update(['notes' => $validated['notes']]);
 }

 return response()->json(['success' => true]);
 }

 public function saveSessionState(Request $request)
 {
 $this->ensureInterviewRuntimeSchema();

 $session = $this->activeInterviewSession();
 if (! $session) {
 return response()->json(['error' => 'No active session'], session('active_interview_id')? 403: 400);
 }

 $validated = $request->validate([
 'notes' => 'nullable|string|max:10000',
 'duration_seconds' => 'nullable|integer|min:0|max:28800',
 'current_question_index' => 'nullable|integer|min:0|max:200',
 'session_state' => 'nullable|string|max:500000',
 ]);

 $saved = DB::transaction(function () use ($session, $validated): bool {
 $lockedSession = InterviewSession::whereKey($session->id)
 ->where('user_id', Auth::id())
 ->where('status', 'in_progress')
 ->lockForUpdate()
 ->first();

 if (! $lockedSession) {
 return false;
 }

 $currentQuestionIndex = $this->hasPreparedInterviewQuestionSet($lockedSession)
  ? min(
   (int) $lockedSession->num_questions,
   (int) $lockedSession->current_question_index,
   InterviewAnswer::where('interview_session_id', $lockedSession->id)
    ->whereNull('retry_of_answer_id')
    ->count()
  )
  : ($validated['current_question_index']?? $lockedSession->current_question_index);
 $lockedSession->forceFill([
 'notes' => $validated['notes']?? $lockedSession->notes,
 'duration_seconds' => $validated['duration_seconds']?? $lockedSession->duration_seconds,
 'current_question_index' => $currentQuestionIndex,
 'session_state' => $validated['session_state']?? $lockedSession->session_state,
 ])->save();

 return true;
 }, 3);

 if (! $saved) {
 return response()->json(['error' => 'Interview session is no longer active.'], 409);
 }

 return response()->json(['success' => true]);
 }

 public function coachAnswer(Request $request)
 {
 $this->ensureInterviewRuntimeSchema();

 $validated = $request->validate([
 'session_id' => 'nullable|exists:interview_sessions,id',
 'question_id' => 'required|exists:questions,id',
 ]);

 $session = $this->activeInterviewSession($validated['session_id']?? null, $validated['question_id']);
 if (! $session) {
 return response()->json(['error' => 'No active session'], session('active_interview_id')? 403: 400);
 }

 if (strtolower((string) ($session->live_feedback_mode?? 'coaching')) === 'real_interview') {
 return response()->json(['error' => 'AI Coach is available only when Coaching On is selected.'], 403);
 }

 $question = $this->questionForSession($validated['question_id'], $session);
 if (! $question) {
 return response()->json(['error' => 'Question does not belong to this interview session.'], 403);
 }

 $provider = $this->bestEvaluatedInterviewProvider(
 'question_generation',
 session('active_interview_provider', AIService::defaultProviderKey())
 );
 session(['active_interview_provider' => $provider]);

 try {
 $coachAnswer = AIService::generateCoachPossibleAnswer(
 $session,
 $question,
 $provider,
 $this->currentLanguageConfig()
 );
 } catch (\Throwable $error) {
 Log::warning('Interview AI Coach answer generation failed; using local fallback.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'provider' => $provider,
 'error_type' => $error::class,
 ]);

 $coachAnswer = [
 'possible_answer' => AIService::fallbackCoachPossibleAnswer($session, $question),
 'source' => 'local',
 'provider' => 'local',
 ];
 }

 return response()->json([
 'success' => true,
 'question_id' => $question->id,
 'possible_answer' => $coachAnswer['possible_answer']?? '',
 'source' => $coachAnswer['source']?? 'ai',
 'provider' => $coachAnswer['provider']?? $provider,
 ]);
 }

 public function chatReply(Request $request)
 {
 $this->ensureInterviewRuntimeSchema();

  if ($error = $this->restoreReferencedVoiceRecording($request)) {
   return $error;
  }

 $validated = $request->validate([
 'session_id' => 'nullable|exists:interview_sessions,id',
 'answer_text' => 'nullable|string|max:20000',
 'speech_transcript' => 'nullable|string|max:20000',
 'conversation_context' => 'nullable|string|max:50000',
 'transcript_timeline' => 'nullable|string|max:50000',
 'observation_data' => 'nullable|string|max:250000',
 'pronunciation_analysis' => 'nullable|string|max:100000',
 'paste_event_count' => 'nullable|integer|min:0|max:500',
 'pasted_character_count' => 'nullable|integer|min:0|max:20000',
 'question_id' => 'required|exists:questions,id',
 'resume_saved_answer' => 'nullable|boolean',
 'response_mode' => ['nullable', Rule::in(self::ACCEPTED_RESPONSE_MODES)],
 'is_skipped' => 'nullable',
 'timed_out' => 'nullable',
 'elapsed_seconds' => 'nullable|integer|min:0|max:7200',
 'wpm' => 'nullable|integer|min:0|max:400',
 'voice_duration' => 'nullable|integer|min:0|max:7200',
 'voice_audio' => $this->voiceRecordingUploadRules(),
  'voice_recording_reference' => 'nullable|string|max:4096',
 'voice_recording_duration_seconds' => 'nullable|integer|min:0|max:7200',
 'voice_recording_transcription_status' => 'nullable|string|max:40',
 'voice_transcription_proof' => 'nullable|string|max:4096',
 'filler_words_count' => 'nullable|integer|min:0|max:500',
 'pause_count' => 'nullable|integer|min:0|max:500',
 'confidence_score' => 'nullable|integer|min:0|max:100',
 'self_reported_confidence' => 'nullable|integer|min:0|max:100',
 'eye_contact_score' => 'nullable|integer|min:0|max:100',
 'posture_score' => 'nullable|integer|min:0|max:100',
 'is_final_question' => 'nullable',
 ]);

 $session = $this->activeInterviewSession($validated['session_id']?? null, $validated['question_id']);
 if (! $session) {
 return response()->json(['error' => 'No active session'], session('active_interview_id')? 403: 400);
 }
 $followUpEnabled = Setting::enabled('int_follow_up');

 $question = $this->questionForSession($validated['question_id'], $session);
 if (! $question) {
 return response()->json(['error' => 'Question does not belong to this interview session.'], 403);
 }
 $preparedQuestionSet = $this->hasPreparedInterviewQuestionSet($session);
 if (! $followUpEnabled && ! $preparedQuestionSet) {
 return response()->json([
 'success' => false,
 'error_code' => 'ai_interview_follow_up_disabled',
 'error' => 'AI follow-up questions are disabled. Enable AI interviewer follow-ups and try again.',
 ], 503);
 }
 $chatReplyLock = Cache::lock("interview:chat-reply:{$session->id}:{$question->id}", 180);
 try {
 $chatReplyLock->block(30);
 } catch (LockTimeoutException) {
 $answerSaved = InterviewAnswer::where('interview_session_id', $session->id)
 ->where('question_id', $question->id)
 ->whereNull('retry_of_answer_id')
 ->exists();

 return response()->json([
 'success' => false,
 'answer_saved' => $answerSaved,
 'error_code' => 'ai_interview_follow_up_preparing',
 'error' => 'The next question is still being prepared. Please try again shortly.',
 ], 409);
 }

 try {
 $session->refresh();
 if ($session->status !== 'in_progress') {
 return response()->json(['error' => 'Interview session is no longer active.'], 409);
 }
 if ($preparedQuestionSet && ! $this->canSubmitPreparedInterviewQuestion($session, $question)) {
  return response()->json(['error' => 'Answer the current interview question before moving ahead.'], 409);
 }

 $resumeSavedAnswer = (bool) ($validated['resume_saved_answer']?? false);
 $validated['response_mode'] = $this->normalizeResponseMode($session->response_mode?? 'text');
 $answerText = $this->cleanTranscribedAnswer($validated['answer_text']?? '');
 $previousAnswer = InterviewAnswer::where('interview_session_id', $session->id)
 ->where('question_id', $question->id)
 ->whereNull('retry_of_answer_id')
 ->first();
 if ($resumeSavedAnswer && ! $previousAnswer) {
 return response()->json(['error' => 'No saved answer was found for this question. Please submit your answer.'], 409);
 }
 if (! $resumeSavedAnswer && ! $this->answerSubmissionHasContent($validated, $answerText)) {
 return response()->json([
 'message' => 'Please record, transcribe, type, skip, or wait for the timer before submitting this answer.',
 'errors' => [
 'answer_text' => ['Please provide an answer before submitting.'],
 ],
 ], 422);
 }
 $previousAnswerSignature = $previousAnswer? $this->interviewAnswerTurnSignature($previousAnswer): null;

 // 1. Save User's Answer
 try {
 $answer = $resumeSavedAnswer
 ? $previousAnswer
 : $this->persistInterviewAnswer($session, $question, $validated, $answerText);
 } catch (\Throwable $error) {
 Log::error('Interview chat answer save failed.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'error_type' => $error::class,
 'message' => Str::limit($this->safeDatabaseErrorMessage($error), 300),
 ]);

 return response()->json([
 'error' => 'We could not save your answer. Please try again.',
 ], 500);
 }

 // Build the next turn from the answer that was actually saved. The submitted
 // text may differ from the verified voice transcript or a cleaned hybrid edit.
 $interviewerInputText = $this->answerTextForFeedback($answer);
 if ($interviewerInputText === '' && (bool) ($answer->timed_out?? false)) {
 $interviewerInputText = '(No answer before the time limit)';
 }
 $questionSequence = $this->orderedQuestionsForSession($session);
 $currentQuestionIndex = $this->questionIndexInSequence($questionSequence, $question);
 $targetQuestionCount = $this->targetQuestionCountForSession($session);

 if ($currentQuestionIndex === null) {
 return response()->json(['error' => 'This question is not in the active interview sequence.'], 409);
 }

 $existingNextQuestion = $this->nextQuestionInSequence($questionSequence, $currentQuestionIndex, $targetQuestionCount);
 if ($existingNextQuestion) {
 if ($this->isPreparedInterviewQuestionSequence($questionSequence, $session)) {
  $adaptiveNextQuestion = null;
  // A retried request must reuse the question chosen by the first request.
  // If that request stopped after saving the answer, the prepared role question
  // remains a safe next turn without another provider call.
  if ($followUpEnabled && ! $resumeSavedAnswer && $previousAnswer === null) {
   $adaptiveNextQuestion = $this->tryAdaptivePreparedInterviewQuestion(
    $session,
    $existingNextQuestion,
    $interviewerInputText,
    $questionSequence,
    $currentQuestionIndex,
    $targetQuestionCount
   );
  }
  $revealedIndex = InterviewAnswer::where('interview_session_id', $session->id)
   ->whereNull('retry_of_answer_id')
   ->count();
  $session->forceFill(['current_question_index' => min($targetQuestionCount - 1, $revealedIndex)])->save();

  return $this->nextQuestionResponse($adaptiveNextQuestion ?? $existingNextQuestion);
 }

 $nextQuestionAlreadyAnswered = InterviewAnswer::where('interview_session_id', $session->id)
 ->where('question_id', $existingNextQuestion->id)
 ->whereNull('retry_of_answer_id')
 ->exists();

 // A retried request can arrive after its first response was lost. Reuse the
 // question already generated for the same saved answer, keeping its ID valid.
 // Once the next question has an answer, its wording is part of the record.
 if (($nextQuestionAlreadyAnswered
 || ($previousAnswerSignature !== null
 && hash_equals($previousAnswerSignature, $this->interviewAnswerTurnSignature($answer))
 && (int) ($session->current_question_index?? 0) > $currentQuestionIndex))
  && (! in_array($existingNextQuestion->source_type, ['local_question_fallback', 'local_follow_up_fallback', 'validated_local_follow_up'], true)
 || $nextQuestionAlreadyAnswered)) {
 return $this->nextQuestionResponse($existingNextQuestion);
 }
 }

 if ($currentQuestionIndex >= $targetQuestionCount - 1) {
 $updated = DB::transaction(function () use ($session, $currentQuestionIndex) {
 $lockedSession = InterviewSession::whereKey($session->id)
 ->where('user_id', Auth::id())
 ->where('status', 'in_progress')
 ->lockForUpdate()
 ->first();
 if (! $lockedSession) {
 return false;
 }

 $lockedSession->forceFill(['current_question_index' => $currentQuestionIndex])->save();

 return true;
 }, 3);

 if (! $updated) {
 return response()->json(['error' => 'Interview session is no longer active.'], 409);
 }

 return response()->json([
 'success' => true,
 'interview_completed' => true,
 ]);
 }

 // 2. Fetch Conversation History
 $history = InterviewAnswer::with('question')
 ->where('interview_session_id', $session->id)
 ->whereNull('retry_of_answer_id')
 ->orderBy('created_at', 'asc')
 ->orderBy('id', 'asc')
 ->get()
 ->map(function ($ans) {
 return [
 'question' => $ans->question->question_text?? '',
 'answer' => $this->answerTextForFeedback($ans),
 ];
 })->toArray();

 // 3. Generate Follow-up via AI
 $provider = $this->bestEvaluatedInterviewProvider(
 'question_generation',
 session('active_interview_provider', AIService::defaultProviderKey())
 );
 // Give configured APIs a fresh chance even if historical evaluation has no
 // current passing provider.
 if ($provider === 'local' || ! AIService::providerIsSupported($provider)) {
 $provider = AIService::defaultProviderKey();
 }
 session(['active_interview_provider' => $provider]);
 $isFinal = $currentQuestionIndex >= $targetQuestionCount - 2;
 $requiredQuestionType = $this->selectedQuestionTypeForIndex($session, $currentQuestionIndex + 1);

 $spokenQuestionTexts = $questionSequence->take($currentQuestionIndex + 1)->pluck('question_text')
 ->map(fn ($text) => $this->normalizedQuestionText((string) $text))->all();
 $followUpText = '';
 try {
 // Persisted questions and answers are the authoritative conversation.
 $usedProvider = null;
 $followUpText = AIService::generateChatReply(
 $session, $history, $interviewerInputText, $provider, $isFinal, $this->currentLanguageConfig(), [], null, $requiredQuestionType,
  function (string $reply) use ($session, $interviewerInputText, $history, $requiredQuestionType, $spokenQuestionTexts): bool|string {
  $rejectionGate = null;
  if (! $this->isReliableInterviewFollowUpText($reply, $session, $interviewerInputText, $history, false, true, $rejectionGate)) {
  Log::warning('AI interview follow-up candidate rejected.', ['session_id' => $session->id, 'gate' => $rejectionGate?? 'reliability']);
  return $rejectionGate?? 'reliability';
  }
  if ($requiredQuestionType !== null && ! $this->questionMatchesSelectedType($reply, $requiredQuestionType)) {
  Log::warning('AI interview follow-up candidate rejected.', ['session_id' => $session->id, 'gate' => 'question_type']);
  return 'question_type';
  }
  if (in_array($this->normalizedQuestionText($reply), $spokenQuestionTexts, true)) {
  Log::warning('AI interview follow-up candidate rejected.', ['session_id' => $session->id, 'gate' => 'duplicate']);
  return 'duplicate';
  }

  return true;
  },
 $usedProvider
 );
 $provider = $usedProvider?? $provider;
 session(['active_interview_provider' => $provider]);
 } catch (InterviewFollowUpProviderFailureException $error) {
 Log::warning('AI interview follow-up providers could not produce a reliable next question.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'provider' => $provider,
 'error_type' => $error::class,
 ]);
 } catch (\Throwable $error) {
 Log::warning('Interview follow-up generation failed before an AI next question was prepared.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'provider' => $provider,
 'error_type' => $error::class,
 ]);
 }

 $followUpText = trim((string) $followUpText);
 $usingLocalFollowUp = $followUpText === '' || ! $usedProvider || ! AIService::providerIsConfigured($usedProvider);
 if ($usingLocalFollowUp) {
  $followUpText = $this->localInterviewFollowUpText(
   $session, $history, $interviewerInputText, $isFinal, $requiredQuestionType, $spokenQuestionTexts
  ) ?? '';
  if ($followUpText === '') {
   return $this->aiInterviewFollowUpUnavailableResponse();
  }
  Log::warning('AI interview follow-up used a validated local backup question.', [
   'session_id' => $session->id,
   'question_id' => $question->id,
   'required_type' => $requiredQuestionType,
  ]);
 }

 try {
 return DB::transaction(function () use ($session, $question, $followUpText, $provider, $targetQuestionCount, $requiredQuestionType, $usingLocalFollowUp) {
 $lockedSession = InterviewSession::with('category')
 ->where('user_id', Auth::id())
 ->where('status', 'in_progress')
 ->lockForUpdate()
 ->find($session->id);

 if (! $lockedSession) {
 return response()->json(['error' => 'Interview session is no longer active.'], 409);
 }

 $questionSequence = $this->orderedQuestionsForSession($lockedSession);
 $currentQuestionIndex = $this->questionIndexInSequence($questionSequence, $question);

 if ($currentQuestionIndex === null) {
 return response()->json(['error' => 'This question is not in the active interview sequence.'], 409);
 }

 if ($currentQuestionIndex >= $targetQuestionCount - 1) {
 $lockedSession->update([
 'current_question_index' => $currentQuestionIndex,
 ]);

 return response()->json([
 'success' => true,
 'interview_completed' => true,
 ]);
 }

  // 4. Save the next question. Unanswered future drafts are replaced below.
 $existingQuestionTexts = $questionSequence->take($currentQuestionIndex + 1)->pluck('question_text')
 ->map(fn ($text) => $this->normalizedQuestionText((string) $text))->all();
 $safeFollowUpText = $followUpText;
 if (in_array($this->normalizedQuestionText($safeFollowUpText), $existingQuestionTexts, true)) {
  return $this->aiInterviewFollowUpUnavailableResponse(
   'The next question repeated an earlier question. Please try again.'
   );
 }
 $nextQuestionIndex = min($currentQuestionIndex + 1, $targetQuestionCount - 1);
 $this->deleteUnansweredFutureQuestions($lockedSession, $question);

 $questionMetadata = $usingLocalFollowUp
   ? ['source_name' => 'SpeakReady backup interview question', 'source_type' => 'validated_local_follow_up']
  : $this->aiGeneratedQuestionSourceMetadata($provider);
 if ($requiredQuestionType !== null) {
 $questionMetadata['question_type'] = $requiredQuestionType;
 }
 $newQuestion = $this->createInterviewQuestion(
 $lockedSession,
 $lockedSession->category,
 $safeFollowUpText,
 $lockedSession->difficulty,
 $this->decodeQuestionTypes($lockedSession->question_types),
 $nextQuestionIndex,
 $questionMetadata,
   ! $usingLocalFollowUp
 );

 if (! $newQuestion) {
 return response()->json(['error' => 'Unable to prepare the next interview question.'], 500);
 }

 $lockedSession->update([
 'current_question_index' => $nextQuestionIndex,
 ]);

 return $this->nextQuestionResponse($newQuestion);
 });
 } catch (\Throwable $error) {
 Log::error('Interview next question preparation failed after answer save.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'error_type' => $error::class,
 ]);

 return response()->json([
 'success' => false,
 'answer_saved' => true,
 'error' => 'Your answer was saved, but the next question could not be prepared. Please refresh the interview and continue.',
 ], 503);
 }
 } finally {
 $chatReplyLock->release();
 }
 }

public function closing(Request $request)
{
if (! Auth::check()) {
abort(403);
}

$this->ensureInterviewRuntimeSchema();

$validated = $request->validate([
'session_id' => 'nullable|exists:interview_sessions,id',
]);

$session = $this->activeInterviewSession($validated['session_id']?? null);
if (! $session) {
return response()->json(['error' => 'No active session'], session('active_interview_id')? 403: 400);
}

$answers = InterviewAnswer::with('question')
->where('interview_session_id', $session->id)
->whereNull('retry_of_answer_id')
->orderBy('created_at', 'asc')
->get();

$answersData = $answers->map(function (InterviewAnswer $answer): array {
return [
'question' => $answer->question->question_text?? '',
'answer' => $this->answerTextForFeedback($answer),
'is_skipped' => (bool) ($answer->is_skipped?? false),
'timed_out' => (bool) ($answer->timed_out?? false),
];
})->values()->all();

$provider = $this->bestEvaluatedInterviewProvider(
'question_generation',
session('active_interview_provider', AIService::defaultProviderKey())
);
session(['active_interview_provider' => $provider]);

try {
$closing = AIService::generateInterviewClosing(
$session,
$answersData,
$provider,
$this->currentLanguageConfig()
);
} catch (\Throwable $error) {
Log::warning('Interview closing generation failed; using local fallback.', [
'session_id' => $session->id,
'provider' => $provider,
'error_type' => $error::class,
]);

$closing = AIService::generateInterviewClosing(
$session,
$answersData,
'local',
$this->currentLanguageConfig()
);
}

return response()->json([
'success' => true,
'closing_text' => $closing['text']?? '',
'provider' => $closing['provider']?? $provider,
'source' => $closing['source']?? 'ai_provider',
]);
}

 private function pinSuccessfulOpenAiInterviewerVoice(
  InterviewSession $session,
  string $avatar,
  string $model,
  string $voice
 ): ?InterviewSession
 {
  if ($model === '' || $voice !== InterviewerAvatar::openAiVoice($avatar)) {
   return null;
  }

  // Pin only after OpenAI returned audio. Compare all old fields so a
  // concurrent request cannot overwrite an OpenAI voice that already won.
  for ($attempt = 0; $attempt < 3; $attempt++) {
   $current = $session->fresh();
   if (! $current || $current->status !== 'in_progress') {
    return null;
   }

   if ($current->tts_provider === 'openai'
    && trim((string) $current->tts_model) !== ''
    && $current->tts_voice === $voice) {
    return $current;
   }

   $query = InterviewSession::query()->whereKey($session->id)->where('status', 'in_progress');
   foreach (['tts_provider', 'tts_model', 'tts_voice'] as $column) {
    $observed = $current->getAttribute($column);
    $query = $observed === null ? $query->whereNull($column) : $query->where($column, $observed);
   }
   $query->update(['tts_provider' => 'openai', 'tts_model' => $model, 'tts_voice' => $voice]);
  }

  $current = $session->fresh();
  return $current && $current->status === 'in_progress'
   && $current->tts_provider === 'openai'
   && trim((string) $current->tts_model) !== ''
   && $current->tts_voice === $voice ? $current : null;
 }

 public function speech(Request $request)
 {
 if (! Auth::check()) {
 abort(403);
 }

 $this->ensureInterviewRuntimeSchema();

 $validated = $request->validate([
 'session_id' => 'nullable|exists:interview_sessions,id',
 'question_id' => 'nullable|required_without:speech_text|exists:questions,id',
 'speech_text' => 'nullable|required_without:question_id|string|max:800',
 ]);

 $session = $this->activeInterviewSession($validated['session_id']?? null, $validated['question_id']?? null);
 if (! $session) {
 return response()->json(['error' => 'No active session'], session('active_interview_id')? 403: 400);
 }

 $speechText = trim((string) ($validated['speech_text']?? ''));
 if ($speechText === '') {
 $question = $this->questionForSession($validated['question_id']?? null, $session);
 if (! $question) {
 return response()->json(['error' => 'Question does not belong to this interview session.'], 403);
 }

 $speechText = $question->question_text;
 }

  $avatar = InterviewerAvatar::normalize($session->interviewer_avatar);
  $currentPin = $session->fresh();
  if (! $currentPin || $currentPin->status !== 'in_progress') {
   return response()->json(['error' => 'AI speech is not available.'], 503);
  }
  $avatarVoice = InterviewerAvatar::openAiVoice($avatar);
  $currentModel = trim((string) $currentPin->tts_model);
  $model = $currentPin->tts_provider === 'openai' && $currentModel !== ''
   ? $currentModel
   : (trim((string) config('services.openai.tts_model', 'gpt-4o-mini-tts')) ?: 'gpt-4o-mini-tts');

  $speechOptions = [
   'provider' => 'openai',
   'model' => $model,
   'voice' => $avatarVoice,
   'interviewer_avatar' => $avatar,
   'style' => InterviewerAvatar::voiceStyle($avatar),
   'deadline_seconds' => 40,
   'attempts' => 1,
  ];

  $language = $this->currentLanguageConfig();
  $speechStartedAt = microtime(true);
  $speech = AIService::synthesizeSpeech($speechText, $language, $speechOptions);
  if (! $speech) {
   return response()->json(['error' => 'AI speech is not available.'], 503);
  }

  $provider = trim((string) ($speech['provider'] ?? ''));
  $model = trim((string) ($speech['model'] ?? ''));
  $voice = trim((string) ($speech['voice'] ?? ''));
  if ($provider !== 'openai' || $model === '' || $voice !== $avatarVoice) {
   return response()->json(['error' => 'AI speech is not available.'], 503);
  }

  // A request from an older deployment may have pinned a different provider
  // while OpenAI was responding. Repair that pin before returning any audio.
  $winner = $this->pinSuccessfulOpenAiInterviewerVoice($session, $avatar, $model, $voice);
  if (! $winner) {
   return response()->json(['error' => 'AI speech is not available.'], 503);
  }

  if ($provider !== $winner->tts_provider || $model !== $winner->tts_model || $voice !== $winner->tts_voice) {
   $remainingSeconds = 40 - (int) ceil(microtime(true) - $speechStartedAt);
   if ($remainingSeconds < 1) {
    return response()->json(['error' => 'AI speech is not available.'], 503);
   }
   $speech = AIService::synthesizeSpeech($speechText, $language, array_merge($speechOptions, [
    'provider' => $winner->tts_provider,
    'model' => $winner->tts_model,
    'voice' => $winner->tts_voice,
    'deadline_seconds' => $remainingSeconds,
   ]));
   if (! $speech) {
    return response()->json(['error' => 'AI speech is not available.'], 503);
   }
  }

  // Never return audio unless it matches the voice currently pinned to this session.
  if (($speech['provider'] ?? null) !== $winner->tts_provider
   || ($speech['model'] ?? null) !== $winner->tts_model
   || ($speech['voice'] ?? null) !== $winner->tts_voice) {
   return response()->json(['error' => 'AI speech is not available.'], 503);
  }

 return response($speech['audio'], 200)
 ->header('Content-Type', $speech['mime_type'])
 ->header('Cache-Control', 'private, no-store, max-age=0')
 ->header('X-Content-Type-Options', 'nosniff');
 }

 public function avatarVoicePreview(Request $request)
 {
  if (! Auth::check()) {
   abort(403);
  }

  $validated = $request->validate([
   'interviewer_avatar' => ['required', 'string', Rule::in(InterviewerAvatar::keys())],
   'text' => ['prohibited'],
   'speech_text' => ['prohibited'],
  ]);

  $avatar = $validated['interviewer_avatar'];
  $speech = AIService::synthesizeSpeech(
   'Hello. I am your AI interviewer. Tell me about yourself.',
   $this->currentLanguageConfig(),
   [
    'providers' => ['openai'],
    'provider_voices' => [
     'openai' => InterviewerAvatar::openAiVoice($avatar),
    ],
    'interviewer_avatar' => $avatar,
    'style' => InterviewerAvatar::voiceStyle($avatar),
    'deadline_seconds' => 40,
    'attempts' => 1,
   ]
  );

  if (! $speech || ($speech['provider'] ?? null) !== 'openai'
   || ($speech['voice'] ?? null) !== InterviewerAvatar::openAiVoice($avatar)) {
   return response()->json(['error' => 'AI voice preview is not available.'], 503);
  }

  return response($speech['audio'], 200)
   ->header('Content-Type', $speech['mime_type'])
   ->header('Cache-Control', 'private, no-store, max-age=0')
   ->header('X-Content-Type-Options', 'nosniff');
 }

 public function transcribe(Request $request)
 {
 if (! Auth::check()) {
 abort(403);
 }

 $this->ensureInterviewRuntimeSchema();

 $validated = $request->validate([
 'session_id' => 'nullable|exists:interview_sessions,id',
 'question_id' => 'required|exists:questions,id',
 'previous_transcript' => 'nullable|string|max:3000',
 'final_recording' => 'nullable|boolean',
 'audio' => [
 'required',
 'file',
 'max:25600',
 'mimetypes:audio/webm,audio/mp4,audio/mpeg,audio/mpga,audio/m4a,audio/x-m4a,audio/wav,audio/x-wav,audio/ogg,video/webm,video/mp4,application/octet-stream',
 ],
 ]);

 $session = $this->activeInterviewSession($validated['session_id']?? null, $validated['question_id']);
 if (! $session) {
 return response()->json(['error' => 'No active session'], session('active_interview_id')? 403: 400);
 }

 $question = $this->questionForSession($validated['question_id'], $session);
 if (! $question) {
 return response()->json(['error' => 'Question does not belong to this interview session.'], 403);
 }

 $isFinalRecording = filter_var($validated['final_recording']?? false, FILTER_VALIDATE_BOOLEAN);
 $transcription = $this->transcribeUploadedSpeechAnswer(
 $validated['audio'],
 $session,
 $question,
 $isFinalRecording? '': (string) ($validated['previous_transcript']?? ''),
 $isFinalRecording
 );
 $transcript = $transcription['transcript'];
 $transcriptionSource = $transcription['transcription_source'];
 $transcriptionStatus = $transcription['transcription_status'];
 $transcriptionErrorCode = $transcription['error_code'];
 $transcriptionRetryAfterSeconds = $transcription['retry_after_seconds'];
 $speechAssessment = $transcription['pronunciation_analysis'];

 if ($transcript === null || ($transcriptionStatus === 'failed' && trim((string) $transcript) === '')) {
 $rateLimited = $transcriptionErrorCode === 'rate_limited';
 $payload = [
 'error' => 'Live transcription is not available.',
 'error_code' => AIService::speechTranscriptionAvailable()? ($rateLimited? 'speech_transcription_rate_limited': 'speech_transcription_failed'): 'speech_transcription_unavailable',
 'transcription_status' => $transcriptionStatus?: 'unavailable',
 'pronunciation_analysis' => $speechAssessment,
 ];

 if ($rateLimited && is_numeric($transcriptionRetryAfterSeconds)) {
 $payload['retry_after_seconds'] = max(1, (int) $transcriptionRetryAfterSeconds);
 }

 $response = response()->json($payload, $rateLimited? 429: 503);
 if (isset($payload['retry_after_seconds'])) {
 $response->header('Retry-After', (string) $payload['retry_after_seconds']);
 }

 return $response;
 }

 $cleanTranscript = TranscriptService::clean($transcript);
 $transcriptionProof = null;
  $recordingReference = null;
 if ($isFinalRecording && $cleanTranscript!== '') {
 try {
 $transcriptionProof = app(VoiceTranscriptionProofService::class)->issue(
 Auth::id(),
 $session->id,
 $question->id,
 $validated['audio'],
 $cleanTranscript,
 $transcriptionSource
 );
 } catch (\Throwable $error) {
 Log::warning('Final voice transcription proof could not be issued.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'error_type' => $error::class,
 ]);
 }
 }

  if ($isFinalRecording && $cleanTranscript !== '') {
  try {
  $recordingReference = app(PendingVoiceRecordingService::class)->store(
   $validated['audio'], (int) Auth::id(), (int) $session->id, (int) $question->id
  );
  } catch (\Throwable $error) {
  Log::warning('Final voice recording could not be cached for answer submission.', [
   'session_id' => $session->id,
   'question_id' => $question->id,
   'error_type' => $error::class,
  ]);
  }
  }

 return response()->json(array_filter([
 'transcript' => $cleanTranscript,
 'transcription_source' => $transcriptionSource,
 'transcription_status' => $transcriptionStatus?: 'transcribed',
 'pronunciation_analysis' => $speechAssessment,
 'transcription_proof' => $transcriptionProof,
  'recording_reference' => $recordingReference,
 'transcription_verified' => $transcriptionProof!== null,
 ], static fn ($value) => $value!== null));
 }

 private function transcriptionContext(InterviewSession $session, Question $question, string $previousTranscript = '', bool $isFinalRecording = false): array
 {
 return [
 'previous_transcript' => $previousTranscript,
 'final_recording' => $isFinalRecording,
 'question_text' => $question->question_text,
 'target_position' => $session->target_position,
 'interview_focus' => $session->interview_focus,
 'country' => $session->country,
 ];
 }

 private function transcribeUploadedSpeechAnswer(
 UploadedFile $audioFile,
 InterviewSession $session,
 Question $question,
 string $previousTranscript = '',
 bool $isFinalRecording = true,
?float $deadlineAt = null,
 bool $includePronunciationAnalysis = true
 ): array {
 $deadlineAt = AIService::speechTranscriptionDeadlineAt($isFinalRecording, $deadlineAt);
 $localSpeechService = app(LocalSpeechAssessmentService::class);
 $speechAssessment = $localSpeechService->notMeasuredAssessment(
 $isFinalRecording
 ? 'local_pronunciation_deferred_for_transcript_recovery'
 : 'local_pronunciation_deferred_for_live_transcription',
 ['The local pronunciation pipeline was deferred to keep transcription within its shared request deadline.']
 );
 $transcript = null;
 $transcriptionSource = 'ai';
 $transcriptionStatus = null;
 $transcriptionErrorCode = null;
 $transcriptionRetryAfterSeconds = null;

 $context = $this->transcriptionContext($session, $question, $previousTranscript, $isFinalRecording);
 $context['_transcription_deadline'] = AIService::cloudSpeechTranscriptionDeadlineAt($deadlineAt);
 $aiTranscription = AIService::transcribeSpeechResult(
 $audioFile,
 $this->currentLanguageConfig(),
 $context
 );
 if (is_array($aiTranscription)) {
 $transcript = array_key_exists('transcript', $aiTranscription)? (string) $aiTranscription['transcript']: null;
 $transcriptionSource = trim((string) ($aiTranscription['provider']?? 'ai'))?: 'ai';
 $transcriptionStatus = trim((string) ($aiTranscription['status']?? ''));
 if ($transcriptionStatus === '' && $transcript!== null) {
 $transcriptionStatus = $transcript!== ''? 'transcribed': 'empty';
 }
 $transcriptionErrorCode = (string) ($aiTranscription['error_code']?? '');
 $transcriptionRetryAfterSeconds = $aiTranscription['retry_after_seconds']?? null;
 }

 $needsLocalTranscript = $transcript === null || trim((string) $transcript) === '';
 $shouldRunLocalAssessment = $needsLocalTranscript
 || ($isFinalRecording && $includePronunciationAnalysis);
 if ($shouldRunLocalAssessment && $deadlineAt - microtime(true) >= 1.0) {
 $speechAssessment = $localSpeechService->assessUploadedAudioWithinDeadline(
 $audioFile,
 null,
 $this->currentLanguageConfig(),
 $deadlineAt,
! $isFinalRecording ||! $includePronunciationAnalysis || $needsLocalTranscript
 );
 }
 $localTranscript = $localSpeechService->transcriptFrom($speechAssessment);
 if (
 $localTranscript!== null
 && (
 $transcript === null
 || trim((string) $transcript) === ''
 )
 ) {
 $transcript = $localTranscript;
 $transcriptionSource = 'local_speech';
 $transcriptionStatus = 'transcribed';
 $transcriptionErrorCode = null;
 $transcriptionRetryAfterSeconds = null;
 }

 return [
 'transcript' => $transcript!== null? TranscriptService::clean($transcript): null,
 'transcription_source' => $transcriptionSource,
 'transcription_status' => $transcriptionStatus,
 'error_code' => $transcriptionErrorCode,
 'retry_after_seconds' => $transcriptionRetryAfterSeconds,
 'pronunciation_analysis' => $speechAssessment,
 ];
 }

 public function finish(Request $request)
 {
 if (! Auth::check()) {
 abort(403);
 }

 $this->ensureInterviewRuntimeSchema();

 $validated = $request->validate([
 'session_id' => 'required|exists:interview_sessions,id',
 'duration_seconds' => 'nullable|integer|min:0|max:28800',
 'notes' => 'nullable|string|max:10000',
 ]);

 $session = InterviewSession::with('gameLevel')->findOrFail($validated['session_id']);
 if ((int) $session->user_id!== (int) Auth::id()) {
 abort(403);
 }
 $gameLevel = $this->gameLevelForSession($session);
 if ($gameLevel) {
 GameSchema::ensure();
 }

 try {
 $this->ensureInterviewReportSchema();
 } catch (\Throwable $error) {
 Log::error('Interview report schema repair failed before feedback finalization.', [
 'session_id' => $session->id,
 'error_type' => $error::class,
 'message' => Str::limit($this->safeDatabaseErrorMessage($error), 300),
 ]);

 $message = 'The feedback report database schema is not ready yet. Please retry in a moment.';

 return $request->expectsJson()? response()->json([
 'message' => $message,
 'retry_after_ms' => 1500,
 ], 503): back()->with('error', $message);
 }

  if (! $gameLevel && $session->status === 'completed') {
   return $this->completedProviderInterviewResponse($request, $session, true);
  }

  if ($session->status === 'completed') {
 if ($gameLevel && $this->ensureCompletedSessionFeedbackIsCurrent($session, $gameLevel)) {
 $session->refresh()->load(['score', 'feedback']);
 }
 if (! $gameLevel) {
 $reviewService = app(DetailedFeedbackReviewService::class);
 if ($reviewService->shouldRefreshWithProvider($session)) {
 $reviewLock = Cache::lock('feedback-review-running:'.$session->id, 145);
 if (! $reviewLock->get()) {
 return $request->expectsJson()? response()->json(['review_ready' => false, 'message' => 'AI feedback analysis is already in progress.', 'retry_after_ms' => 1500], 202): back()->with('success', 'AI feedback analysis is already in progress.');
 }
 try {
 $reviewService->refreshWithProvidersIfNeeded($session);
 } finally {
 $reviewLock->release();
 }
 $session->refresh();
 if ($reviewService->shouldRefreshWithProvider($session)) {
 $message = 'Your answers are saved. AI feedback is still being prepared for every question. Please try the analysis again shortly.';
 return $request->expectsJson()? response()->json(['review_ready' => false, 'message' => $message, 'retry_after_ms' => 1500], 503): back()->with('error', $message);
 }
 }
 }

  $this->syncScoredInterviewOnboarding($request, $session);

 $this->forgetCompletedSessionState($session, $gameLevel);
 $redirect = $this->completedSessionRedirect($session, $gameLevel);

 return $request->expectsJson()? response()->json(['redirect_url' => $redirect->getTargetUrl(), 'review_ready' => true]): $redirect;
 }

 $processingToken = null;
 if ($session->status === 'processing') {
 $leaseCutoff = now()->subSeconds($this->feedbackProcessingLeaseSeconds());
 $processingStartedAt = $session->feedback_processing_started_at?? $session->updated_at;

 if ($processingStartedAt?->lte($leaseCutoff)) {
 $staleToken = $session->feedback_processing_token;
 $released = InterviewSession::whereKey($session->id)
 ->where('status', 'processing')
 ->when(
 $staleToken!== null,
 fn ($query) => $query->where('feedback_processing_token', $staleToken),
 fn ($query) => $query->whereNull('feedback_processing_token')
 )
 ->where(function ($query) use ($leaseCutoff): void {
 $query->where('feedback_processing_started_at', '<=', $leaseCutoff)
 ->orWhere(function ($legacyQuery) use ($leaseCutoff): void {
 $legacyQuery->whereNull('feedback_processing_started_at')
 ->where('updated_at', '<=', $leaseCutoff);
 });
 })
 ->update([
 'status' => 'in_progress',
 'feedback_processing_token' => null,
 'feedback_processing_started_at' => null,
 ]);

 if ($released === 1) {
 $session->refresh();
 }
 }
 }

 if ($session->status === 'processing') {
 return $request->expectsJson()? response()->json([
 'message' => 'Feedback analysis is already in progress.',
 'retry_after_ms' => 1200,
 ], 409): abort(409, 'Feedback analysis is already in progress.');
 }

 if ($session->status!== 'in_progress') {
 abort(403);
 }

 $processingToken = (string) Str::uuid();
 $claimed = InterviewSession::whereKey($session->id)
 ->where('status', 'in_progress')
 ->update([
 'status' => 'processing',
 'feedback_processing_token' => $processingToken,
 'feedback_processing_started_at' => now(),
 'duration_seconds' => $validated['duration_seconds']?? $session->duration_seconds,
 'notes' => $validated['notes']?? $session->notes,
 ]);

 if ($claimed!== 1) {
 return $request->expectsJson()? response()->json([
 'message' => 'Feedback analysis is already in progress.',
 'retry_after_ms' => 1200,
 ], 409): abort(409, 'Feedback analysis is already in progress.');
 }

 $session->refresh()->load('gameLevel');
  if (! $gameLevel) {
  return $this->queueProviderInterviewFeedback($request, $session, $processingToken);
  }
 $reportTransactionStarted = false;

 try {
 $answers = InterviewAnswer::with('question')
 ->where('interview_session_id', $session->id)
 ->whereNull('retry_of_answer_id')
 ->get();
 $answers = $this->ensureVoiceAnswersHaveFeedbackEvidence($session, $answers);

 $answersData = $answers->map(function ($answer) {
 return [
 'id' => $answer->id,
 'question' => $answer->question->question_text?? '',
 'question_type' => $answer->question->type?? null,
 'answer' => $this->answerTextForFeedback($answer),
 'is_skipped' => (bool) $answer->is_skipped,
 'expected_guide' => $answer->question->expected_guide?? null,
 'mapped_skills' => $answer->question->mapped_skills?? [],
 'response_mode' => $answer->response_mode?? 'text',
 'voice_duration' => (int) ($answer->voice_duration?? 0),
 'uses_asr_transcript' => $this->answerContentUsesAsrFormatting($answer),
 ];
 })->toArray();

 if (! $gameLevel) {
 // Use the exact same saved-input representation as Detailed Review, including
 // voice answers and short/empty responses, so verification survives display.
 $answersData = app(DetailedFeedbackReviewService::class)->providerAnswerInputs($answers);
 }

 $sessionData = [
 'target_position' => $session->target_position,
 'difficulty' => $session->difficulty,
 'interview_focus' => $session->interview_focus,
 'country' => 'General',
 'ai_assistance_level' => $session->ai_assistance_level,
 'assessment_mode' => $session->assessment_mode,
 'accommodation_profile' => $session->accommodation_profile,
 'target_language' => $this->currentLanguageConfig(),
 ];

 // Game Level specific modifiers
 if ($gameLevel) {
 if ($gameLevel->banned_words) {
 $sessionData['banned_words'] = $gameLevel->banned_words;
 }
 if ($gameLevel->target_tone) {
 $sessionData['target_tone'] = $gameLevel->target_tone;
 }
 $sessionData['game_skill_focus'] = $gameLevel->skill_focus;
 $sessionData['game_learning_objective'] = $gameLevel->learning_objective;
 $sessionData['game_success_criteria'] = $gameLevel->guidance_checklist_text;
 $sessionData['game_retry_hint'] = $gameLevel->retry_hint;
 }

 // Detailed Review has its own API-only order. Historic benchmark rankings
 // must not redirect a configured provider cascade to local feedback.
 $feedbackProvider = $gameLevel? null: (AIService::detailedReviewProviderPriority()[0] ?? null);
 if (! $gameLevel) {
 session(['active_interview_feedback_provider' => $feedbackProvider]);
 }
 $aiFeedback = $this->safeInterviewFeedback($session, $gameLevel, $sessionData, $answersData, $feedbackProvider);
 $feedbackEvidenceProvider = $this->feedbackEvidenceProvider($aiFeedback, $feedbackProvider);
 $assessment = app(TrustworthyAssessmentService::class);
 DB::beginTransaction();
 $reportTransactionStarted = true;

 $lockedSession = InterviewSession::whereKey($session->id)->lockForUpdate()->first();
 if (! $lockedSession
 || $lockedSession->status!== 'processing'
 || ! hash_equals($processingToken, (string) $lockedSession->feedback_processing_token)) {
 throw new InterviewFeedbackLeaseLostException;
 }
 $session = $lockedSession;

 $totalClarity = 0;
 $totalRelevance = 0;
 $totalGrammar = 0;
 $totalProf = 0;

 foreach ($answers as $answer) {
 // Find matching feedback
 $qFeedback = null;
 if (isset($aiFeedback['per_question_feedback']) && is_array($aiFeedback['per_question_feedback'])) {
 foreach ($aiFeedback['per_question_feedback'] as $pf) {
 if (isset($pf['id']) && $pf['id'] == $answer->id) {
 $qFeedback = $pf;
 break;
 }
 }
 }

 if ($qFeedback) {
 $c = $this->scoreValue($qFeedback['clarity_score']?? 0);
 $r = $this->scoreValue($qFeedback['relevance_score']?? 0);
 $g = $this->scoreValue($qFeedback['grammar_score']?? 0);
 $p = $this->scoreValue($qFeedback['professionalism_score']?? 0);
 $qScore = $this->scoreValue($qFeedback['score']?? round(($c + $r + $g + $p) / 4));

 $totalClarity += $c;
 $totalRelevance += $r;
 $totalGrammar += $g;
 $totalProf += $p;

 $evidence = $this->safeAssessmentAnswerEvidence(
 $assessment,
 $session,
 $answer,
 $qFeedback['ai_feedback']?? null,
 'final_answer_evidence'
 );
 $rubric = $assessment->rubricLevel($qScore);
 $coachingFeedback = $this->safeCoachingFeedback(
 $session,
 $answer->question,
 $this->answerContentForAssessment($answer),
 $this->coachingMetricsFromAnswer(
 $answer,
 $this->scoreValue($qFeedback['scoring_confidence']?? 80),
 $session,
 $this->coachingEvaluationMetrics($qFeedback)
 ),
 is_array($answer->observation_data)? $answer->observation_data: [],
 'final_answer_coaching'
 );
 $coachingFeedback = $this->withPossibleAnswerProviderMetadata(
 $coachingFeedback,
 $feedbackEvidenceProvider,
 is_scalar($qFeedback['better_sample_answer_source']?? null)? (string) $qFeedback['better_sample_answer_source']: null,
 is_scalar($qFeedback['better_sample_answer_provider']?? null)? (string) $qFeedback['better_sample_answer_provider']: null
 );
 $answer->update([
 'ai_feedback' => trim((string) ($qFeedback['ai_feedback']?? '')),
 'better_sample_answer' => trim((string) ($qFeedback['better_sample_answer']?? '')),
 'follow_up_question' => $qFeedback['follow_up_question']?? '',
 'clarity_score' => $c,
 'relevance_score' => $r,
 'grammar_score' => $g,
 'score' => $qScore,
 'scoring_confidence' => $this->scoreValue($qFeedback['scoring_confidence']?? 80),
 'star_analysis' => $this->starAnalysisFromFeedback($answer, $qFeedback),
 'evidence_map' => $evidence,
 'rubric_level' => $rubric['level'],
 'recommendation_text' => $rubric['next_level'],
 'improved_answer_source' => 'candidate_facts',
 'coaching_feedback' => $coachingFeedback,
 'ai_provider' => $feedbackEvidenceProvider,
 ]);
 } else {
 throw new \RuntimeException("Missing validated AI feedback for answer {$answer->id}.");
 }
 }

 $count = $answers->count() > 0? $answers->count(): 1;
 $clarity = round($totalClarity / $count);
 $relevance = round($totalRelevance / $count);
 $grammar = round($totalGrammar / $count);
 $prof = round($totalProf / $count);
 $bodyLang = 0;
 $conf = 0;

 $sFeedback = $aiFeedback['session_feedback']?? null;
 $starScore = $this->scoreValue($sFeedback['star_method_score']?? 0);
 $evaluatedAnswers = $answers->fresh(['question']);
 $metadata = $this->safeSessionMetadata($assessment, $session, $evaluatedAnswers, [
 'clarity' => $clarity,
 'relevance' => $relevance,
 'grammar' => $grammar,
 'professionalism' => $prof,
 ], $starScore);
 $overall = is_array($sFeedback) && array_key_exists('overall_readiness_score', $sFeedback)? $this->scoreValue($sFeedback['overall_readiness_score']): $metadata['overall'];
 $metadata['overall'] = $overall;
 $metadata['readiness_band'] = $assessment->readinessBand($overall);
 $coachingSummary = $this->sessionCoachingSummaryWithProviderFeedback(
 $evaluatedAnswers,
 $session,
 $sFeedback,
  $feedbackEvidenceProvider,
  is_array($aiFeedback['review_context']?? null)? $aiFeedback['review_context']: []
 );

 // Game perks affect game progression, never the stored assessment score.
 $profile = Profile::forUser((int) Auth::id());
 $gameResultScore = $overall;
 if ($gameLevel && $profile->hasPerk('first_impressions')) {
 $gameResultScore = min(100, $gameResultScore + 5);
 }

 $scoreRecord = Score::updateOrCreate([
 'interview_session_id' => $session->id,
 ], [
 'score_version' => TrustworthyAssessmentService::SCORE_VERSION,
 'assessment_mode' => $session->assessment_mode,
 'clarity_score' => $clarity,
 'relevance_score' => $relevance,
 'grammar_score' => $grammar,
 'professionalism_score' => $prof,
 'body_language_score' => $bodyLang,
 'confidence_score' => $conf,
 'overall_readiness_score' => $overall,
 'readiness_band' => $metadata['readiness_band'],
 'scoring_confidence' => $metadata['scoring_confidence'],
 'star_method_score' => $starScore,
 'evidence_map' => $metadata['evidence_map'],
 'rubric' => $metadata['rubric'],
 'body_language_included' => false,
 ]);

 // Generate Session-level Feedback from AI
 $feedbackRecord = Feedback::updateOrCreate([
 'interview_session_id' => $session->id,
 ], [
 'strengths' => trim((string) ($sFeedback['strengths']?? '')),
 'weaknesses' => trim((string) ($sFeedback['weaknesses']?? '')),
 'improvement_suggestions' => trim((string) ($sFeedback['improvement_suggestions']?? '')),
 'coaching_summary' => $coachingSummary,
 ]);

 $actionPlan = $this->safeActionPlan($session, $scoreRecord, $feedbackRecord, $evaluatedAnswers);
 if (filled($aiFeedback['_api_refresh_blocked_until']?? null)) {
 $actionPlan['_provider_refresh'] = [
 'reason' => 'api_provider_failure',
 'blocked_until' => (string) $aiFeedback['_api_refresh_blocked_until'],
 ];
 }

 $session->update([
 'status' => 'completed',
 'feedback_processing_token' => null,
 'feedback_processing_started_at' => null,
 'action_plan' => $actionPlan,
 'current_question_index' => max(0, $answers->count() - 1),
 'session_state' => null,
 ]);

   if (! $gameLevel) {
 app(DetailedFeedbackReviewService::class)->acceptGeneratedProviderReview($session, $aiFeedback, $answersData, $sessionData);
 }

 $badges = [];
 if (! empty($profile->badges_earned)) {
 $badges = is_array($profile->badges_earned)? $profile->badges_earned: json_decode($profile->badges_earned, true)?? [];
 }

 $xpEarned = 50;
 if ($profile->hasPerk('xp_boost')) {
 $xpEarned = round($xpEarned * 1.2);
 }
 $gameStatus = null;
 $nextLevel = null;
 $isNewBest = false;
 $energySpent = null;
 if ($gameLevel) {
 $energySpent = $this->effectiveGameEnergyCost($gameLevel, $profile);
 $baseReward = $gameLevel->xp_reward;
 if ($profile->hasPerk('xp_boost')) {
 $baseReward = round($baseReward * 1.2);
 }
 $xpEarned = $baseReward;
 $progress = GameProgress::firstOrCreate(
 ['user_id' => Auth::id(), 'game_level_id' => $gameLevel->id],
 ['status' => 'active', 'best_score' => 0]
 );

 if ($progress) {
 $previousBestScore = (int) ($progress->best_score?? 0);
 $isNewBest = $gameResultScore > $previousBestScore;

 if ($gameResultScore >= $gameLevel->required_score) {
 $progress->status = 'completed';
 $gameStatus = 'victory';

 // Unlock next Journey level.
 $nextLevel = $this->nextChallengeLevelFor($gameLevel);
 if ($nextLevel) {
 GameProgress::firstOrCreate(
 ['user_id' => Auth::id(), 'game_level_id' => $nextLevel->id],
 ['status' => 'active', 'best_score' => 0]
 );
 }

 // Add Custom Badge and Skill XP if victorious
 if ($gameLevel->custom_badge_name &&! in_array($gameLevel->custom_badge_name, $badges)) {
 $badges[] = $gameLevel->custom_badge_name;
 }
 if ($gameLevel->skill_xp_amount > 0) {
 $skillType = strtolower(str_replace(' ', '_', $gameLevel->skill_xp_type));
 if (in_array($skillType, ['leadership', 'communication', 'technical', 'problem_solving'])) {
 $col = $skillType.'_xp';
 $profile->$col += $gameLevel->skill_xp_amount;
 } else {
 $xpEarned += $gameLevel->skill_xp_amount;
 }
 }

 } else {
 $gameStatus = 'defeat';
 }
 if ($gameResultScore > $progress->best_score) {
 $progress->best_score = $gameResultScore;
 }
 $progress->save();
 }
 }

 if ($profile->total_sessions == 0 &&! in_array('First Interview', $badges)) {
 $badges[] = 'First Interview';
 }

 $today = now()->format('Y-m-d');
 if ($profile->last_activity_date!= $today) {
 $yesterday = now()->subDay()->format('Y-m-d');
 if ($profile->last_activity_date == $yesterday) {
 $profile->current_streak += 1;
 } else {
 $profile->current_streak = 1;
 }
 $profile->last_activity_date = $today;
 }

 if ($profile->current_streak > $profile->longest_streak) {
 $profile->longest_streak = $profile->current_streak;
 }

 if ($profile->current_streak >= 3 &&! in_array('3-Day Streak', $badges)) {
 $badges[] = '3-Day Streak';
 }

 $profile->experience_points += $xpEarned;

 // Level up logic (every 1000 XP = 1 Level)
 $newLevel = max(1, floor($profile->experience_points / 1000) + 1);
 if ($newLevel > ($profile->player_level?? 1)) {
 $profile->player_level = $newLevel;
 }

 $profile->badges_earned = $badges;
 $profile->total_sessions += 1;
 // Coached sessions remain useful practice, but only uncoached assessments update readiness.
 if ($session->score_eligible) {
 $profile->readiness_score = $overall;
 }
 $profile->save();
 $profile->refresh();

 try {
  ActivityLogger::log(
 Auth::user(),
 'interview_completed',
  Auth::user()->name." completed an interview session with an overall score of {$overall}%.",
 $request->ip(),
 true,
 [
  'title' => 'AI Feedback Ready',
   'message' => "Your AI interview feedback is ready. Overall score: {$overall}%.",
 'icon' => 'fa-flag-checkered',
 'type' => 'success',
 'push' => true,
 'url' => route('user.review', $session->id),
 'tag' => 'speakready-ai-feedback-'.$session->id,
 'requireInteraction' => true,
 ]
 );
 } catch (\Throwable $activityError) {
 Log::warning('Interview completion activity log failed after report generation.', [
 'session_id' => $session->id,
 'user_id' => Auth::id(),
 'error_type' => $activityError::class,
 'message' => Str::limit($activityError->getMessage(), 300),
 ]);
 }

 DB::commit();
 $reportTransactionStarted = false;
  $this->syncScoredInterviewOnboarding($request, $session);
 $this->forgetCompletedSessionState($session, $gameLevel);

 $redirect = $this->completedSessionRedirect($session, $gameLevel, $gameStatus, $gameResultScore, [
 'xp_earned' => $xpEarned,
 'energy_spent' => $energySpent,
 'is_new_best' => $isNewBest,
 'next_level' => $nextLevel,
 ]);

 return $request->expectsJson()? response()->json(['redirect_url' => $redirect->getTargetUrl(), 'review_ready' => true]): $redirect;
 } catch (\Throwable $error) {
 if ($reportTransactionStarted && DB::transactionLevel() > 0) {
 DB::rollBack();
 }

 InterviewSession::whereKey($session->id)
 ->where('status', 'processing')
 ->where('feedback_processing_token', $processingToken)
 ->update([
 'status' => 'in_progress',
 'feedback_processing_token' => null,
 'feedback_processing_started_at' => null,
 ]);

 $leaseLost = $error instanceof InterviewFeedbackLeaseLostException;
 $providerFailure = $error instanceof AiFeedbackProviderFailureException;
 Log::log($leaseLost? 'warning': 'error', 'Interview feedback finalization failed.', [
 'session_id' => $session->id,
 'error_type' => $error::class,
 'message' => Str::limit($this->safeDatabaseErrorMessage($error), 300),
 'provider_count' => $providerFailure? $error->providerCount(): null,
 'providers_attempted' => $providerFailure? $error->attemptedProviders(): null,
  'failure_code' => $providerFailure? $error->failureCode(): null,
  'failure_reasons' => $providerFailure? $error->failureReasons(): null,
 ]);

 $message = $leaseLost
 ? 'Feedback analysis is already in progress in a newer request.'
 : ($providerFailure? $error->userMessage(): 'Your answers were saved, but the feedback report could not be finalized. Please retry the report generation in a moment.');

 return $request->expectsJson()? response()->json(array_filter([
 'message' => $message,
 'error_code' => $leaseLost? 'feedback_processing_lease_lost': ($providerFailure? 'ai_feedback_providers_failed': null),
  'failure_code' => $providerFailure? $error->failureCode(): null,
  'failure_reasons' => $providerFailure? $error->failureReasons(): null,
 'provider_count' => $providerFailure? $error->providerCount(): null,
 'providers_attempted' => $providerFailure? $error->attemptedProviders(): null,
 'retry_after_ms' => 1500,
 ], fn ($value) => $value!== null), $leaseLost? 409: 503): back()->with('error', $message);
 }
 }

  private function completedProviderInterviewResponse(Request $request, InterviewSession $session, bool $retryFailed = false)
  {
  $reviewService = app(DetailedFeedbackReviewService::class);
  if ($retryFailed && $session->feedback_status === 'failed'
  && SystemSettings::enabled('int_ai_eval', true)
  && $reviewService->hasConfiguredProvider()
  && $reviewService->shouldRefreshWithProvider($session)) {
  $claimToken = (string) Str::uuid();
  $claimed = InterviewSession::query()->whereKey($session->id)
  ->where('status', 'completed')
  ->where('feedback_status', 'failed')
  ->update([
  'feedback_status' => 'pending',
  'feedback_failure_code' => null,
  'feedback_completed_at' => null,
  'feedback_processing_token' => $claimToken,
  ]);
  if ($claimed === 1) {
  try {
  GenerateInterviewFeedback::dispatch((int) $session->id, (int) $session->user_id);
  } catch (\Throwable $dispatchError) {
  InterviewSession::query()->whereKey($session->id)
  ->where('feedback_status', 'pending')
  ->where('feedback_processing_token', $claimToken)
  ->update([
  'feedback_status' => 'failed',
  'feedback_failure_code' => 'queue_dispatch_failed',
  'feedback_processing_token' => null,
  ]);
  Log::error('Provider interview feedback retry could not be queued.', [
  'session_id' => $session->id,
  'error_type' => $dispatchError::class,
  ]);
  }
  }
  $session->refresh();
  }

  $verified = ! $reviewService->shouldRefreshWithProvider($session);
  if ($verified && $session->feedback_status !== 'verified') {
  $session->forceFill([
  'feedback_status' => 'verified',
  'feedback_failure_code' => null,
  'feedback_completed_at' => now(),
  ])->save();
  }
  $status = $verified ? 'verified' : (string) ($session->feedback_status ?: 'failed');
  $redirectUrl = route('user.review', $session->id);

  if ($request->expectsJson()) {
  return response()->json([
  'redirect_url' => $redirectUrl,
  'review_ready' => $verified,
  'feedback_status' => $status,
  'retry_after_ms' => $verified ? null : 5000,
  ], $verified ? 200 : 202);
  }

  return redirect()->to($redirectUrl);
  }

  private function queueProviderInterviewFeedback(Request $request, InterviewSession $session, string $processingToken)
  {
  try {
  $answers = InterviewAnswer::with('question')
  ->where('interview_session_id', $session->id)
  ->whereNull('retry_of_answer_id')
  ->orderBy('id')
  ->get();
  if ($answers->isEmpty()) {
  throw new \RuntimeException('At least one saved answer is required before finishing the interview.');
  }
  $this->ensureVoiceAnswersHaveFeedbackEvidence($session, $answers);

  DB::transaction(function () use ($session, $processingToken): void {
  $lockedSession = InterviewSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
  if ($lockedSession->status !== 'processing'
  || ! hash_equals($processingToken, (string) $lockedSession->feedback_processing_token)) {
  throw new InterviewFeedbackLeaseLostException;
  }

  $profile = Profile::forUser((int) $lockedSession->user_id);
  $profile = Profile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
  $badges = is_array($profile->badges_earned) ? $profile->badges_earned : [];
  if ((int) $profile->total_sessions === 0 && ! in_array('First Interview', $badges, true)) {
  $badges[] = 'First Interview';
  }
  $today = now()->format('Y-m-d');
  if ($profile->last_activity_date?->format('Y-m-d') !== $today) {
  $yesterday = now()->subDay()->format('Y-m-d');
  $profile->current_streak = $profile->last_activity_date?->format('Y-m-d') === $yesterday
  ? ((int) $profile->current_streak + 1) : 1;
  $profile->last_activity_date = $today;
  }
  $profile->longest_streak = max((int) $profile->longest_streak, (int) $profile->current_streak);
  $xpEarned = $profile->hasPerk('xp_boost') ? 60 : 50;
  $profile->experience_points = (int) $profile->experience_points + $xpEarned;
  $profile->player_level = max((int) $profile->player_level, (int) floor($profile->experience_points / 1000) + 1);
  $profile->total_sessions = (int) $profile->total_sessions + 1;
  $profile->badges_earned = $badges;
  $profile->save();

  $lockedSession->forceFill([
  'status' => 'completed',
  'feedback_status' => 'pending',
  'feedback_failure_code' => null,
  'feedback_attempts' => 0,
  'feedback_started_at' => null,
  'feedback_completed_at' => null,
  'feedback_input_fingerprint' => null,
  'feedback_processing_token' => null,
  'feedback_processing_started_at' => null,
  'current_question_index' => max(0, InterviewAnswer::where('interview_session_id', $session->id)->whereNull('retry_of_answer_id')->count() - 1),
  'session_state' => null,
  ])->save();
  });

  if (! SystemSettings::enabled('int_ai_eval', true)) {
  InterviewSession::whereKey($session->id)->where('feedback_status', 'pending')->update([
  'feedback_status' => 'failed',
  'feedback_failure_code' => 'ai_evaluation_disabled',
  ]);
  } else {
  try {
  // The required report starts first. An optional preview on this same queue
  // can otherwise hold the only worker for its full provider timeout.
  GenerateInterviewFeedback::dispatch((int) $session->id, (int) $session->user_id);
  } catch (\Throwable $dispatchError) {
  InterviewSession::whereKey($session->id)->where('feedback_status', 'pending')->update([
  'feedback_status' => 'failed',
  'feedback_failure_code' => 'queue_unavailable',
  ]);
  Log::error('Provider interview feedback could not be queued.', [
  'session_id' => $session->id,
  'error_type' => $dispatchError::class,
  ]);
  }
  }

  $session->refresh();
  $this->forgetCompletedSessionState($session, null);
  return $this->completedProviderInterviewResponse($request, $session);
  } catch (\Throwable $error) {
  InterviewSession::whereKey($session->id)
  ->where('status', 'processing')
  ->where('feedback_processing_token', $processingToken)
  ->update([
  'status' => 'in_progress',
  'feedback_processing_token' => null,
  'feedback_processing_started_at' => null,
  ]);
  Log::error('Interview completion could not save the provider review request.', [
  'session_id' => $session->id,
  'error_type' => $error::class,
  ]);
  $message = $error instanceof InterviewFeedbackLeaseLostException
  ? 'Interview completion is already running in another request.'
  : 'Your answers were saved, but the interview could not be completed. Please retry.';
  return $request->expectsJson()
  ? response()->json(['message' => $message], 503)
  : back()->with('error', $message);
  }
  }

  private function feedbackProcessingLeaseSeconds(): int
 {
 $configuredDeadline = (int) RuntimeConfiguration::get(
 'services.ai_feedback_finalization.deadline_seconds',
 'AI_FEEDBACK_FINALIZATION_DEADLINE_SECONDS',
  180
 );
 $maximumFinalizationDeadline = max(3, $configuredDeadline);

 return $maximumFinalizationDeadline + self::FEEDBACK_PROCESSING_LEASE_GRACE_SECONDS;
 }

 private function syncScoredInterviewOnboarding(Request $request, InterviewSession $session): void
 {
  if ($session->status !== 'completed' || ! $session->score()->exists()) {
   return;
  }

  try {
   $user = $request->user();
   if ($user) {
    UserOnboardingProgress::forUser($user)->syncFromUserState($user);
   }
  } catch (\Throwable $error) {
   // Onboarding telemetry must never turn a completed interview into a failure.
   Log::warning('Unable to update onboarding activation after interview completion.', [
    'session_id' => $session->id,
    'user_id' => $request->user()?->id,
    'error_type' => $error::class,
   ]);
  }
 }

 private function ensureInterviewRuntimeSchema(): void
 {
 InterviewSessionSchema::ensure();
 QuestionSchema::ensure();
 InterviewAnswerSchema::ensure();
 }

 private function ensureInterviewReportSchema(): void
 {
 $this->ensureInterviewRuntimeSchema();
 ScoreSchema::ensure();
 FeedbackSchema::ensure();
 }

 public function abortSession(Request $request)
 {
 if (! Auth::check()) {
 abort(403);
 }

 $this->ensureInterviewRuntimeSchema();

 $validated = $request->validate([
 'session_id' => 'nullable|integer',
 'duration_seconds' => 'nullable|integer|min:0|max:28800',
 'current_question_index' => 'nullable|integer|min:0|max:200',
 'question_id' => 'nullable|exists:questions,id',
 'answer_text' => 'nullable|string|max:20000',
 'speech_transcript' => 'nullable|string|max:20000',
 'transcript_timeline' => 'nullable|string|max:50000',
 'observation_data' => 'nullable|string|max:250000',
 'pronunciation_analysis' => 'nullable|string|max:100000',
 'paste_event_count' => 'nullable|integer|min:0|max:500',
 'pasted_character_count' => 'nullable|integer|min:0|max:20000',
 'response_mode' => ['nullable', Rule::in(self::ACCEPTED_RESPONSE_MODES)],
 'is_skipped' => 'nullable',
 'timed_out' => 'nullable',
 'elapsed_seconds' => 'nullable|integer|min:0|max:7200',
 'wpm' => 'nullable|integer|min:0|max:400',
 'voice_duration' => 'nullable|integer|min:0|max:7200',
 'voice_audio' => $this->voiceRecordingUploadRules(),
 'voice_recording_duration_seconds' => 'nullable|integer|min:0|max:7200',
 'voice_recording_transcription_status' => 'nullable|string|max:40',
 'voice_transcription_proof' => 'nullable|string|max:4096',
 'filler_words_count' => 'nullable|integer|min:0|max:500',
 'pause_count' => 'nullable|integer|min:0|max:500',
 'confidence_score' => 'nullable|integer|min:0|max:100',
 'self_reported_confidence' => 'nullable|integer|min:0|max:100',
 'eye_contact_score' => 'nullable|integer|min:0|max:100',
 'posture_score' => 'nullable|integer|min:0|max:100',
 ]);

 $sessionId = $validated['session_id']?? session('active_interview_id');
 $sessionRecord = $sessionId? InterviewSession::find($sessionId): null;
 $redirectUrl = route('interview.setup');

 if ($sessionRecord && (int) $sessionRecord->user_id!== (int) Auth::id()) {
 abort(403);
 }

 $question = null;
 if ($sessionRecord &&! empty($validated['question_id'])) {
 $question = $this->questionForSession($validated['question_id'], $sessionRecord);
 if (! $question) {
 abort(403);
 }
 }

 $abortClaim = 'aborting:'.Str::uuid();
 $abortState = $sessionRecord
 ? DB::transaction(function () use ($sessionRecord, $abortClaim) {
 $lockedSession = InterviewSession::whereKey($sessionRecord->id)
 ->where('user_id', Auth::id())
 ->lockForUpdate()
 ->firstOrFail();

 $status = (string) $lockedSession->status;
 $staleAbortClaim = str_starts_with($status, 'aborting:')
 && $lockedSession->updated_at?->lte(now()->subMinutes(10));
 if ($status === 'in_progress' || $staleAbortClaim) {
 $lockedSession->forceFill(['status' => $abortClaim])->save();

 return 'claimed';
 }

 return str_starts_with($status, 'aborting:')? 'aborting': $status;
 }, 3)
 : null;

 if ($sessionRecord && $abortState === 'claimed') {
 $sessionRecord->refresh();
 $validated['response_mode'] = $this->normalizeResponseMode($sessionRecord->response_mode?? 'text');
 $draftAnswer = $this->cleanTranscribedAnswer($validated['answer_text']?? '');

 try {
 if ($question && $this->answerSubmissionHasContent($validated, $draftAnswer)) {
 $this->persistInterviewAnswer($sessionRecord, $question, $validated, $draftAnswer, [$abortClaim]);
 }

 DB::transaction(function () use ($sessionRecord, $validated, $abortClaim) {
 $lockedSession = InterviewSession::whereKey($sessionRecord->id)
 ->where('user_id', Auth::id())
 ->lockForUpdate()
 ->firstOrFail();
 if (! hash_equals($abortClaim, (string) $lockedSession->status)) {
 throw new \RuntimeException('Interview session changed while ending early.');
 }

 if (Schema::hasTable('feedback')) {
 Feedback::where('interview_session_id', $lockedSession->id)->delete();
 }

 if (Schema::hasTable('scores')) {
 Score::where('interview_session_id', $lockedSession->id)->delete();
 }

 $lockedSession->forceFill([
 'status' => 'ended',
 'score_eligible' => false,
 'duration_seconds' => $validated['duration_seconds']?? $lockedSession->duration_seconds,
 'current_question_index' => $validated['current_question_index']?? $lockedSession->current_question_index,
 'notes' => 'Ended early by the user before final feedback generation.',
 'session_state' => null,
 'action_plan' => [
 'ended_early' => true,
 'headline' => 'Session ended early. No feedback was generated.',
 ],
 ])->save();
 }, 3);
 } catch (\Throwable $error) {
 InterviewSession::whereKey($sessionRecord->id)
 ->where('user_id', Auth::id())
 ->where('status', $abortClaim)
 ->update(['status' => 'in_progress']);

 Log::error('Interview early termination failed.', [
 'session_id' => $sessionRecord->id,
 'error_type' => $error::class,
 'message' => Str::limit($this->safeDatabaseErrorMessage($error), 300),
 ]);

 return response()->json([
 'success' => false,
 'error' => 'We could not end the interview safely. Your current recording is still available; please try again.',
 ], 500);
 }

 $redirectUrl = route('user.review', $sessionRecord->id);
 } elseif ($sessionRecord && $abortState === 'ended') {
 $redirectUrl = route('user.review', $sessionRecord->id);
 } elseif ($sessionRecord && $abortState === 'processing') {
 return response()->json([
 'success' => false,
 'error' => 'This interview is already being finalized. Please wait a moment and try again.',
 ], 409);
 } elseif ($sessionRecord && $abortState === 'aborting') {
 return response()->json([
 'success' => false,
 'error' => 'This interview is already ending safely. Please wait a moment and try again.',
 ], 409);
 }

 if (! $sessionRecord || (int) session('active_interview_id') === (int) ($sessionRecord->id?? 0)) {
 $this->forgetActiveInterviewKeys();
 }

 return response()->json([
 'success' => true,
 'redirect_url' => $redirectUrl,
 ]);
 }

 public function retryAnswer(Request $request, InterviewAnswer $answer)
 {
 if (! Auth::check()) {
 abort(403);
 }

 $answer->load(['question', 'interviewSession']);
 $session = InterviewSession::where('user_id', Auth::id())
 ->where('status', 'completed')
 ->findOrFail($answer->interview_session_id);

 if ($answer->retry_of_answer_id!== null) {
 abort(404);
 }

 $validated = $request->validate([
 'answer_text' => 'required|string|max:20000',
 'speech_transcript' => 'nullable|string|max:20000',
 'transcript_timeline' => 'nullable|string|max:50000',
 'observation_data' => 'nullable|string|max:250000',
 'pronunciation_analysis' => 'nullable|string|max:100000',
 'paste_event_count' => 'nullable|integer|min:0|max:500',
 'pasted_character_count' => 'nullable|integer|min:0|max:20000',
 'response_mode' => ['nullable', Rule::in(self::ACCEPTED_RESPONSE_MODES)],
 'wpm' => 'nullable|integer|min:0|max:400',
 'voice_duration' => 'nullable|integer|min:0|max:7200',
 'filler_words_count' => 'nullable|integer|min:0|max:500',
 'pause_count' => 'nullable|integer|min:0|max:500',
 'confidence_score' => 'nullable|integer|min:0|max:100',
 'self_reported_confidence' => 'nullable|integer|min:0|max:100',
 'eye_contact_score' => 'nullable|integer|min:0|max:100',
 'posture_score' => 'nullable|integer|min:0|max:100',
 'elapsed_seconds' => 'nullable|integer|min:0|max:7200',
 ]);

 // Retry submissions are typed-only. The retry endpoint does not accept an
 // audio file or a server-issued transcription proof, so client-supplied
 // voice fields can never be trusted as delivery evidence here.
 $validated['response_mode'] = 'text';
 $validated['speech_transcript'] = '';
 $validated['voice_duration'] = 0;
 $validated['wpm'] = 0;
 $validated['filler_words_count'] = 0;
 $validated['pause_count'] = 0;
 $validated['pronunciation_analysis'] = null;

 $answerText = $this->cleanTranscribedAnswer($validated['answer_text']);
 $answerPayload = $this->answerPersistencePayload($session, $answer->question, $validated, $answerText);
 $retry = DB::transaction(function () use ($answer, $session, $answerPayload): InterviewAnswer {
 // Lock the original answer while allocating the next sequence number. The
 // database uniqueness constraint remains the final guard against duplicates.
 InterviewAnswer::whereKey($answer->id)->lockForUpdate()->firstOrFail();

 $nextAttempt = ((int) InterviewAnswer::where('retry_of_answer_id', $answer->id)->max('attempt_number')) + 1;
 $nextAttempt = max(2, $nextAttempt);

 return InterviewAnswer::create(array_merge([
 'interview_session_id' => $session->id,
 'retry_of_answer_id' => $answer->id,
 'attempt_number' => $nextAttempt,
 'question_id' => $answer->question_id,
 ], $answerPayload));
 });

 $provider = $this->bestEvaluatedInterviewProvider(
 'feedback_generation',
 session('active_interview_feedback_provider', session('active_interview_provider', AIService::defaultProviderKey()))
 );
 session(['active_interview_feedback_provider' => $provider]);
 try {
 $feedback = AIService::generateFeedback([
 'target_position' => $session->target_position,
 'difficulty' => $session->difficulty,
 'target_language' => $this->currentLanguageConfig(),
 ], [[
 'id' => $retry->id,
 'question' => $answer->question->question_text?? '',
 'question_type' => $answer->question->type?? null,
 'answer' => $retry->answer_text,
 'is_skipped' => false,
 'expected_guide' => $answer->question->expected_guide?? null,
 'mapped_skills' => $answer->question->mapped_skills?? [],
  ]], $provider, false, false, [
  'require_provider_narratives' => true,
  'allow_provider_completion' => true,
  ]);
 } catch (\Throwable $error) {
 Log::warning('Retry answer feedback generation failed after answer save.', [
 'answer_id' => $retry->id,
 'session_id' => $session->id,
 'provider' => $provider,
 'error_type' => $error::class,
 ]);
 $feedback = ['per_question_feedback' => []];
 }

 $feedbackEvidenceProvider = $this->feedbackEvidenceProvider($feedback, $provider);
 $qFeedback = $feedback['per_question_feedback'][0]?? null;
  if ($qFeedback && ($feedback['_strict_validation_passed']?? false) === true
  && in_array(AIService::normalizeProviderKey($feedback['_provider_key']?? null), ['openai', 'gemini', 'groq', 'cohere'], true)) {
 $retryScore = $this->scoreValue($qFeedback['score']?? 0);
 $betterAnswer = trim((string) ($qFeedback['better_sample_answer']?? ''));
 try {
 $assessment = app(TrustworthyAssessmentService::class);
 $evidence = $assessment->answerEvidence(
 $retry->answer_text?? '',
 $qFeedback['ai_feedback']?? null,
 $answer->question
 );
 $rubric = $assessment->rubricLevel($retryScore);
 } catch (\Throwable $error) {
 Log::warning('Retry answer evidence assessment failed after answer save.', [
 'answer_id' => $retry->id,
 'session_id' => $session->id,
 'error_type' => $error::class,
 ]);
 $evidence = $this->fallbackAnswerEvidence((string) ($retry->answer_text?? ''), $answer->question);
 $rubric = [
 'level' => 'Not scored',
 'next_level' => 'Retry the evaluation when feedback services are available.',
 ];
 }
  $providerCoaching = array_key_exists('provider_coaching', $qFeedback)
  ? (is_array($qFeedback['provider_coaching'])? $qFeedback['provider_coaching']: [])
  : (is_array($qFeedback['coaching']?? null)? $qFeedback['coaching']: []);
 try {
 $retry->update([
 'ai_feedback' => $qFeedback['ai_feedback']?? '',
 'better_sample_answer' => $betterAnswer,
 'follow_up_question' => $qFeedback['follow_up_question']?? '',
 'clarity_score' => $this->scoreValue($qFeedback['clarity_score']?? 0),
 'relevance_score' => $this->scoreValue($qFeedback['relevance_score']?? 0),
 'grammar_score' => $this->scoreValue($qFeedback['grammar_score']?? 0),
 'score' => $retryScore,
 'scoring_confidence' => $this->scoreValue($qFeedback['scoring_confidence']?? 0),
 'star_analysis' => $this->starAnalysisFromFeedback($retry, $qFeedback),
 'evidence_map' => $evidence,
 'rubric_level' => $rubric['level'],
 'recommendation_text' => $rubric['next_level'],
 'improved_answer_source' => 'candidate_facts',
  'coaching_feedback' => $providerCoaching,
 'ai_provider' => $feedbackEvidenceProvider,
 ]);
 } catch (\Throwable $error) {
 Log::warning('Retry answer optional feedback update failed after answer save.', [
 'answer_id' => $retry->id,
 'session_id' => $session->id,
 'error_type' => $error::class,
 ]);
  $retry->forceFill(['coaching_feedback' => []])->save();
 }
  } else {
  // The retry remains saved, but local answer coaching must not stand in for
  // a provider response when every provider attempt fails validation.
  $retry->forceFill(['coaching_feedback' => []])->save();
 }

 $retry->refresh();
  $providerFeedbackReady = trim((string) ($retry->ai_feedback?? '')) !== ''
  && in_array(AIService::normalizeProviderKey($retry->ai_provider), ['openai', 'gemini', 'groq', 'cohere'], true);
  $coachingHtml = $providerFeedbackReady? view('shared.partials.provider-retry-coaching', [
  'answer' => $retry,
  'question' => $answer->question,
  ])->render(): '';

 ActivityLogger::log(
 Auth::user(),
 'interview_answer_retry_saved',
 Auth::user()->name." saved retry attempt {$retry->attempt_number} for interview session #{$session->id}.",
 $request->ip(),
 false
 );

 return response()->json([
 'success' => true,
  'feedback_status' => $providerFeedbackReady? 'verified': 'failed',
 'attempt_number' => $retry->attempt_number,
 'score' => $retry->score?? 0,
 'clarity_score' => $retry->clarity_score?? 0,
 'relevance_score' => $retry->relevance_score?? 0,
 'grammar_score' => $retry->grammar_score?? 0,
 'confidence_score' => $retry->confidence_score?? 0,
 'response_mode' => $retry->response_mode?: 'text',
 'voice_duration' => $retry->voice_duration?? 0,
 'scoring_confidence' => $retry->scoring_confidence,
 'rubric_level' => $retry->rubric_level,
 'evidence_map' => $retry->evidence_map,
  'ai_feedback' => $providerFeedbackReady? $retry->ai_feedback: '',
  'display_ai_feedback' => $providerFeedbackReady? review_feedback_without_question_text($retry->ai_feedback, $answer->question): '',
 'better_sample_answer' => $retry->better_sample_answer?: '',
 'follow_up_question' => $retry->follow_up_question?: '',
  'coaching_feedback' => $providerFeedbackReady? ($retry->coaching_feedback?? []): [],
 'coaching_html' => $coachingHtml,
 'created_at' => optional($retry->created_at)->format('M d, Y g:i A'),
 ]);
 }

 public function ensureCompletedSessionFeedbackIsCurrent(InterviewSession $session, $gameLevel = null): bool
 {
 if (! $this->completedSessionFeedbackIsStale($session)) {
 return false;
 }

 return $this->repairCompletedSessionFeedbackFromSavedData($session);
 }

 public function ensureCompletedSessionOpenAiFeedbackEvidence(InterviewSession $session, $gameLevel = null): bool
 {
 return $this->ensureCompletedSessionFeedbackIsCurrent($session, $gameLevel);
 }

 private function repairCompletedSessionFeedbackFromSavedData(InterviewSession $session): bool
 {
 try {
 return app(FeedbackCoachingRepair::class)->repairSession($session);
 } catch (\Throwable $error) {
 Log::warning('Completed interview feedback local repair failed; keeping saved report data.', [
 'session_id' => $session->id,
 'user_id' => $session->user_id,
 'error_type' => $error::class,
 'message' => Str::limit($this->safeDatabaseErrorMessage($error), 300),
 ]);

 return false;
 }
 }

 private function completedSessionFeedbackIsStale(InterviewSession $session): bool
 {
 $session->loadMissing(['score', 'feedback']);

 return! $this->completedSessionScoreIsCurrent($session)
 || app(FeedbackCoachingRepair::class)->summaryNeedsRepair($session->feedback?->coaching_summary?? null)
 || $this->completedSessionHasVoiceFeedbackEvidenceGap($session);
 }

 private function completedSessionScoreIsCurrent(InterviewSession $session): bool
 {
 $session->loadMissing('score');
 $rubric = is_array($session->score?->rubric?? null)? $session->score->rubric: [];

 return (bool) $session->score
 && (int) ($session->score->score_version?? 0) >= TrustworthyAssessmentService::SCORE_VERSION
 && (int) ($rubric['version']?? 0) >= TrustworthyAssessmentService::SCORE_VERSION;
 }

 private function completedSessionHasVoiceFeedbackEvidenceGap(InterviewSession $session): bool
 {
 if (! AIService::speechTranscriptionAvailable()) {
 return false;
 }

 return InterviewAnswer::where('interview_session_id', $session->id)
 ->whereNull('retry_of_answer_id')
 ->whereNotNull('voice_recording_path')
 ->where('voice_recording_path', '!=', '')
 ->where(function ($query) {
 $query->whereNull('delivery_transcript')
 ->orWhere('delivery_transcript', '')
 ->orWhereNull('voice_recording_transcription_status')
 ->orWhere('voice_recording_transcription_status', '!=', 'transcribed_verified');
 })
 ->where(function ($query) {
 $query->whereNull('voice_recording_transcription_status')
 ->orWhereNotIn('voice_recording_transcription_status', [
 'feedback_transcription_failed',
 'empty',
 'unavailable',
 ]);
 })
 ->exists();
 }

 private function refreshCompletedSessionFeedback(InterviewSession $session, $gameLevel = null): void
 {
 $this->repairCompletedSessionFeedbackFromSavedData($session);
 }

 private function persistInterviewAnswer(
 InterviewSession $session,
 Question $question,
 array $validated,
?string $answerText = null,
 array $allowedSessionStatuses = ['in_progress']
 ): InterviewAnswer
 {
 InterviewAnswerSchema::ensure();
 $validated['response_mode'] = $this->normalizeResponseMode($session->response_mode?? 'text');
 $answerText??= $this->cleanTranscribedAnswer($validated['answer_text']?? '');
 $validated = $this->withSubmittedVoiceFeedbackTranscript($session, $question, $validated, $answerText);
 if ($this->normalizeResponseMode($validated['response_mode']?? $session->response_mode?? 'text') === 'voice') {
 $answerText = '';
 }

 $answerPayload = $this->answerPersistencePayload($session, $question, $validated, $answerText);
 $stagedRecording = $this->stageSubmittedVoiceRecording($session, $question, $validated);

 try {
 $saved = DB::transaction(function () use (
 $session,
 $question,
 $answerPayload,
 $stagedRecording,
 $allowedSessionStatuses
 ) {
 $lockedSession = InterviewSession::whereKey($session->id)
 ->where('user_id', $session->user_id)
 ->lockForUpdate()
 ->first();

 if (! $lockedSession ||! in_array((string) $lockedSession->status, $allowedSessionStatuses, true)) {
 throw new \RuntimeException('Interview session is no longer accepting answers.');
 }

 $answer = InterviewAnswer::where('interview_session_id', $session->id)
 ->where('question_id', $question->id)
 ->whereNull('retry_of_answer_id')
 ->lockForUpdate()
 ->first();

 $previousRecording = $this->voiceRecordingReference($answer);
 if (! $answer) {
 $answer = new InterviewAnswer;
 $answer->forceFill([
 'interview_session_id' => $session->id,
 'question_id' => $question->id,
 'retry_of_answer_id' => null,
 ]);
 }

 $recordingAttributes = $stagedRecording
 ? $this->voiceRecordingAttributesFromStage($stagedRecording)
 : $this->clearedVoiceRecordingAttributes();

 $answer->forceFill(array_merge($answerPayload, $recordingAttributes))->save();

 return [
 'answer' => $answer,
 'previous_recording' => $previousRecording,
 ];
 }, 3);
 } catch (\Throwable $error) {
 $this->deleteVoiceRecordingReference($stagedRecording, 'staged_recording_rollback');

 throw $error;
 }

 $previousRecording = is_array($saved['previous_recording']?? null)
 ? $saved['previous_recording']
 : null;
 $newPath = trim((string) ($stagedRecording['path']?? ''));
 if ($previousRecording && trim((string) ($previousRecording['path']?? ''))!== $newPath) {
 $this->deleteVoiceRecordingReference($previousRecording, 'superseded_recording_cleanup');
 }

 $persistedAnswer = $saved['answer']->refresh();
 if (in_array('in_progress', $allowedSessionStatuses, true) && ! $session->game_level_id) {
  try {
   if (SystemSettings::enabled('int_ai_eval', true)) {
    GenerateAnswerProviderFeedback::dispatch((int) $session->id, (int) $persistedAnswer->id);
   }
  } catch (\Throwable $error) {
   // The answer is already durable. Final review will recover a missing
   // preparation if the queue is temporarily unavailable.
   Log::warning('Saved interview answer could not queue provider preparation.', [
    'session_id' => $session->id,
    'answer_id' => $persistedAnswer->id,
    'error_type' => $error::class,
   ]);
  }
 }

 return $persistedAnswer;
 }

  private function restoreReferencedVoiceRecording(Request $request): ?\Illuminate\Http\JsonResponse
  {
  // Inspect raw bags so Laravel does not cache allFiles() before the upload is restored.
  if ($request->files->has('voice_audio') || ! $request->request->has('voice_recording_reference')) {
   return null;
  }

  $reference = $request->input('voice_recording_reference');
  if ($reference === null || $reference === '') {
   return null;
  }

  try {
   if (! is_string($reference) || strlen($reference) > 4096) {
    throw new \InvalidArgumentException('Invalid recording reference.');
   }

   $sessionId = (int) ($request->input('session_id') ?: session('active_interview_id'));
   $questionId = (int) $request->input('question_id');
   $audio = app(PendingVoiceRecordingService::class)->resolve(
    $reference, (int) Auth::id(), $sessionId, $questionId
   );
   $request->files->set('voice_audio', $audio);
  } catch (\Throwable) {
   return response()->json([
    'success' => false,
    'error_code' => 'recording_reference_invalid',
    'error' => 'The saved recording expired. Please retry with your recording.',
   ], 422);
  }

  return null;
  }

  private function voiceRecordingUploadRules(): array
 {
 return [
 'nullable',
 'file',
 'max:'.self::VOICE_RECORDING_MAX_KILOBYTES,
 'mimetypes:'.self::VOICE_RECORDING_MIME_TYPES,
 ];
 }

 private function answerSubmissionHasContent(array $validated, string $answerText): bool
 {
 if (filter_var($validated['is_skipped']?? false, FILTER_VALIDATE_BOOLEAN)) {
 return true;
 }

 if (filter_var($validated['timed_out']?? false, FILTER_VALIDATE_BOOLEAN)) {
 return true;
 }

 $responseMode = $this->normalizeResponseMode($validated['response_mode']?? 'text');
 if ($responseMode === 'voice') {
 return $this->hasSubmittedVoiceRecording($validated);
 }

 return trim($answerText)!== '' || ($responseMode === 'hybrid' && $this->hasSubmittedVoiceRecording($validated));
 }

 private function hasSubmittedVoiceRecording(array $validated): bool
 {
 if (! $this->isVoiceResponseMode($validated['response_mode']?? 'text')) {
 return false;
 }

 $upload = $this->submittedVoiceRecording($validated);
 if (! $upload ||! $upload->isValid()) {
 return false;
 }

 $size = (int) ($upload->getSize()?: 0);

 return $size >= 128 && $size <= self::VOICE_RECORDING_MAX_KILOBYTES * 1024;
 }

 private function submittedVoiceRecording(array $validated):?UploadedFile
 {
 $upload = $validated['voice_audio']?? null;

 return $upload instanceof UploadedFile? $upload: null;
 }

 private function withSubmittedVoiceFeedbackTranscript(
 InterviewSession $session,
 Question $question,
 array $validated,
 string $answerText
 ): array {
 $validated['_voice_transcript_verified'] = false;
 $validated['_voice_duration_verified'] = false;
 $validated['_voice_transcription_source'] = null;
 $validated['pronunciation_analysis'] = null;
 $validated['voice_duration'] = 0;
 $validated['wpm'] = 0;
 $validated['filler_words_count'] = 0;
 $validated['pause_count'] = 0;
 if (! $this->hasSubmittedVoiceRecording($validated)) {
 $submittedTranscript = $this->cleanTranscribedAnswer($validated['speech_transcript']?? '');
 $proof = trim((string) ($validated['voice_transcription_proof']?? ''));
 $validated['speech_transcript'] = '';
 unset($validated['voice_transcription_proof']);
 if ($submittedTranscript!== '' || $proof!== ''
 || $this->safeVoiceRecordingTranscriptionStatus($validated['voice_recording_transcription_status']?? null) === 'transcribed_verified') {
 $validated['voice_recording_transcription_status'] = 'unverified';
 }

 return $validated;
 }

 $upload = $this->submittedVoiceRecording($validated);
 if (! $upload) {
 return $validated;
 }

 $serverDuration = app(AudioDurationService::class)->seconds($upload);
 if ($serverDuration!== null) {
 $validated['voice_duration'] = $serverDuration;
 $validated['_voice_duration_verified'] = true;
 }
 try {
 $validated['_acoustic_analysis'] = app(AudioAcousticAnalysisService::class)->analyze($upload, $serverDuration);
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback('local_acoustic_analysis', $error, $session, $question);
 $validated['_acoustic_analysis'] = ['status' => 'not_measured'];
 }
 if ($serverDuration === null && ($validated['_acoustic_analysis']['status']?? null) === 'measured') {
 $decodedSeconds = (float) ($validated['_acoustic_analysis']['analyzed_seconds']?? 0);
 if ($decodedSeconds >= 0.3) {
 $serverDuration = max(1, min(7200, (int) round($decodedSeconds)));
 $validated['voice_duration'] = $serverDuration;
 $validated['_voice_duration_verified'] = true;
 }
 }

 $submittedTranscript = $this->cleanTranscribedAnswer($validated['speech_transcript']?? '');
 $proof = trim((string) ($validated['voice_transcription_proof']?? ''));
 if ($submittedTranscript!== '' && $proof!== '') {
 $proofData = app(VoiceTranscriptionProofService::class)->verify(
 $proof,
 Auth::id(),
 $session->id,
 $question->id,
 $upload,
 $submittedTranscript
 );
 if (is_array($proofData)) {
 $validated['speech_transcript'] = $submittedTranscript;
 $validated['voice_recording_transcription_status'] = 'transcribed_verified';
 $validated['_voice_transcription_source'] = $this->safeVoiceRecordingTranscriptionSource($proofData['provider']?? null);
 $validated['_voice_transcript_verified'] = true;

 return $validated;
 }
 }

 // Client text is only a preview. If its proof is missing or invalid, never
 // use it as measured delivery evidence for the attached recording.
 $validated['speech_transcript'] = '';
 $validated['voice_recording_transcription_status'] = 'unverified';

 if (! AIService::speechTranscriptionAvailable()) {
 return $validated;
 }

 try {
 $transcription = $this->transcribeUploadedSpeechAnswer($upload, $session, $question);
 } catch (\Throwable $error) {
 Log::warning('Voice answer feedback transcription failed before save.', [
 'session_id' => $session->id,
 'question_id' => $question->id,
 'error_type' => $error::class,
 'message' => Str::limit($error->getMessage(), 300),
 ]);

 return $validated;
 }

 $transcript = $this->cleanTranscribedAnswer($transcription['transcript']?? null);
 if ($transcript!== '') {
 $validated['speech_transcript'] = $transcript;
 $validated['voice_recording_transcription_status'] = 'transcribed_verified';
 $validated['_voice_transcription_source'] = $this->safeVoiceRecordingTranscriptionSource($transcription['transcription_source']?? null);
 $validated['_voice_transcript_verified'] = true;
 } else {
 $validated['voice_recording_transcription_status'] = $this->feedbackTranscriptionStatusFrom($transcription)?: ($validated['voice_recording_transcription_status']?? null);
 }

 if (is_array($transcription['pronunciation_analysis']?? null)) {
 $validated['pronunciation_analysis'] = json_encode(
 $transcription['pronunciation_analysis'],
 JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR
 );
 }

 return $validated;
 }

 private function ensureVoiceAnswersHaveFeedbackEvidence(InterviewSession $session, Collection $answers): Collection
 {
 if ($answers->isEmpty() ||! AIService::speechTranscriptionAvailable()) {
 return $answers;
 }

 $recoverySeconds = max(1, min(
 60,
 (int) config('services.ai_transcription.finish_recovery_timeout_seconds', 20)
 ));
 $deadlineAt = AIService::speechTranscriptionDeadlineAt(true, null, $recoverySeconds);

 return $answers->map(function ($answer) use ($session, $deadlineAt) {
 if (! $answer instanceof InterviewAnswer
 ||! $this->answerHasStoredVoiceRecording($answer)
 ||! ($answer->question instanceof Question)) {
 return $answer;
 }

 $deliveryTranscript = trim((string) ($answer->delivery_transcript?? ''));
 $transcriptionStatus = $this->safeVoiceRecordingTranscriptionStatus($answer->voice_recording_transcription_status?? null);
 if ($deliveryTranscript!== '' && $transcriptionStatus === 'transcribed_verified') {
 return $answer;
 }

 // Every missing voice transcript shares this one finish-recovery deadline.
 // This prevents N recordings from each starting a fresh full provider/local
 // timeout while still allowing high-confidence local ASR as the final fallback.
 if ($deadlineAt - microtime(true) < 1.0) {
 return $answer;
 }

 $upload = $this->uploadedFileForStoredVoiceRecording($answer);
 if (! $upload) {
 return $answer;
 }

 try {
 $transcription = $this->transcribeUploadedSpeechAnswer(
 $upload,
 $session,
 $answer->question,
 '',
 true,
 $deadlineAt,
 false
 );
 } catch (\Throwable $error) {
 Log::warning('Stored voice answer feedback transcription failed.', [
 'session_id' => $session->id,
 'answer_id' => $answer->id,
 'question_id' => $answer->question_id,
 'error_type' => $error::class,
 'message' => Str::limit($error->getMessage(), 300),
 ]);

 return $answer;
 }

 $transcript = $this->cleanTranscribedAnswer($transcription['transcript']?? null);
 if ($transcript === '') {
 $answer->forceFill([
 'voice_recording_transcription_status' => $this->feedbackTranscriptionStatusFrom($transcription)?: $answer->voice_recording_transcription_status,
 'voice_recording_transcription_source' => null,
 ])->save();

 return $answer->refresh()->load('question');
 }

 $responseMode = $this->isVoiceResponseMode($answer->response_mode?? $session->response_mode?? 'voice')? $this->normalizeResponseMode($answer->response_mode?? $session->response_mode?? 'voice'): 'voice';
 $duration = app(AudioDurationService::class)->seconds($upload);
 try {
 $acousticAnalysis = app(AudioAcousticAnalysisService::class)->analyze($upload, $duration);
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback('stored_local_acoustic_analysis', $error, $session, $answer->question);
 $acousticAnalysis = ['status' => 'not_measured'];
 }
 if ($duration === null && ($acousticAnalysis['status']?? null) === 'measured') {
 $decodedSeconds = (float) ($acousticAnalysis['analyzed_seconds']?? 0);
 if ($decodedSeconds >= 0.3) {
 $duration = max(1, min(7200, (int) round($decodedSeconds)));
 }
 }
 $deliveryMetrics = $this->deliveryMetricsFrom([
 'response_mode' => $responseMode,
 'voice_duration' => $duration?? 0,
 '_voice_duration_verified' => $duration!== null,
 '_acoustic_analysis' => $acousticAnalysis,
 'pause_count' => 0,
 ], $transcript);
 $pronunciationAnalysis = app(LocalSpeechAssessmentService::class)
 ->normalizeAssessment($transcription['pronunciation_analysis']?? null);
 $pronunciationScore = app(LocalSpeechAssessmentService::class)->scoreFrom($pronunciationAnalysis);
 $metrics = array_merge($deliveryMetrics, [
 'response_mode' => $responseMode,
 'is_skipped' => (bool) ($answer->is_skipped?? false),
 'elapsed_seconds' => $this->clampInt($answer->elapsed_seconds?? 0, 0, 7200),
 'acoustic_analysis' => $acousticAnalysis,
 'pronunciation_analysis' => $pronunciationAnalysis,
 'pronunciation_score' => $pronunciationScore,
 ]);
 $observationData = $this->safeObservationData(
 $session,
 $answer->question,
 is_array($answer->observation_data?? null)? $answer->observation_data: [],
 $transcript,
 $metrics
 );
 $coachingFeedback = $this->safeCoachingFeedback(
 $session,
 $answer->question,
 $transcript,
 $metrics,
 $observationData,
 'stored_voice_answer_coaching'
 );

 $answer->forceFill([
 'delivery_transcript' => $transcript,
 'voice_recording_transcription_status' => 'transcribed_verified',
 'voice_recording_transcription_source' => $this->safeVoiceRecordingTranscriptionSource($transcription['transcription_source']?? null),
 'pronunciation_analysis' => $pronunciationAnalysis,
 'pronunciation_score' => $pronunciationScore,
 'wpm' => $deliveryMetrics['wpm'],
 'voice_duration' => $deliveryMetrics['voice_duration'],
 'filler_words_count' => $deliveryMetrics['filler_words_count'],
 'pause_count' => $deliveryMetrics['pause_count'],
 'observation_data' => $observationData,
 'coaching_feedback' => $coachingFeedback,
 'response_mode' => $responseMode,
 ])->save();

 return $answer->refresh()->load('question');
 })->values();
 }

 private function feedbackTranscriptionStatusFrom(array $transcription):?string
 {
 $status = $this->safeVoiceRecordingTranscriptionStatus($transcription['transcription_status']?? null);

 return $status === 'failed'? 'feedback_transcription_failed': $status;
 }

 private function uploadedFileForStoredVoiceRecording(InterviewAnswer $answer):?UploadedFile
 {
 $disk = (string) ($answer->voice_recording_disk?: 'local');
 $path = trim((string) ($answer->voice_recording_path?: ''));
 if ($disk!== 'local' || $path === '') {
 return null;
 }

 $storage = Storage::disk($disk);
 if (! $storage->exists($path)) {
 return null;
 }

 $realPath = $storage->path($path);
 if (! is_string($realPath) ||! is_readable($realPath)) {
 return null;
 }

 return new UploadedFile(
 $realPath,
 basename($path),
 $answer->voice_recording_mime_type?: 'audio/webm',
 null,
 true
 );
 }

 private function stageSubmittedVoiceRecording(
 InterviewSession $session,
 Question $question,
 array $validated
 ):?array {
 if (! $this->hasSubmittedVoiceRecording($validated)) {
 return null;
 }

 $upload = $this->submittedVoiceRecording($validated);
 if (! $upload) {
 return null;
 }

 $disk = 'local';
 $extension = $this->voiceRecordingExtensionForUpload($upload);
 $directory = 'interview_voice_answers/user_'.$session->user_id.'/session_'.$session->id;
 $path = $directory.'/question_'.$question->id.'_'.Str::uuid().'.'.$extension;
 $storage = Storage::disk($disk);
 $mimeType = $this->safeVoiceRecordingMimeType($upload);
 $byteSize = (int) ($upload->getSize()?: 0);
 $originalName = Str::limit((string) $upload->getClientOriginalName(), 255, '');
 $transcriptionStatus = $this->safeVoiceRecordingTranscriptionStatus($validated['voice_recording_transcription_status']?? null);
 $transcriptionSource = $this->safeVoiceRecordingTranscriptionSource($validated['_voice_transcription_source']?? null);
 $stored = null;

 try {
 $stored = $storage->putFileAs(
 $directory,
 $upload,
 basename($path)
 );
 $storedSuccessfully = is_string($stored)
 && $stored!== ''
 && $this->storedVoiceRecordingMatchesUpload($storage, $stored, $upload, $byteSize);
 } catch (\Throwable $error) {
 $this->cleanupFailedStagedVoiceRecording($storage, $path, $stored);

 throw new \RuntimeException('Voice recording could not be stored.', 0, $error);
 }

 if (! $storedSuccessfully) {
 $this->cleanupFailedStagedVoiceRecording($storage, $path, $stored);

 throw new \RuntimeException('Voice recording could not be stored and verified.');
 }

 return [
 'disk' => $disk,
 'path' => $stored,
 'mime_type' => $mimeType,
 'byte_size' => $byteSize,
 'original_name' => $originalName,
 'transcription_status' => $transcriptionStatus,
 'transcription_source' => $transcriptionSource,
 'uploaded_at' => now(),
 ];
 }

 private function storedVoiceRecordingMatchesUpload(
 mixed $storage,
 string $stored,
 UploadedFile $upload,
 int $expectedByteSize
 ): bool {
 try {
 if (! $storage->exists($stored) || (int) $storage->size($stored)!== $expectedByteSize) {
 return false;
 }

 $sourcePath = $upload->getRealPath();
 $storedPath = $storage->path($stored);
 if (! is_string($sourcePath) ||! is_string($storedPath)
 ||! is_readable($sourcePath) ||! is_readable($storedPath)) {
 return false;
 }

 $sourceHash = @hash_file('sha256', $sourcePath);
 $storedHash = @hash_file('sha256', $storedPath);

 return is_string($sourceHash)
 && is_string($storedHash)
 && hash_equals($sourceHash, $storedHash);
 } catch (\Throwable) {
 return false;
 }
 }

 private function cleanupFailedStagedVoiceRecording(mixed $storage, string $intendedPath, mixed $returnedPath): void
 {
 $paths = [$intendedPath];
 if (is_string($returnedPath) && trim($returnedPath)!== '') {
 $paths[] = trim($returnedPath);
 }

 foreach (array_unique($paths) as $path) {
 try {
 $storage->delete($path);
 } catch (\Throwable) {
 // The failed or unverifiable write is the actionable error.
 }
 }
 }

 private function voiceRecordingAttributesFromStage(array $stagedRecording): array
 {
 return [
 'voice_recording_disk' => $stagedRecording['disk'],
 'voice_recording_path' => $stagedRecording['path'],
 'voice_recording_mime_type' => $stagedRecording['mime_type'],
 'voice_recording_byte_size' => $stagedRecording['byte_size'],
 'voice_recording_original_name' => $stagedRecording['original_name'],
 'voice_recording_transcription_status' => $stagedRecording['transcription_status'],
 'voice_recording_transcription_source' => $stagedRecording['transcription_source'],
 'voice_recording_uploaded_at' => $stagedRecording['uploaded_at'],
 ];
 }

 private function clearedVoiceRecordingAttributes(): array
 {
 return [
 'voice_recording_disk' => null,
 'voice_recording_path' => null,
 'voice_recording_mime_type' => null,
 'voice_recording_byte_size' => 0,
 'voice_recording_original_name' => null,
 'voice_recording_transcription_status' => null,
 'voice_recording_transcription_source' => null,
 'voice_recording_uploaded_at' => null,
 ];
 }

 private function voiceRecordingReference(?InterviewAnswer $answer):?array
 {
 if (! $answer) {
 return null;
 }

 $path = trim((string) ($answer->voice_recording_path?: ''));
 if ($path === '') {
 return null;
 }

 return [
 'disk' => (string) ($answer->voice_recording_disk?: 'local'),
 'path' => $path,
 ];
 }

 private function deleteVoiceRecordingReference(?array $recording, string $reason): void
 {
 $disk = trim((string) ($recording['disk']?? ''));
 $path = trim((string) ($recording['path']?? ''));
 if ($disk === '' || $path === '') {
 return;
 }

 try {
 if (! Storage::disk($disk)->delete($path)) {
 Log::warning('Voice recording cleanup did not delete the stored file.', [
 'disk' => $disk,
 'path' => $path,
 'reason' => $reason,
 ]);
 }
 } catch (\Throwable $error) {
 Log::warning('Voice recording cleanup failed.', [
 'disk' => $disk,
 'path' => $path,
 'reason' => $reason,
 'error_type' => $error::class,
 'message' => Str::limit($this->safeDatabaseErrorMessage($error), 300),
 ]);
 }
 }

 private function voiceRecordingExtensionForUpload(UploadedFile $upload): string
 {
 $extension = strtolower((string) $upload->guessExtension());
 if (in_array($extension, ['webm', 'm4a', 'mp4', 'mp3', 'mpeg', 'wav', 'ogg'], true)) {
 return $extension === 'mpeg'? 'mp3': $extension;
 }

 return match ($this->safeVoiceRecordingMimeType($upload)) {
 'audio/mp4', 'audio/m4a', 'audio/x-m4a', 'video/mp4' => 'm4a',
 'audio/mpeg', 'audio/mpga' => 'mp3',
 'audio/wav', 'audio/x-wav' => 'wav',
 'audio/ogg' => 'ogg',
 default => 'webm',
 };
 }

 private function safeVoiceRecordingMimeType(UploadedFile $upload): string
 {
 $acceptedMimeTypes = explode(',', self::VOICE_RECORDING_MIME_TYPES);
 $mimeCandidates = [
 strtolower((string) $upload->getClientMimeType()),
 strtolower((string) $upload->getMimeType()),
 ];

 foreach ($mimeCandidates as $mimeType) {
 if (in_array($mimeType, $acceptedMimeTypes, true)) {
 return $this->normalizeStoredVoiceRecordingMimeType($mimeType);
 }
 }

 return 'audio/webm';
 }

 private function normalizeStoredVoiceRecordingMimeType(string $mimeType): string
 {
 return match (strtolower(trim($mimeType))) {
 'video/webm' => 'audio/webm',
 'video/mp4' => 'audio/mp4',
 default => strtolower(trim($mimeType)),
 };
 }

 private function safeVoiceRecordingTranscriptionStatus(mixed $status):?string
 {
 $status = strtolower(trim((string) $status));
 $status = preg_replace('/[^a-z0-9_\-]/', '', $status)?: '';

 return $status!== ''? Str::limit($status, 40, ''): null;
 }

 private function safeVoiceRecordingTranscriptionSource(mixed $source):?string
 {
 $source = strtolower(trim((string) $source));
 $source = preg_replace('/[^a-z0-9._-]+/', '-', $source)?? '';
 $source = trim(preg_replace('/-+/', '-', $source)?? $source, '.-_');

 return $source!== ''? substr($source, 0, 64): null;
 }

 private function answerPersistencePayload(InterviewSession $session, Question $question, array $validated,?string $answerText = null): array
 {
 $responseMode = $this->normalizeResponseMode($validated['response_mode']?? $session->response_mode?? 'text');
 $validated['response_mode'] = $responseMode;
 $answerText??= $this->cleanTranscribedAnswer($validated['answer_text']?? '');
 $deliveryTranscript = $this->deliveryTranscriptFrom($validated, $answerText);
 $assessmentAnswerText = $answerText!== ''? $answerText: $deliveryTranscript;
 $transcriptTimeline = $this->jsonPayloadFrom($validated['transcript_timeline']?? null);
 try {
 $deliveryMetrics = $this->deliveryMetricsFrom($validated, $deliveryTranscript);
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback('delivery_metrics', $error, $session, $question);
 $deliveryMetrics = $this->fallbackDeliveryMetrics($validated);
 }

 try {
 $integrity = $this->answerIntegrityFrom($validated, $assessmentAnswerText, $transcriptTimeline);
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback('answer_integrity', $error, $session, $question);
 $integrity = $this->fallbackAnswerIntegrity($validated);
 }

 $pronunciationAnalysis = app(LocalSpeechAssessmentService::class)
 ->normalizeAssessment($this->jsonPayloadFrom($validated['pronunciation_analysis']?? null));
 $pronunciationScore = app(LocalSpeechAssessmentService::class)->scoreFrom($pronunciationAnalysis);

 $metrics = array_merge($deliveryMetrics, [
 'response_mode' => $responseMode,
 'is_skipped' => filter_var($validated['is_skipped']?? false, FILTER_VALIDATE_BOOLEAN),
 'elapsed_seconds' => $this->clampInt($validated['elapsed_seconds']?? 0, 0, 7200),
 'acoustic_analysis' => is_array($validated['_acoustic_analysis']?? null)? $validated['_acoustic_analysis']: null,
 'pronunciation_analysis' => $pronunciationAnalysis,
 'pronunciation_score' => $pronunciationScore,
 ]);
 $observationData = $this->safeObservationData(
 $session,
 $question,
 $this->jsonPayloadFrom($validated['observation_data']?? null),
 $deliveryTranscript,
 $metrics
 );
 $coachingFeedback = $this->safeCoachingFeedback(
 $session,
 $question,
 $assessmentAnswerText,
 $metrics,
 $observationData,
 'answer_coaching'
 );

 return array_merge([
 'answer_text' => $answerText,
 'delivery_transcript' => $deliveryTranscript!== ''? $deliveryTranscript: null,
 'transcript_timeline' => $transcriptTimeline,
 'paste_event_count' => $integrity['paste_event_count'],
 'pasted_character_count' => $integrity['pasted_character_count'],
 'ai_generated_likelihood' => $integrity['ai_generated_likelihood'],
 'answer_integrity_flags' => $integrity['answer_integrity_flags'],
 'observation_data' => $observationData,
 'pronunciation_analysis' => $pronunciationAnalysis,
 'pronunciation_score' => $pronunciationScore,
 'coaching_feedback' => $coachingFeedback,
 'response_mode' => $responseMode,
 'is_skipped' => filter_var($validated['is_skipped']?? false, FILTER_VALIDATE_BOOLEAN),
 'timed_out' => filter_var($validated['timed_out']?? false, FILTER_VALIDATE_BOOLEAN),
 'elapsed_seconds' => $this->clampInt($validated['elapsed_seconds']?? 0, 0, 7200),
 'wpm' => $deliveryMetrics['wpm'],
 'voice_duration' => $deliveryMetrics['voice_duration'],
 'filler_words_count' => $deliveryMetrics['filler_words_count'],
 'pause_count' => $deliveryMetrics['pause_count'],
 'confidence_score' => $deliveryMetrics['confidence_score'],
 'self_reported_confidence' => $validated['self_reported_confidence']?? null,
 'eye_contact_score' => $deliveryMetrics['eye_contact_score'],
 'posture_score' => $deliveryMetrics['posture_score'],
 ], $this->integrityAuditFields($integrity));
 }

 private function safeObservationData(
 InterviewSession $session,
 Question $question,?array $clientData,
 string $deliveryTranscript,
 array $metrics
 ): array {
 try {
 $cameraEnabled = (bool) data_get($session->accommodation_profile, 'camera_detection', data_get($session->accommodation_profile, 'camera_coaching', false));
 $clientData = is_array($clientData)? $clientData: [];
 if ($cameraEnabled) {
 // The server selects the strict camera protocol whenever the session has
 // camera detection enabled; clients cannot opt out by omitting the marker.
 $clientData['camera_detection_protocol'] = max(2, (int) ($clientData['camera_detection_protocol']?? data_get($clientData, 'camera.camera_detection_protocol', 0)));
 }

 return app(EvidenceBasedCoachingService::class)->normalizeObservationData(
 $clientData,
 $deliveryTranscript,
 $metrics,
 $cameraEnabled
 );
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback('observation_data', $error, $session, $question);

 return $this->fallbackObservationData($deliveryTranscript, $metrics, (bool) data_get($session->accommodation_profile, 'camera_detection', data_get($session->accommodation_profile, 'camera_coaching', false)));
 }
 }

 private function safeCoachingFeedback(
 InterviewSession $session,
 Question|array|null $question,
 string $answerText,
 array $metrics,
 array $observationData,
 string $stage
 ): array {
 try {
 return app(EvidenceBasedCoachingService::class)->forAnswer(
 $answerText,
 $question,
 $metrics,
 $observationData
 );
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback($stage, $error, $session, $question);

 return $this->fallbackAnswerCoaching($answerText, $question, $metrics, $observationData);
 }
 }

 private function sessionCoachingSummaryWithProviderFeedback(
 $answers,
 InterviewSession $session,
 mixed $sessionFeedback,
?string $feedbackSource = null,
?array $reviewContext = null
 ): array
 {
 $summary = $this->safeSessionCoachingSummary($answers, $session);
 $reviewContext = is_array($reviewContext)? $reviewContext: [];
 if ($reviewContext!== []) {
 $summary['review_context'] = $this->summaryReviewContext($reviewContext, $feedbackSource);
 }
 if (! is_array($sessionFeedback)) {
 return $summary;
 }

 $overallSummary = trim((string) ($sessionFeedback['overall_summary']?? ''));
 if ($overallSummary === '') {
 return $summary;
 }

 $summary['overall_summary'] = Str::limit($overallSummary, 700, '');
 $summary['overall_summary_source'] = match (AIService::normalizeProviderKey($feedbackSource)) {
 'localmodel' => 'local_trained_model',
 'local' => 'local_evidence',
 default => 'ai_provider_validated',
 };
 $overallFeedback = trim((string) ($sessionFeedback['overall_feedback'] ?? ''));
 $providerKey = AIService::normalizeProviderKey($feedbackSource);
 if ($overallFeedback !== '' && $providerKey !== ''
 && ! in_array($providerKey, ['local', 'localmodel'], true)
 && AIService::providerIsSupported($providerKey)
 && ($reviewContext['session_feedback_source'] ?? 'ai_provider') === 'ai_provider') {
 $summary['overall_feedback'] = $overallFeedback;
 $summary['overall_feedback_source'] = 'ai_provider_validated';
 }

 return $summary;
 }

 private function summaryReviewContext(array $reviewContext,?string $feedbackSource = null): array
 {
 $providerKey = AIService::normalizeProviderKey($feedbackSource)?: (string) ($reviewContext['provider_key']?? 'local');

 return [
 'schema_version' => trim((string) ($reviewContext['schema_version']?? 'interview_feedback_v9')),
 'rubric_name' => trim((string) ($reviewContext['rubric_name']?? 'SpeakReady detailed interview feedback rubric')),
 'rubric_version' => trim((string) ($reviewContext['rubric_version']?? 'score-v'.TrustworthyAssessmentService::SCORE_VERSION)),
 'score_version' => (int) ($reviewContext['score_version']?? TrustworthyAssessmentService::SCORE_VERSION),
 'coaching_version' => (int) ($reviewContext['coaching_version']?? EvidenceBasedCoachingService::VERSION),
 'provider_key' => $providerKey,
 'provider_source' => trim((string) ($reviewContext['provider_source']?? match ($providerKey) {
 'localmodel' => 'local_trained_model',
 'local' => 'local_evidence',
 default => 'ai_provider',
 })),
  'local_fallback' => (bool) ($reviewContext['local_fallback']?? false),
  'local_fallback_reason' => trim((string) ($reviewContext['local_fallback_reason']?? '')),
  'providers_attempted' => array_values(array_filter(array_map(
  fn ($provider): string => AIService::normalizeProviderKey($provider),
  (array) ($reviewContext['providers_attempted']?? [])
  ))),
  'provider_failure_reasons' => is_array($reviewContext['provider_failure_reasons']?? null)
  ? $reviewContext['provider_failure_reasons']
  : [],
 'provider_confidence' => trim((string) ($reviewContext['provider_confidence']?? 'medium')),
 'insufficient_data' => (bool) ($reviewContext['insufficient_data']?? false),
 'evidence_policy' => trim((string) ($reviewContext['evidence_policy']?? 'Scores and comments use only saved answer evidence, the exact question, and explicit missing requirements.')),
 'confidence_policy' => trim((string) ($reviewContext['confidence_policy']?? 'Confidence is based on answer detail, evidence quotes, missing data, and score checks.')),
 'rubric_dimensions' => is_array($reviewContext['rubric_dimensions']?? null)? $reviewContext['rubric_dimensions']: [],
 'coverage' => is_array($reviewContext['coverage']?? null)? $reviewContext['coverage']: [],
 'risk_flags' => array_values(array_filter(array_map(
 fn ($flag): string => is_scalar($flag)? trim((string) $flag): '',
 (array) ($reviewContext['risk_flags']?? [])
 ))),
 'feedback_quality' => is_array($reviewContext['feedback_quality']?? null)? $reviewContext['feedback_quality']: [],
 'limitation' => trim((string) ($reviewContext['limitation']?? 'This is AI coaching feedback checked against saved answer evidence, not a human hiring decision.')),
 ];
 }

 private function safeSessionCoachingSummary($answers, InterviewSession $session): array
 {
 try {
 return app(EvidenceBasedCoachingService::class)->sessionSummary($answers->values());
 } catch (\Throwable $error) {
 Log::warning('Interview session optional coaching summary failed; using fallback.', [
 'session_id' => $session->id,
 'user_id' => $session->user_id,
 'error_type' => $error::class,
 'message' => Str::limit($error->getMessage(), 300),
 ]);

 return $this->fallbackSessionCoachingSummary($answers);
 }
 }

 private function fallbackSessionCoachingSummary($answers): array
 {
 $answers = $answers instanceof Collection? $answers->values(): collect($answers)->values();
 $contentOverview = [
 'directly_answered' => 0,
 'partially_answered' => 0,
 'low_relevance' => 0,
 'insufficient_evidence' => 0,
 'skipped' => 0,
 'not_evaluated' => 0,
 ];
 $questionImprovements = [];
 $questionIds = [];
 $questionTexts = [];
 $evidenceQuotes = [];
 $missingPoints = [];

 foreach ($answers as $index => $answer) {
 if (! $answer instanceof InterviewAnswer) {
 continue;
 }

 $alignment = is_array($answer->coaching_feedback?? null)? (array) data_get($answer->coaching_feedback, 'content_alignment', []): [];
 $status = (string) ($alignment['status']?? ((bool) ($answer->is_skipped?? false)? 'skipped': 'not_evaluated'));
 if (! array_key_exists($status, $contentOverview)) {
 $status = 'not_evaluated';
 }
 $contentOverview[$status]++;

 $questionText = $this->questionTextFrom($answer->question)?: 'Question '.($index + 1);
 $questionId = $this->questionIdFrom($answer->question);
 $excerpt = trim((string) ($alignment['evidence_quotes'][0]?? preg_replace('/\s+/u', ' ', mb_substr($this->answerContentForAssessment($answer), 0, 180))));
 $answerMissingPoints = is_array($alignment['missing_points']?? null)? array_values(array_filter($alignment['missing_points'])): ['A full coaching summary could not be generated for this answer.'];

 if ($questionId!== null) {
 $questionIds[] = $questionId;
 }
 $questionTexts[] = $questionText;
 if ($excerpt!== '') {
 $evidenceQuotes[] = $excerpt;
 }
 $missingPoints = array_merge($missingPoints, $answerMissingPoints);

 $questionImprovements[] = [
 'question_number' => $index + 1,
 'question_id' => $questionId,
 'answer_id' => $answer->id,
 'question' => $questionText,
 'status' => $status,
 'status_label' => Str::headline(str_replace('_', ' ', $status)),
 'relevance_score' => $this->scoreValue($answer->relevance_score?? 0),
 'what_worked' => $excerpt!== ''? 'The saved answer included this useful detail: "'.$excerpt.'".': 'The answer was saved and remains available for manual review.',
 'improvement_focus' => $answerMissingPoints[0]?? 'Give a fuller answer check.',
 'next_attempt' => 'Re-answer "'.$questionText.'" directly, then add one specific supporting detail.',
 'success_check' => 'A reviewer can identify the sentence that answers the question and the detail that supports it.',
 'evidence_quote' => $excerpt,
 'missing_points' => $answerMissingPoints,
 ];
 }

 $answerCount = $answers->count();

 return [
 'version' => EvidenceBasedCoachingService::VERSION,
 'focus_headline' => 'Backup coaching summary made from saved answers.',
 'filler_total' => 0,
 'filler_breakdown' => [],
 'observations' => [
 "Question results for {$answerCount} answers used saved answer feedback because the full summary was not available.",
 'No new speaking or camera notes were added in this backup summary.',
 ],
 'priority_actions' => $answerCount > 0? [[
 'issue_code' => 'fallback_summary_review',
 'area' => 'Answer match',
 'severity' => 50,
 'affected_count' => $answerCount,
 'eligible_count' => $answerCount,
 'observation' => 'The report was finished with a backup summary.',
 'action' => 'Review each question note and add the missing direct-answer detail in the next try.',
 'success_check' => 'Each answer starts by answering its question and adds one true supporting detail.',
 'questions' => array_values(array_unique($questionTexts)),
 'question_ids' => array_values(array_unique($questionIds)),
 'evidence_quotes' => array_slice(array_values(array_unique($evidenceQuotes)), 0, 3),
 'missing_points' => array_slice(array_values(array_unique(array_filter($missingPoints))), 0, 3),
 'rank' => 1,
 ]]: [],
 'content_overview' => $contentOverview,
 'question_improvements' => $questionImprovements,
 'coverage' => [
 'answers' => $answerCount,
 'delivery_measured' => 0,
 'camera_measured' => 0,
 'camera_insufficient' => 0,
 ],
 'feedback_quality' => [
 'status' => 'limited',
 'checks_passed' => 2,
 'checks_total' => 4,
 'completeness_percent' => 50,
 'scope' => 'Backup session summary based on saved answers and answer coaching.',
 'limitation' => 'The full session summary was not available, so treat this as a limited review.',
 ],
 'transparency_note' => 'This report used a backup summary after optional coaching failed. Scores and answer text were still saved. No missing speaking or camera signal was guessed.',
 ];
 }

 private function fallbackDeliveryMetrics(array $input): array
 {
 $isVoiceMode = $this->isVoiceResponseMode($input['response_mode']?? 'text');
 $durationVerified = filter_var($input['_voice_duration_verified']?? false, FILTER_VALIDATE_BOOLEAN);

 return [
 'wpm' => 0,
 'voice_duration' => $isVoiceMode && $durationVerified? $this->clampInt($input['voice_duration']?? 0, 0, 7200): 0,
 'filler_words_count' => 0,
 'pause_count' => 0,
 'confidence_score' => 0,
 'eye_contact_score' => 0,
 'posture_score' => 0,
 ];
 }

 private function fallbackAnswerIntegrity(array $input): array
 {
 $pasteEventCount = $this->clampInt($input['paste_event_count']?? 0, 0, 500);
 $pastedCharacterCount = $this->clampInt($input['pasted_character_count']?? 0, 0, 20000);
 $largePasteDetected = $pasteEventCount > 0 && $pastedCharacterCount >= 80;

 return [
 'paste_event_count' => $pasteEventCount,
 'pasted_character_count' => $pastedCharacterCount,
 'ai_generated_likelihood' => 0,
 'answer_integrity_flags' => [
 'copy_paste_detected' => $pasteEventCount > 0,
 'large_paste_detected' => $largePasteDetected,
 'rapid_long_answer' => false,
 'possible_ai_generated_answer' => false,
 'ai_template_likelihood' => 0,
 'signals' => $pasteEventCount > 0? ['paste_event_recorded']: [],
 ],
 ];
 }

 private function fallbackObservationData(string $deliveryTranscript, array $metrics, bool $cameraEnabled): array
 {
 $duration = $this->clampInt($metrics['voice_duration']?? 0, 0, 7200);
 $wordCount = TranscriptService::wordCount($deliveryTranscript);
 $deliveryMeasured = $this->isVoiceResponseMode($metrics['response_mode']?? 'text')
 && $duration > 0
 && $wordCount > 0;
 $fillerWords = $deliveryMeasured? $this->clampInt($metrics['filler_words_count']?? 0, 0, 500): 0;

 return [
 'version' => EvidenceBasedCoachingService::VERSION,
 'delivery' => [
 'status' => $deliveryMeasured? 'measured': 'not_measured',
 'source' => $deliveryMeasured? 'transcript_detected': null,
 'word_count' => $deliveryMeasured? $wordCount: null,
 'duration_seconds' => $deliveryMeasured? $duration: null,
 'wpm' => $deliveryMeasured? $this->clampInt($metrics['wpm']?? 0, 0, 400): null,
 'pause_count' => $deliveryMeasured? $this->clampInt($metrics['pause_count']?? 0, 0, 500): null,
 'filler_total' => $deliveryMeasured? $fillerWords: null,
 'high_confidence_filler_total' => null,
 'context_sensitive_filler_total' => null,
 'actionable_filler_total' => $deliveryMeasured? $fillerWords: null,
 'filler_breakdown' => [],
 'filler_rate_per_100' => $deliveryMeasured? round(($fillerWords / max(1, $wordCount)) * 100, 1): null,
 'filler_events' => [],
 'caveat' => 'Automatic delivery coaching was limited. The answer was saved, but detailed transcript analysis could not complete for this request.',
 ],
 'camera' => $this->fallbackCameraObservation($cameraEnabled),
 ];
 }

 private function fallbackCameraObservation(bool $cameraEnabled): array
 {
 return [
 'status' => 'not_measured',
 'sample_count' => 0,
 'detection_count' => 0,
            'camera_facing_count' => 0,
            'centered_count' => 0,
            'framing_quality_count' => 0,
            'framing_quality_measured_count' => 0,
            'pose_detected_count' => 0,
            'shoulders_visible_count' => 0,
            'shoulders_level_count' => 0,
            'shoulders_level_measured_count' => 0,
 'upright_posture_count' => 0,
 'upright_posture_measured_count' => 0,
 'movement_measured_count' => 0,
            'high_movement_count' => 0,
            'face_visibility_percent' => null,
            'camera_facing_percent' => null,
            'centered_percent' => null,
            'framing_quality_percent' => null,
            'shoulders_level_percent' => null,
            'upright_posture_percent' => null,
            'average_movement_score' => null,
 'high_movement_percent' => null,
            'average_sample_quality' => null,
            'low_quality_sample_count' => 0,
            'low_quality_sample_percent' => null,
            'average_face_confidence' => null,
            'average_face_size_percent' => null,
            'average_camera_facing_score' => null,
            'face_size_too_far_count' => 0,
            'face_size_too_close_count' => 0,
 'samples' => [],
 'source' => null,
 'unavailable_reason' => $cameraEnabled? 'analysis_unavailable': null,
 'camera_detection_protocol' => $cameraEnabled? 2: 0,
 'quality_data_present' => false,
 'high_confidence' => false,
 'reliability_percent' => null,
 'reliability_band' => null,
 'reliability_checks' => [],
 'caveat' => 'Optional camera detection was not measured. It is never used to guess confidence, honesty, personality, job fit, or intent.',
 ];
 }

 private function fallbackAnswerCoaching(string $answerText, Question|array|null $question, array $metrics, array $observationData): array
 {
 $wordCount = TranscriptService::wordCount($answerText);
 $isSkipped = (bool) ($metrics['is_skipped']?? false) || $wordCount === 0;
 $alignmentStatus = $isSkipped? 'skipped': ($wordCount < 10? 'insufficient_evidence': 'not_evaluated');
 $contentStatus = $wordCount === 0? 'unscored': ($wordCount < 10? 'limited_evidence': 'limited_evidence');
 $questionText = $this->questionTextFrom($question)?: 'this question';
 $questionId = $this->questionIdFrom($question);
 $answerExcerpt = trim((string) preg_replace('/\s+/u', ' ', mb_substr($answerText, 0, 220)));
 $deliveryStatus = (string) data_get($observationData, 'delivery.status', 'not_measured');
 $cameraStatus = (string) data_get($observationData, 'camera.status', 'not_measured');
 $questionTip = $this->fallbackQuestionTip($question);
 $deliveryFeedback = [
 'status' => $deliveryStatus === 'measured'? 'measured': 'not_measured',
 'observation' => $deliveryStatus === 'measured'? 'Voice details were saved, but detailed speaking coaching could not finish for this request.': 'Speaking was not measured for this answer, so no filler, pace, or pause note was made.',
 'tip' => 'Record a voice answer again if you want speaking coaching based on the transcript.',
 'tips' => ['Record a voice answer again if you want speaking coaching based on the transcript.'],
 'evidence' => $deliveryStatus === 'measured'? [
 'duration_seconds' => data_get($observationData, 'delivery.duration_seconds'),
 'wpm' => data_get($observationData, 'delivery.wpm'),
 'pause_count' => data_get($observationData, 'delivery.pause_count'),
 'word_count' => data_get($observationData, 'delivery.word_count'),
 'filler_total' => data_get($observationData, 'delivery.filler_total'),
 'filler_rate_per_100' => data_get($observationData, 'delivery.filler_rate_per_100'),
 'filler_breakdown' => [],
 'filler_events' => [],
 ]: [],
 'limitation' => 'Automatic speaking coaching was not available, so the saved details are shown without a full review.',
 ];
        $cameraFeedback = [
            'status' => $cameraStatus === 'insufficient_data'? 'insufficient_data': 'not_measured',
            'observation' => 'Optional camera detection was not measured for this answer.',
            'tip' => 'Use steady front lighting and keep your face and shoulders within the preview when possible.',
            'tips' => ['Use steady front lighting and keep your face and shoulders within the preview when possible.'],
            'evidence' => [],
            'limitation' => 'Camera detection was not available or could not be used for this request.',
        ];
 $contentAlignment = [
 'answer_id' => $metrics['answer_id']?? null,
 'question_id' => $questionId,
 'question' => $questionText,
 'status' => $alignmentStatus,
 'evidence_quotes' => $answerExcerpt!== ''? [$answerExcerpt]: [],
 'missing_points' => $isSkipped? ['No answer was sent, so the needed points are still missing.']: ['The app could not check how well this saved answer matched the question.'],
 'what_worked' => $answerExcerpt!== ''? 'Your answer was saved and can still be reviewed from the submitted text.': 'The response was saved as submitted.',
 'improvement_focus' => 'Re-read the question and make the first sentence answer it directly.',
 'action' => 'Add one truthful, specific detail that supports your main answer.',
 'next_attempt_steps' => [
 'Start with a direct answer to the exact question.',
 'Add one specific example, action, or result you can verify.',
 ],
 'success_check' => 'A reviewer can point to the exact sentence that answers the question and the detail that supports it.',
 'evaluation_source' => 'local_fallback',
 ];

 return [
 'version' => EvidenceBasedCoachingService::VERSION,
 'analysis_status' => [
 'content' => $contentStatus,
 'alignment' => $alignmentStatus,
 'delivery' => $deliveryFeedback['status'],
 'camera' => $cameraFeedback['status'],
 ],
 'delivery_feedback' => $deliveryFeedback,
 'camera_feedback' => $cameraFeedback,
 'question_tip' => $questionTip,
 'content_alignment' => $contentAlignment,
 'feedback_quality' => [
 'status' => 'limited',
 'checks_passed' => 0,
 'checks_total' => 4,
 'completeness_percent' => 0,
 'scope' => 'Backup feedback used because automatic coaching was not available.',
 'limitation' => 'This confirms the answer was saved but does not give a full automatic review.',
 ],
 'delivery' => $deliveryFeedback,
 'camera' => $cameraFeedback,
 'question' => [
 'intent' => $questionTip['framework'],
 'title' => $questionTip['title'],
 'what_it_tests' => $questionTip['what_it_tests'],
 'framework' => $questionTip['steps'],
 'tip' => $questionTip['guidance'],
 'expected_guide' => $questionTip['expected_guide'],
 'mapped_skills' => $questionTip['mapped_skills'],
 ],
 'priority_actions' => [[
 'issue_code' => 'fallback_relevance_review',
 'area' => 'Answer match',
 'severity' => 50,
 'affected_count' => 1,
 'eligible_count' => 1,
 'observation' => 'The answer was saved, but automatic coaching was not available.',
 'action' => 'Check that the first sentence directly answers the question and add one specific supporting detail.',
 'success_check' => 'The next try clearly answers the question and includes one true detail.',
 'questions' => [$questionText],
 'question_ids' => $questionId!== null? [$questionId]: [],
 'evidence_quotes' => $answerExcerpt!== ''? [$answerExcerpt]: [],
 'missing_points' => $contentAlignment['missing_points'],
 'rank' => 1,
 ]],
 'transparency_note' => 'The answer was saved with backup coaching because automatic review was not available. Treat this as a limited review, not a full score.',
 ];
 }

 private function fallbackQuestionTip(Question|array|null $question): array
 {
 $expectedGuide = $question instanceof Question? ($question->expected_guide?? null): (is_array($question)? ($question['expected_guide']?? null): null);
 $mappedSkills = $question instanceof Question? ($question->mapped_skills?? []): (is_array($question)? ($question['mapped_skills']?? []): []);

 return [
 'framework' => 'direct_evidence',
 'title' => 'Direct-answer plan',
 'what_it_tests' => 'Whether the answer is clear and supports the main claim.',
 'steps' => [
 'Answer the exact question in the first sentence.',
 'Add one true example or reason that fits the question.',
 'Explain your personal contribution or judgment.',
 'Close with a true result, effect, or lesson when it fits.',
 ],
 'guidance' => 'Answer directly, support the claim with true detail, and avoid details that do not help answer the question.',
 'expected_guide' => filled($expectedGuide)? mb_substr((string) $expectedGuide, 0, 800): null,
 'mapped_skills' => is_array($mappedSkills)? $mappedSkills: [],
 ];
 }

 private function safeAssessmentAnswerEvidence(
 TrustworthyAssessmentService $assessment,
 InterviewSession $session,
 InterviewAnswer $answer,?string $feedback,
 string $stage
 ): array {
 try {
 return $assessment->answerEvidence(
 $this->answerContentForAssessment($answer),
 $feedback,
 $answer->question
 );
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback($stage, $error, $session, $answer->question);

 return $this->fallbackAnswerEvidence($this->answerContentForAssessment($answer), $answer->question);
 }
 }

 private function safeGroundedRevisionTemplate(
 TrustworthyAssessmentService $assessment,
 InterviewSession $session,
 InterviewAnswer $answer,
 array $evidence,
 string $stage,?string $fallback = null
 ): string {
 try {
 $revision = $assessment->groundedRevisionTemplate($this->answerContentForAssessment($answer), $evidence);
 if (trim($revision)!== '') {
 return $revision;
 }
 } catch (\Throwable $error) {
 $this->logAnswerAnalysisFallback($stage, $error, $session, $answer->question);
 }

 $fallback = trim((string) $fallback);

 return $fallback!== ''? $fallback: $this->fallbackGroundedRevisionTemplate($this->answerContentForAssessment($answer), $answer->question);
 }

 private function fallbackGroundedRevisionTemplate(string $answerText, Question|array|null $question): string
 {
 $clean = trim((string) preg_replace('/\s+/', ' ', $answerText));
 if ($clean === '') {
 return '';
 }

 $questionText = $this->questionTextFrom($question);
 if (function_exists('review_question_based_better_answer')) {
 return review_question_based_better_answer($questionText, $clean);
 }

 return rtrim(mb_substr($clean, 0, 700), '.!?').'. I would keep the answer focused, direct, and connected to the role.';
 }

 private function safeSessionMetadata(
 TrustworthyAssessmentService $assessment,
 InterviewSession $session,
 $answers,
 array $metrics,
 int $starScore
 ): array {
 try {
 return $assessment->sessionMetadata($session, $answers, $metrics, $starScore);
 } catch (\Throwable $error) {
 Log::warning('Interview session assessment metadata failed; using fallback.', [
 'session_id' => $session->id,
 'user_id' => $session->user_id,
 'error_type' => $error::class,
 'message' => Str::limit($error->getMessage(), 300),
 ]);

 return $this->fallbackSessionMetadata($session, $answers, $metrics, $starScore);
 }
 }

 private function fallbackSessionMetadata(
 InterviewSession $session,
 $answers,
 array $metrics,
 int $starScore
 ): array {
 $answers = $answers instanceof Collection? $answers->values(): collect($answers)->values();
 $starApplicable = $answers->contains(
 fn ($answer): bool => $answer instanceof InterviewAnswer
 && QuestionIntentService::starApplicable($answer->question)
 );
 $languageScoring =! ((bool) data_get($session->accommodation_profile, 'separate_language_scoring', false));
 $overall = AIService::calculateWeightedReadinessScore(
 $metrics['clarity']?? 0,
 $metrics['relevance']?? 0,
 $languageScoring? ($metrics['grammar']?? 0): 0,
 $metrics['professionalism']?? 0,
 $starScore,
 $starApplicable,
 $languageScoring
 );
 $answerConfidences = $answers
 ->pluck('scoring_confidence')
 ->filter(fn ($value): bool => is_numeric($value) && (int) $value > 0);
 return [
 'overall' => $overall,
 'readiness_band' => $this->fallbackReadinessBand($overall),
 'scoring_confidence' => $answerConfidences->isNotEmpty()? max(20, min(80, (int) round($answerConfidences->avg()))): 45,
 'evidence_map' => $answers->mapWithKeys(function ($answer): array {
 if (! $answer instanceof InterviewAnswer) {
 return [];
 }

 return [
 $answer->id => $this->fallbackAnswerEvidence(
 $this->answerContentForAssessment($answer),
 $answer->question
 ),
 ];
 })->all(),
 'rubric' => [
 'version' => TrustworthyAssessmentService::SCORE_VERSION,
 'scale' => [
 '1' => 'Not enough detail',
 '2' => 'Some detail',
 '3' => 'Good job detail',
 '4' => 'Strong detail with your action and result',
 ],
 'weights' => [
 'clarity' => 25,
 'relevance' => 35,
 'professionalism' => 20,
 'grammar' => $languageScoring? 10: 0,
 'star_when_applicable' => $starApplicable? 10: 0,
 ],
 'body_language_included' => false,
 'fallback_metadata' => true,
 ],
 ];
 }

 private function fallbackReadinessBand(int $score): string
 {
 return $score >= 80? 'Ready for Simulation': ($score >= 60? 'Nearly Ready': 'Developing');
 }

 private function safeActionPlan(InterviewSession $session, Score $score, Feedback $feedback, $answers): array
 {
 try {
 return $this->buildActionPlan($session, $score, $feedback, $answers);
 } catch (\Throwable $error) {
 Log::warning('Interview action plan generation failed; using fallback.', [
 'session_id' => $session->id,
 'user_id' => $session->user_id,
 'error_type' => $error::class,
 'message' => Str::limit($error->getMessage(), 300),
 ]);

 $overall = (int) ($score->overall_readiness_score?? 0);

 return [
 'headline' => 'Next focus: Fluency & Clarity',
 'target_score' => min(100, max(60, $overall + 10)),
 'next_session' => [
 'difficulty' => $overall >= 80? 'hard': ($overall >= 60? 'medium': 'easy'),
 'assistance_level' => 'standard',
 'question_types' => [],
 ],
 'priorities' => [[
 'skill' => 'Fluency & Clarity',
 'score' => (int) ($score->clarity_score?? 0),
 'task' => 'Practice one answer again and organize it into context, action, and true result.',
 ]],
 'recommended_paths' => [],
 'summary' => trim($feedback->improvement_suggestions?? '')?: 'Practice your weakest answer again and add only true details you can check.',
 'generated_at' => now()->toIso8601String(),
 'fallback' => true,
 ];
 }
 }

 private function fallbackAnswerEvidence(string $answerText, Question|array|null $question): array
 {
 $excerpt = trim((string) preg_replace('/\s+/u', ' ', mb_substr($answerText, 0, 220)));

 return [
 'supporting_excerpts' => $excerpt!== ''? [$excerpt]: [],
 'missing_evidence' => ['A dependable automatic answer check was unavailable for this retry.'],
 'feedback_basis' => null,
 'question_text' => $this->questionTextFrom($question)?: null,
 'question_intent' => 'direct_evidence',
 'star_applicable' => false,
 'result_required' => true,
 'personal_action_required' => true,
 'has_result' => false,
 'has_personal_action' => false,
 ];
 }

 private function logAnswerAnalysisFallback(string $stage, \Throwable $error, InterviewSession $session, Question|array|null $question): void
 {
 Log::warning('Interview answer optional analysis failed; using fallback.', [
 'stage' => $stage,
 'session_id' => $session->id,
 'question_id' => $this->questionIdFrom($question),
 'error_type' => $error::class,
 'message' => Str::limit($error->getMessage(), 300),
 ]);
 }

 private function questionTextFrom(Question|array|null $question): string
 {
 if ($question instanceof Question) {
 return trim((string) $question->question_text);
 }

 if (is_array($question)) {
 return trim((string) ($question['question_text']?? $question['question']?? ''));
 }

 return '';
 }

 private function questionIdFrom(Question|array|null $question):?int
 {
 if ($question instanceof Question) {
 return $question->id!== null? (int) $question->id: null;
 }

 if (is_array($question) && isset($question['id']) && is_numeric($question['id'])) {
 return (int) $question['id'];
 }

 return null;
 }

 private function safeDatabaseErrorMessage(\Throwable $error): string
 {
 $message = $error->getPrevious()?->getMessage()?: $error->getMessage();
 $message = preg_replace('/\s+/', ' ', $message)?: '';

 return trim($message);
 }

 private function currentLanguageConfig(): array
 {
 return Setting::languageConfig(Setting::preferredLanguageFor(Auth::user()));
 }

 private function normalizeResponseMode(mixed $mode): string
 {
 return match (strtolower(trim((string) $mode))) {
 'voice' => 'voice',
 'hybrid', 'voice_and_text' => 'hybrid',
 default => 'text',
 };
 }

 private function isVoiceResponseMode(mixed $mode): bool
 {
 return in_array($this->normalizeResponseMode($mode), self::VOICE_RESPONSE_MODES, true);
 }

 private function deliveryMetricsFrom(array $input, string $deliveryTranscript): array
 {
 $isVoiceMode = $this->isVoiceResponseMode($input['response_mode']?? 'text');
 $durationVerified = filter_var($input['_voice_duration_verified']?? false, FILTER_VALIDATE_BOOLEAN);
 $voiceDuration = $isVoiceMode && $durationVerified
 ? $this->clampInt($input['voice_duration']?? 0, 0, 7200)
 : 0;
 $wordCount = TranscriptService::wordCount($deliveryTranscript);
 $hasVoiceTranscript = $isVoiceMode && $wordCount > 0;
 $hasMeasuredDuration = $hasVoiceTranscript && $voiceDuration > 0;
 $acoustic = is_array($input['_acoustic_analysis']?? null)? $input['_acoustic_analysis']: [];
 $paceDuration = AudioAcousticAnalysisService::elapsedPaceDurationSeconds($acoustic, $voiceDuration);
 $wpm = $hasMeasuredDuration? $this->clampInt(round(($wordCount / $paceDuration) * 60), 0, 400): 0;
 $fillerWords = $hasVoiceTranscript? $this->clampInt(TranscriptService::countFillerWords($deliveryTranscript), 0, 500): 0;
 $pauseCount = $isVoiceMode && ($acoustic['status']?? null) === 'measured'
 ? $this->clampInt($acoustic['pause_count']?? 0, 0, 500): 0;

 return [
 'wpm' => $wpm,
 'voice_duration' => $voiceDuration,
 'filler_words_count' => $fillerWords,
 'pause_count' => $pauseCount,
 // Confidence is a personal trait and is not inferred from pace,
 // filler candidates, pauses, answer length, or camera behavior.
 'confidence_score' => 0,
 // Legacy client scores are deliberately ignored. Structured camera
 // samples are stored separately and are never part of readiness.
 'eye_contact_score' => 0,
 'posture_score' => 0,
 ];
 }

 private function coachingMetricsFromAnswer(
 InterviewAnswer $answer,?int $scoringConfidence = null,?InterviewSession $session = null,
 array $evaluation = []
 ): array {
 return array_merge([
 'answer_id' => $answer->id,
 'response_mode' => $answer->response_mode?? 'text',
 'voice_duration' => $answer->voice_duration?? 0,
 'wpm' => $answer->wpm?? 0,
 'filler_words_count' => $answer->filler_words_count?? 0,
 'pause_count' => $answer->pause_count?? 0,
 'acoustic_analysis' => data_get($answer->observation_data, 'delivery.acoustic'),
 'delivery_transcript' => $answer->delivery_transcript,
 'pronunciation_analysis' => $answer->pronunciation_analysis,
 'pronunciation_score' => $answer->pronunciation_score,
 'scoring_confidence' => $scoringConfidence?? $answer->scoring_confidence?? 0,
 'is_skipped' => (bool) ($answer->is_skipped?? false),
 'camera_detection_enabled' => (bool) data_get($session?->accommodation_profile, 'camera_detection', data_get($session?->accommodation_profile, 'camera_coaching', false)),
 'camera_coaching_enabled' => (bool) data_get($session?->accommodation_profile, 'camera_detection', data_get($session?->accommodation_profile, 'camera_coaching', false)),
 ], $evaluation);
 }

 private function coachingEvaluationMetrics(array $feedback): array
 {
 return [
 'relevance_score' => $this->scoreValue($feedback['relevance_score']?? 0),
 'evidence_quotes' => is_array($feedback['evidence_quotes']?? null)? $feedback['evidence_quotes']: [],
 'missing_evidence' => is_array($feedback['missing_evidence']?? null)? $feedback['missing_evidence']: [],
 'evaluation_source' => is_scalar($feedback['evaluation_source']?? null)? trim((string) $feedback['evaluation_source']): null,
 'answer_alignment' => is_scalar($feedback['answer_alignment']?? null)? trim((string) $feedback['answer_alignment']): null,
 'question_focus' => is_scalar($feedback['question_focus']?? null)? trim((string) $feedback['question_focus']): null,
 'feedback_quality' => is_array($feedback['feedback_quality']?? null)? $feedback['feedback_quality']: [],
 'score_calibration' => is_array($feedback['score_calibration']?? null)? $feedback['score_calibration']: [],
 'provider_coaching' => is_array($feedback['provider_coaching']?? null)? $feedback['provider_coaching']: [],
 'is_skipped' => (bool) ($feedback['is_skipped']?? false),
 'is_too_short' => (bool) ($feedback['is_too_short']?? false),
 ];
 }

 private function deliveryTranscriptFrom(array $input, string $answerText): string
 {
 if (! $this->isVoiceResponseMode($input['response_mode']?? 'text')) {
 return '';
 }

 // Delivery evidence is server-owned. The flag is set only after an audio-bound
 // proof succeeds or the server independently transcribes the attached audio.
 if (! filter_var($input['_voice_transcript_verified']?? false, FILTER_VALIDATE_BOOLEAN)) {
 return '';
 }

 $speechTranscript = (string) ($input['speech_transcript']?? '');
 $speechTranscript = $this->cleanTranscribedAnswer($speechTranscript);

 return $speechTranscript;
 }

 private function deliveryTranscriptMatchesAnswer(string $speechTranscript, string $answerText): bool
 {
 $tokenCounts = static function (string $text): array {
 preg_match_all('/\b[\pL\pN][\pL\pN\'\x{2019}-]*\b/u', mb_strtolower($text, 'UTF-8'), $matches);
 $counts = [];
 foreach (($matches[0]?? []) as $token) {
 $counts[$token] = ($counts[$token]?? 0) + 1;
 }

 return $counts;
 };

 $speechCounts = $tokenCounts($speechTranscript);
 $answerCounts = $tokenCounts($answerText);
 $speechWordCount = array_sum($speechCounts);
 if ($speechWordCount === 0) {
 return false;
 }

 $matchingWords = 0;
 foreach ($speechCounts as $word => $count) {
 $matchingWords += min($count, (int) ($answerCounts[$word]?? 0));
 }

 return ($matchingWords / $speechWordCount) >=.8;
 }

 private function answerIntegrityFrom(array $input, string $answerText,?array $timeline): array
 {
 $wordCount = TranscriptService::wordCount($answerText);
 $charCount = strlen($answerText);
 $elapsedSeconds = $this->clampInt($input['elapsed_seconds']?? 0, 0, 7200);
 $voiceDuration = $this->clampInt($input['voice_duration']?? 0, 0, 7200);
 [$timelinePasteCount, $timelinePastedChars] = $this->pasteSignalsFromTimeline($timeline);

 $pasteEventCount = max(
 $this->clampInt($input['paste_event_count']?? 0, 0, 500),
 $timelinePasteCount
 );
 $pastedCharacterCount = max(
 $this->clampInt($input['pasted_character_count']?? 0, 0, 20000),
 $timelinePastedChars
 );

 $largePasteDetected = $pasteEventCount > 0
 && ($pastedCharacterCount >= 80 || ($charCount > 0 && $pastedCharacterCount >= (int) round($charCount * 0.35)));
 $rapidLongAnswer = $wordCount >= 70
 && $elapsedSeconds > 0
 && $elapsedSeconds <= max(18, (int) floor($wordCount / 4))
 && $voiceDuration <= 0;
 $copyPasteDetected = $pasteEventCount > 0 || $rapidLongAnswer;
 $aiLikelihood = $this->aiGeneratedLikelihood($answerText, $copyPasteDetected, $elapsedSeconds, $voiceDuration);

 $signals = [];
 if ($pasteEventCount > 0) {
 $signals[] = 'paste_event_recorded';
 }
 if ($largePasteDetected) {
 $signals[] = 'large_paste_volume';
 }
 if ($rapidLongAnswer) {
 $signals[] = 'rapid_long_text_entry';
 }
 if ($aiLikelihood >= 70) {
 $signals[] = 'possible_ai_generated_answer';
 } elseif ($aiLikelihood >= 50) {
 $signals[] = 'ai_template_language';
 }

 return [
 'paste_event_count' => $pasteEventCount,
 'pasted_character_count' => $pastedCharacterCount,
 'ai_generated_likelihood' => $aiLikelihood,
 'answer_integrity_flags' => [
 'copy_paste_detected' => $copyPasteDetected,
 'large_paste_detected' => $largePasteDetected,
 'rapid_long_answer' => $rapidLongAnswer,
 'possible_ai_generated_answer' => $aiLikelihood >= 70,
 'ai_template_likelihood' => $aiLikelihood,
 'signals' => $signals,
 ],
 ];
 }

 private function pasteSignalsFromTimeline(?array $timeline): array
 {
 $count = 0;
 $chars = 0;

 foreach ($timeline?? [] as $point) {
 if (! is_array($point)) {
 continue;
 }

 $event = (string) ($point['event']?? '');
 if (in_array($event, ['paste', 'large_paste'], true)) {
 $count++;
 $chars += $this->clampInt($point['pasted_chars']?? 0, 0, 20000);
 }
 }

 return [$count, $chars];
 }

 private function aiGeneratedLikelihood(string $answerText, bool $copyPasteDetected, int $elapsedSeconds, int $voiceDuration): int
 {
 $wordCount = TranscriptService::wordCount($answerText);
 if ($wordCount === 0) {
 return 0;
 }

 $lower = Str::lower($answerText);
 if (Str::contains($lower, ['as an ai', 'as a language model', 'i do not have personal experiences'])) {
 return 95;
 }

 $score = 0;
 $aiPhrasePatterns = [
 '/\bleverage\b/i',
 '/\butili[sz]e\b/i',
 '/\bfoster\b/i',
 '/\bstreamline\b/i',
 '/\brobust\b/i',
 '/\bcomprehensive\b/i',
 '/\bstakeholders?\b/i',
 '/\bmeasurable outcomes?\b/i',
 '/\bbest practices?\b/i',
 '/\bcontinuous improvement\b/i',
 '/\bin conclusion\b/i',
 '/\bfurthermore\b/i',
 '/\bmoreover\b/i',
 '/\bin addition\b/i',
 '/\boverall\b/i',
 '/\bmy approach would be\b/i',
 '/\bI would ensure\b/i',
 '/\bI would focus on\b/i',
 ];

 $phraseHits = 0;
 foreach ($aiPhrasePatterns as $pattern) {
 $phraseHits += preg_match($pattern, $answerText)? 1: 0;
 }
 $score += min(34, $phraseHits * 7);

 $sentenceCount = max(1, preg_match_all('/[.!?]+/', $answerText)?: 1);
 $averageSentenceWords = $wordCount / $sentenceCount;
 if ($wordCount >= 80 && $sentenceCount >= 4 && $averageSentenceWords >= 14 && $averageSentenceWords <= 28) {
 $score += 12;
 }
 if ($wordCount >= 90 &&! preg_match('/\b(um|uh|like|you know|I mean)\b/i', $answerText)) {
 $score += 8;
 }
 if (! preg_match('/\b\d+(?:\.\d+)?%?|\bpercent\b|\bminutes?\b|\bdays?\b|\bhours?\b|\bPHP\b|\bpesos?\b/i', $answerText)) {
 $score += 8;
 }
 if (! preg_match('/\bI\s+(led|owned|built|created|resolved|improved|reduced|increased|delivered|designed|implemented|organized|managed|tested|analyzed|coordinated|handled|supported|communicated)\b/i', $answerText)) {
 $score += 10;
 }
 if ($copyPasteDetected && $wordCount >= 50) {
 $score += 12;
 }
 if ($wordCount >= 70 && $elapsedSeconds > 0 && $elapsedSeconds <= max(18, (int) floor($wordCount / 4)) && $voiceDuration <= 0) {
 $score += 16;
 }

 return $this->scoreValue($score);
 }

 private function integrityAuditFields(array $integrity): array
 {
 $flags = $integrity['answer_integrity_flags']?? [];
 $reasons = [];

 if ((bool) ($flags['copy_paste_detected']?? false)) {
 $reasons[] = 'copy/paste activity detected';
 }
 if ((bool) ($flags['possible_ai_generated_answer']?? false)) {
 $reasons[] = 'possible AI-generated answer pattern detected';
 }

 if ($reasons === []) {
 return [];
 }

 return [
 'audit_status' => 'flagged',
 'flagged_reason' => 'Integrity review suggested: '.implode('; ', $reasons).'.',
 ];
 }

 private function jsonPayloadFrom(?string $payload):?array
 {
 if ($payload === null || trim($payload) === '') {
 return null;
 }

 $decoded = json_decode($payload, true);

 return is_array($decoded)? $decoded: null;
 }

 private function createInterviewQuestion(
 InterviewSession $session,?Category $category,
 $questionText,
 string $difficulty,
 array $selectedTypes = [],
 int $index = 0,
 array $sourceMetadata = [],
 bool $saveToAdminBank = false
 ):?Question {
 $questionText = trim((string) $questionText);
 $categoryId = $category?->id?? $session->category_id;

 if ($questionText === '' ||! $categoryId) {
 return null;
 }

 $questionType = $sourceMetadata['question_type']?? $this->questionTypeForIndex($questionText, $selectedTypes, $index);
 if (($sourceMetadata['source_type']?? null) !== 'real_interview_opening') {
 $questionType = $this->selectedQuestionTypeForIndex($session, $index)?? $questionType;
 }
 $defaultCoaching = $this->defaultQuestionCoachingMetadata($questionType);
 $questionData = [
 'category_id' => $categoryId,
 'question_text' => $questionText,
 'difficulty' => $difficulty,
 'type' => $questionType,
 'status' => 'active',
 'expected_guide' => filled($sourceMetadata['expected_guide']?? null)? $sourceMetadata['expected_guide']: $defaultCoaching['expected_guide'],
 'industry' => $sourceMetadata['industry']?? $session->job_category,
 'seniority' => $sourceMetadata['seniority']?? $session->question_seniority,
 'exemplar_answer' => $sourceMetadata['exemplar_answer']?? null,
 'mapped_skills' =>! empty($sourceMetadata['mapped_skills']?? [])? $sourceMetadata['mapped_skills']: $defaultCoaching['mapped_skills'],
 'source_name' => $sourceMetadata['source_name']?? null,
 'source_url' => $sourceMetadata['source_url']?? null,
 'source_type' => $sourceMetadata['source_type']?? null,
 'ai_provider' => $this->evidenceProviderKey($sourceMetadata['ai_provider']?? null),
 'target_position' => $sourceMetadata['target_position']?? trim((string) $session->target_position),
 'position_key' => $sourceMetadata['position_key']?? $this->questionBankPositionKey($session->target_position),
 'language_code' => $sourceMetadata['language_code']?? null,
 'reuse_context_key' => $sourceMetadata['reuse_context_key']?? null,
 'is_reusable' => (bool) ($sourceMetadata['is_reusable']?? false),
 ];

 $sessionQuestion = Question::create(array_merge($questionData, [
 'interview_session_id' => $session->id,
 ]));

 if ($saveToAdminBank) {
 $this->saveGeneratedQuestionToAdminBank($questionData);
 }

 return $sessionQuestion;
 }

 /**
  * Prepare the whole role-based sequence before a session is opened. A short,
  * repeated, or mismatched provider result never becomes a local question.
  *
  * @return array<int, array{text: string, provider: string, type: ?string, bank_question_id?: int, expected_guide?: ?string, mapped_skills?: ?array, exemplar_answer?: ?string}>
  */
 private function prepareInterviewQuestionSet(InterviewSession $session, string $requestedProvider, ?array $dataset, string $openingText, float $deadlineAt): array
 {
  $count = max(1, min(30, (int) $session->num_questions));
  $position = trim((string) $session->target_position);
  $selectedTypes = $this->decodeQuestionTypes($session->question_types);
  $plan = [];
  $groups = [];
  for ($index = 0; $index < $count; $index++) {
   $type = $selectedTypes === [] ? null : $selectedTypes[$index % count($selectedTypes)];
   $key = $type ?? 'Mixed';
   $plan[] = $key;
   $groups[$key] ??= ['type' => $type, 'needed' => 0, 'questions' => []];
   $groups[$key]['needed']++;
  }

  $alignment = app(InterviewQuestionAlignmentService::class);
  $languageConfig = $this->currentLanguageConfig();
  $checkEnglishQuestionType = ($languageConfig['code'] ?? 'en') === 'en';
  $seen = [$this->normalizedQuestionText($openingText) => true];
  $excluded = [$openingText];
  $bankQuestionCount = 0;
  $personalized = ! $this->questionBankSourceIsReusable($session);
  if (! $personalized) {
   $bankQuestionCount = $this->seedPreparedQuestionsFromBank(
    $session, $position, $selectedTypes, $languageConfig, $checkEnglishQuestionType,
    $groups, $seen, $excluded
   );
  }

  $bankRescueCount = 0;
  if ($personalized) {
   $rescueGroups = $groups;
   $rescueSeen = $seen;
   $rescueExcluded = $excluded;
   $bankRescueCount = $this->seedPreparedQuestionsFromBank(
    $session, $position, $selectedTypes, $languageConfig, $checkEnglishQuestionType,
    $rescueGroups, $rescueSeen, $rescueExcluded
   );
  }
  $fullBankRescueAvailable = $personalized && $bankRescueCount === $count;
  $generationDeadlineAt = $bankRescueCount > 0
   ? min($deadlineAt, microtime(true) + ($fullBankRescueAvailable ? 60 : 120))
   : $deadlineAt;
  $configuredProviderCount = count(array_filter(
   AIService::supportedProviderOptions(),
   fn (array $option): bool => (bool) ($option['enabled'] ?? false)
  ));
  $configuredProviderAvailable = $configuredProviderCount > 0;

  if ($bankQuestionCount === $count) {
   return $this->orderedPreparedInterviewQuestions($plan, $groups);
  }

  $batchSize = 10;
  $generationCallCount = 0;
  $providerReturnedCount = 0;
  $attemptedProviders = [];
  $rejectionCounts = ['provider' => 0, 'duplicate' => 0, 'format' => 0, 'role' => 0, 'type' => 0];
  $generate = function (int $requestedCount, array $types, ?callable $validator, bool $fullBatch) use ($session, $requestedProvider, $dataset, $languageConfig, &$excluded, $generationDeadlineAt, $fullBankRescueAvailable, $configuredProviderAvailable, $configuredProviderCount, &$generationCallCount, &$providerReturnedCount, &$attemptedProviders): ?array {
   if (! $configuredProviderAvailable) {
    return null;
   }
   $providerLimit = 4;
   $timeoutProviderSlots = min(4, $configuredProviderCount);
   $generationAttempts = $fullBankRescueAvailable || $timeoutProviderSlots > 1 ? 1 : 2;
   $remainingBudget = (int) floor($generationDeadlineAt - microtime(true) - 3);
   if ($remainingBudget < 3) {
    return null;
   }

   $generation = AIService::generateQuestionsWithProvider(
    $requestedCount,
    trim((string) $session->target_position),
    (string) $session->difficulty,
    (string) $session->interview_focus,
    $requestedProvider,
    $session->resume_text,
    $session->job_description,
    $types,
    (string) ($session->ai_assistance_level ?: 'standard'),
    $dataset,
    $languageConfig,
    (bool) data_get($session->accommodation_profile, 'simplified_questions', false),
    [
     'exclude_question_texts' => $excluded,
     'question_validator' => $validator,
     'timeout_seconds' => min($fullBatch ? 50 : 30, max(3, intdiv($remainingBudget, $timeoutProviderSlots * $generationAttempts))),
     'attempts' => 1,
     'generation_attempts' => $generationAttempts,
     'max_providers' => $providerLimit,
     'request_deadline_at' => $generationDeadlineAt,
    ]
   );
   $generationCallCount++;
   $providerReturnedCount += count($generation['questions']);
   $attemptedProviders = array_values(array_unique(array_merge(
    $attemptedProviders,
    $generation['attempted_providers']
   )));

   return $generation;
  };

  if (count($groups) > 1 && $bankQuestionCount === 0) {
   $mixedValidator = $checkEnglishQuestionType
    ? function (string $question) use ($groups): bool {
     foreach ($groups as $group) {
      if ($this->questionMatchesSelectedType($question, $group['type'])) {
       return true;
      }
     }

     return false;
    }
    : null;
   $generation = $generate($count, $selectedTypes, $mixedValidator, true);
   $candidates = [];
   foreach (($generation['questions'] ?? []) as $generatedIndex => $generatedText) {
    $provider = AIService::normalizeProviderKey($generation['question_providers'][$generatedIndex] ?? $generation['provider'] ?? null);
    $questionText = trim(preg_replace('/\s+/u', ' ', (string) $generatedText) ?? '');
    $normalized = $this->normalizedQuestionText($questionText);
    if ($provider === '') {
     $rejectionCounts['provider']++;
     continue;
    }
    if ($normalized === '' || isset($seen[$normalized])) {
     $rejectionCounts['duplicate']++;
     continue;
    }
    if (substr_count($questionText, '?') !== 1
     || TranscriptService::wordCount($questionText) < 5
     || TranscriptService::wordCount($questionText) > 75) {
     $rejectionCounts['format']++;
     continue;
    }
    $excluded[] = $questionText;
    if (! $alignment->isRoleRelevant($questionText, $position, (string) $session->job_description)) {
     $rejectionCounts['role']++;
     continue;
    }

    $matches = [];
    foreach ($groups as $key => $group) {
     if (! $checkEnglishQuestionType || $this->questionMatchesSelectedType($questionText, $group['type'])) {
      $matches[] = $key;
     }
    }
    if ($matches === []) {
     $rejectionCounts['type']++;
     continue;
    }

    $seen[$normalized] = true;
    $candidates[] = ['text' => $questionText, 'provider' => $provider, 'matches' => $matches];
   }

   // Assign unambiguous questions first so a question matching two types does
   // not occupy the only slot available to a question matching one type.
   foreach ([true, false] as $singleMatchPass) {
    foreach ($candidates as $candidate) {
     if ((count($candidate['matches']) === 1) !== $singleMatchPass) {
      continue;
     }
     $eligible = array_values(array_filter(
      $candidate['matches'],
      fn (string $key): bool => count($groups[$key]['questions']) < $groups[$key]['needed']
     ));
     if ($eligible === []) {
      continue;
     }
     usort($eligible, fn (string $a, string $b): int =>
      ($groups[$b]['needed'] - count($groups[$b]['questions']))
      <=> ($groups[$a]['needed'] - count($groups[$a]['questions']))
     );
     $key = $eligible[0];
     $groups[$key]['questions'][] = [
      'text' => $candidate['text'],
      'provider' => $candidate['provider'],
      'type' => $groups[$key]['type'],
     ];
    }
   }
  }

  foreach ($groups as &$group) {
   $attemptLimit = 2;
   for ($attempt = 0; $attempt < $attemptLimit && count($group['questions']) < $group['needed']; $attempt++) {
    $remaining = $group['needed'] - count($group['questions']);
    $generation = $generate(
     min($batchSize, $remaining),
     $group['type'] === null ? [] : [$group['type']],
     $checkEnglishQuestionType && $group['type'] !== null
      ? fn (string $question): bool => $this->questionMatchesSelectedType($question, $group['type'])
      : null,
     count($groups) === 1
    );
    if ($generation === null) {
     break;
    }
    if (empty($generation['questions'])) {
     break;
    }

    foreach ($generation['questions'] as $generatedIndex => $generatedText) {
     $provider = AIService::normalizeProviderKey($generation['question_providers'][$generatedIndex] ?? $generation['provider'] ?? null);
     $questionText = trim(preg_replace('/\s+/u', ' ', (string) $generatedText) ?? '');
     $normalized = $this->normalizedQuestionText($questionText);
     if ($provider === '') {
      $rejectionCounts['provider']++;
      continue;
     }
     if ($normalized === '' || isset($seen[$normalized])) {
      $rejectionCounts['duplicate']++;
      continue;
     }
     if (substr_count($questionText, '?') !== 1
      || TranscriptService::wordCount($questionText) < 5
      || TranscriptService::wordCount($questionText) > 75) {
      $rejectionCounts['format']++;
      continue;
     }
     $excluded[] = $questionText;
     if (! $alignment->isRoleRelevant($questionText, $position, (string) $session->job_description)) {
      $rejectionCounts['role']++;
      continue;
     }
     if ($checkEnglishQuestionType && $group['type'] !== null && ! $this->questionMatchesSelectedType($questionText, $group['type'])) {
      $rejectionCounts['type']++;
      continue;
     }
     $seen[$normalized] = true;
     $group['questions'][] = [
      'text' => $questionText,
      'provider' => $provider,
      'type' => $group['type'],
     ];
     if (count($group['questions']) >= $group['needed']) {
      break;
     }
    }
   }
  }
  unset($group);

  if ($personalized) {
   $bankQuestionCount = $this->seedPreparedQuestionsFromBank(
    $session, $position, $selectedTypes, $languageConfig, $checkEnglishQuestionType,
    $groups, $seen, $excluded
   );
  }

  $preparedCount = array_sum(array_map(fn (array $group): int => count($group['questions']), $groups));
  if ($preparedCount !== $count) {
   if (! $personalized) {
    $this->cacheIncompletePreparedQuestions($session, $groups, $languageConfig);
   }
   Log::warning('AI interview question set was incomplete after provider generation.', [
    'target_position' => $position,
    'question_types' => $selectedTypes,
    'requested_count' => $count,
    'prepared_count' => $preparedCount,
    'bank_question_count' => $bankQuestionCount,
    'selected_provider' => $requestedProvider,
    'configured_provider_available' => $configuredProviderAvailable,
    'generation_calls' => $generationCallCount,
    'provider_returned_count' => $providerReturnedCount,
    'attempted_providers' => $attemptedProviders,
    'rejected_candidates' => $rejectionCounts,
   ]);

   return [];
  }

  return $this->orderedPreparedInterviewQuestions($plan, $groups);
 }

 private function seedPreparedQuestionsFromBank(
  InterviewSession $session,
  string $position,
  array $selectedTypes,
  array $languageConfig,
  bool $checkEnglishQuestionType,
  array &$groups,
  array &$seen,
  array &$excluded
 ): int {
  $bankQuestions = Question::query()
   ->whereNull('interview_session_id')
   ->where('category_id', $session->category_id)
   ->where('position_key', $this->questionBankPositionKey($position))
   ->where('language_code', $this->questionBankLanguageCode($languageConfig))
   ->where('reuse_context_key', $this->questionBankContextKey($session, true))
   ->where('source_type', 'ai_generated')
   ->where('source_name', 'AI-generated interview question')
   ->where('status', 'active')
   ->where('is_reusable', true)
   ->whereNotNull('ai_provider')
   ->orderBy('id')
   ->get();

  $alignment = app(InterviewQuestionAlignmentService::class);
  $bankQuestionCount = 0;
  foreach ($bankQuestions as $bankQuestion) {
   $questionText = trim((string) $bankQuestion->question_text);
   $normalized = $this->normalizedQuestionText($questionText);
   $type = (string) $bankQuestion->type;
   $key = $selectedTypes === [] ? 'Mixed' : $type;
   if ($normalized === '' || isset($seen[$normalized]) || ! isset($groups[$key])
    || count($groups[$key]['questions']) >= $groups[$key]['needed']
    || ! AIService::providerIsSupported((string) $bankQuestion->ai_provider)
    || Str::lower(trim((string) $bankQuestion->difficulty)) !== Str::lower(trim((string) $session->difficulty))
    || Str::lower(trim((string) $bankQuestion->industry)) !== Str::lower(trim((string) $session->job_category))
    || Str::lower(trim((string) $bankQuestion->seniority)) !== Str::lower(trim((string) $session->question_seniority))
    || substr_count($questionText, '?') !== 1
    || TranscriptService::wordCount($questionText) < 5
    || TranscriptService::wordCount($questionText) > 75
    || ! $alignment->isRoleRelevant($questionText, $position, (string) $session->job_description)
    || ($selectedTypes !== [] && $checkEnglishQuestionType && ! $this->questionMatchesSelectedType($questionText, $type))) {
    continue;
   }

   $seen[$normalized] = true;
   $excluded[] = $questionText;
   $groups[$key]['questions'][] = [
    'text' => $questionText,
    'provider' => (string) $bankQuestion->ai_provider,
    'type' => $selectedTypes === [] ? $type : $groups[$key]['type'],
    'bank_question_id' => $bankQuestion->id,
    'expected_guide' => $bankQuestion->expected_guide,
    'mapped_skills' => $bankQuestion->mapped_skills,
    'exemplar_answer' => $bankQuestion->exemplar_answer,
   ];
   $bankQuestionCount++;
  }

  return $bankQuestionCount;
 }

 private function cacheIncompletePreparedQuestions(InterviewSession $session, array $groups, array $languageConfig): void
 {
  foreach ($groups as $group) {
   foreach ($group['questions'] as $preparedQuestion) {
    if (isset($preparedQuestion['bank_question_id'])) {
     continue;
    }
    $questionText = (string) $preparedQuestion['text'];
    $questionType = $preparedQuestion['type'] ?? $this->questionTypeForIndex($questionText, [], 0);
    $coaching = $this->defaultQuestionCoachingMetadata($questionType);
    $source = $this->aiGeneratedQuestionSourceMetadata($preparedQuestion['provider']);
    try {
     $this->saveGeneratedQuestionToAdminBank([
      'category_id' => $session->category_id,
      'question_text' => $questionText,
      'difficulty' => $session->difficulty,
      'type' => $questionType,
      'status' => 'active',
      'expected_guide' => $coaching['expected_guide'],
      'mapped_skills' => $coaching['mapped_skills'],
      'industry' => $session->job_category,
      'seniority' => $session->question_seniority,
      'source_name' => $source['source_name'],
      'source_url' => $source['source_url'],
      'source_type' => $source['source_type'],
      'ai_provider' => $source['ai_provider'],
      'target_position' => trim((string) $session->target_position),
      'position_key' => $this->questionBankPositionKey($session->target_position),
      'language_code' => $this->questionBankLanguageCode($languageConfig),
      'reuse_context_key' => $this->questionBankContextKey($session, true),
      'is_reusable' => true,
     ]);
    } catch (\Throwable $error) {
     Log::warning('Validated partial interview question could not be saved to the Question Bank.', [
      'error_type' => $error::class,
     ]);
    }
   }
  }
 }

 /** @return array<int, array<string, mixed>> */
 private function orderedPreparedInterviewQuestions(array $plan, array $groups): array
 {
  $ordered = [];
  foreach ($plan as $key) {
   $ordered[] = array_shift($groups[$key]['questions']);
  }

  return $ordered;
 }

 private function questionBankPositionKey(?string $position): string
 {
  return Str::lower(trim(preg_replace('/\s+/u', ' ', (string) $position) ?? (string) $position));
 }

 private function questionBankLanguageCode(?array $languageConfig = null): string
 {
  $languageConfig ??= $this->currentLanguageConfig();

  return Str::lower(trim((string) ($languageConfig['code'] ?? 'en')));
 }

 private function questionBankContextKey(InterviewSession $session, bool $genericContext = false): string
 {
  return hash('sha256', (string) json_encode([
   'focus' => Str::lower(trim((string) $session->interview_focus)),
   'assistance' => Str::lower(trim((string) $session->ai_assistance_level)),
   'simplified' => (bool) data_get($session->accommodation_profile, 'simplified_questions', false),
   'personalized' => ! $genericContext && ! $this->questionBankSourceIsReusable($session),
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
 }

 private function questionBankSourceIsReusable(InterviewSession $session): bool
 {
  return trim((string) $session->resume_text) === ''
   && trim((string) $session->job_description) === '';
 }

 private function preloadInitialInterviewQuestion(InterviewSession $session, Category $category, string $requestedProvider = ''): void
 {
 if ((int) ($session->num_questions?? 1) < 1 || $this->hasNonOpeningQuestion($session)) {
 return;
 }

 $selectedTypes = $this->decodeQuestionTypes($session->question_types);
 if ($requestedProvider!== '' && $requestedProvider!== 'local' && AIService::providerIsSupported($requestedProvider)) {
 return;
 }
 if (empty($selectedTypes) && $this->rankedQuestionProviderAvailable()) {
 return;
 }
 if ($this->shouldDeferInitialQuestionPreload($session, $selectedTypes)) {
 return;
 }

 $selectionTypes = ! empty($selectedTypes)? $selectedTypes: ['Behavioral', 'Situational', 'Technical'];
 $initialType = $selectionTypes[0];
 $position = trim((string) $session->target_position)?: 'this role';
 $difficulty = (string) ($session->difficulty?: 'medium');
 $existingQuestionTexts = Question::where('interview_session_id', $session->id)
 ->pluck('question_text')
 ->all();
 $records = [];
 $dataset = $this->datasetForSession($session);

 if ($dataset) {
 $record = $this->firstLocalSourceQuestionRecord(
 $dataset,
 [$initialType],
 $difficulty,
 $position,
 $existingQuestionTexts,
 (string) ($session->job_description?? ''),
 (string) ($session->job_category?? ''),
 (string) ($session->question_seniority?? 'all')
 );
 if ($record) {
 $records[] = $record;
 }
 }

 if (empty($records)) {
 $records = $this->fallbackQuestionRecordsForSession($session, [$initialType], 1);
 }

 if (empty($records) && $dataset) {
 $datasetFallback = QuestionDatasetProvider::fallbackQuestion($dataset, $category, $position, $difficulty);
 if ($this->canonicalQuestionType($datasetFallback['type']?? null) === $initialType
 && app(InterviewQuestionAlignmentService::class)->isRoleRelevant(
 (string) ($datasetFallback['question_text']?? ''),
 $position,
 (string) ($session->job_description?? '')
 )) {
 $records[] = $datasetFallback;
 }
 }

 if (empty($records)) {
 $questionType = $initialType;
 $records[] = [
 'question_text' => $this->defaultInitialPracticeQuestionText($position, $questionType),
 'type' => $questionType,
 'source_name' => 'SpeakReady local fallback',
 'source_url' => null,
 'source_type' => 'local_question_fallback',
 ];
 }

 $record = $records[0]?? [];
 $questionText = $this->uniqueQuestionTextForSession(
 $session,
 (string) ($record['question_text']?? $this->defaultInitialPracticeQuestionText($position, $selectionTypes[0]?? 'Behavioral')),
 $existingQuestionTexts,
 $initialType
 );
 if (! $this->questionMatchesSelectedType($questionText, $initialType)) {
 $questionText = $this->defaultInitialPracticeQuestionText($position, $initialType);
 $record = [
 'type' => $initialType,
 'source_name' => 'SpeakReady local fallback',
 'source_type' => 'local_question_fallback',
 ];
 }

 $this->createInterviewQuestion(
 $session,
 $category,
 $questionText,
 $difficulty,
 $selectionTypes,
 1,
 [
 'question_type' => $record['type']?? $selectionTypes[0]?? 'Behavioral',
 'expected_guide' => $record['expected_guide']?? null,
 'mapped_skills' => $record['mapped_skills']?? [],
 'source_name' => $record['source_name']?? null,
 'source_url' => $record['source_url']?? null,
 'source_type' => $record['source_type']?? null,
 'ai_provider' => $record['ai_provider']?? null,
 ]
 );
 }

 private function firstLocalSourceQuestionRecord(array $dataset, array $selectedTypes, string $difficulty, string $position, array $existingQuestionTexts, string $jobDescription = '', ?string $industry = null, ?string $seniority = null):?array
 {
 $metadata = QuestionDatasetProvider::sourceMetadata($dataset);
 $difficulty = ucfirst(strtolower(trim($difficulty)))?: 'Medium';
 $selectedTypes = array_values(array_unique(array_filter(array_map(
 fn ($type):?string => $this->canonicalQuestionType($type),
 $selectedTypes
 ))));
 $existingKeys = collect($existingQuestionTexts)
 ->map(fn ($text) => $this->normalizedQuestionText((string) $text))
 ->filter()
 ->flip()
 ->all();
 $passes = [
 ['difficulty' => true],
 ['difficulty' => false],
 ];
 $hasCatalogFilter = trim((string) $industry) !== '' || ! in_array(strtolower(trim((string) $seniority)), ['', 'all'], true);
 $questionPool = $hasCatalogFilter
 ? QuestionDatasetProvider::filterQuestions((array) ($dataset['questions']?? []), $industry, $seniority)
 : (array) ($dataset['questions']?? []);

 foreach ($passes as $pass) {
 foreach ($questionPool as $question) {
 if (! is_array($question)) {
 continue;
 }

 $questionText = trim((string) ($question['question_text']?? ''));
 $questionKey = $this->normalizedQuestionText($questionText);
 if ($questionText === '' || $questionKey === '' || isset($existingKeys[$questionKey])) {
 continue;
 }

 $questionType = $this->canonicalQuestionType($question['type']?? null);
 if ($questionType === null) {
 continue;
 }
 $questionDifficulty = ucfirst(strtolower(trim((string) ($question['difficulty']?? $difficulty))))?: $difficulty;
 if (! empty($selectedTypes) && ! in_array($questionType, $selectedTypes, true)) {
 continue;
 }
 if ($pass['difficulty'] && $questionDifficulty!== $difficulty) {
 continue;
 }

 if (! app(InterviewQuestionAlignmentService::class)->isRoleRelevant($questionText, $position, $jobDescription)) {
 continue;
 }

 $alignedQuestionText = $this->roleAlignedQuestionText($questionText, $position);
 if (! $this->questionMatchesSelectedType($alignedQuestionText, $questionType)) {
 continue;
 }

 return array_merge($metadata, [
 'question_text' => $alignedQuestionText,
 'type' => $questionType,
 'difficulty' => $questionDifficulty,
 'expected_guide' => trim((string) ($question['expected_guide']?? '')),
 'industry' => $question['industry']?? null,
 'seniority' => $question['seniority']?? null,
 'exemplar_answer' => trim((string) ($question['exemplar_answer']?? '')),
 'mapped_skills' => array_values(array_filter((array) ($question['mapped_skills']?? ($dataset['default_skills']?? [])))),
 'source_name' => $question['source_name']?? $metadata['source_name']?? null,
 'source_url' => $question['source_url']?? $metadata['source_url']?? null,
 'source_type' => $question['source_type']?? $metadata['source_type']?? 'dataset',
 ]);
 }
 }

 if ($hasCatalogFilter) {
 return $this->firstLocalSourceQuestionRecord($dataset, $selectedTypes, $difficulty, $position, $existingQuestionTexts, $jobDescription);
 }

 return null;
 }

 private function rankedQuestionProviderAvailable(): bool
 {
 try {
 return filled(app(AiProviderEvaluationService::class)->bestProviderKeyForInterviewTask('question_generation'));
 } catch (\Throwable $error) {
 Log::debug('Question provider ranking was unavailable during interview start preloading.', [
 'error_type' => $error::class,
 ]);

 return false;
 }
 }

 private function shouldDeferInitialQuestionPreload(InterviewSession $session, array $selectedTypes): bool
 {
 if (empty($selectedTypes) || (! filled($session->resume_text) && ! filled($session->job_description))) {
 return false;
 }

 $indexPath = trim((string) config('services.question_recommender.index_path', ''));
 if ($indexPath === '') {
 return false;
 }

 return is_file($indexPath) || is_file(base_path($indexPath));
 }

 private function defaultInitialPracticeQuestionText(string $position, string $questionType): string
 {
 $roleQuestion = app(InterviewQuestionAlignmentService::class)->fallbackQuestion($position, $questionType, '');
 if ($roleQuestion !== null) {
 return $roleQuestion;
 }

 return match (strtolower(trim($questionType))) {
 'technical' => "For the {$position} role, walk me through how you would diagnose and solve a realistic work problem.",
 'situational' => "For the {$position} role, what would you do first if priorities changed suddenly during an important task?",
 'personal' => "What experience or strength makes you a good fit for the {$position} role?",
 default => "Tell me about a specific experience that shows you can succeed in the {$position} role.",
 };
 }

 private function orderedQuestionsForSession(InterviewSession $session)
 {
 return Question::where('interview_session_id', $session->id)
 ->orderBy('id')
 ->get();
 }

 private function hasPreparedInterviewQuestionSet(InterviewSession $session): bool
 {
  return $this->isPreparedInterviewQuestionSequence($this->orderedQuestionsForSession($session), $session);
 }

 private function canSubmitPreparedInterviewQuestion(InterviewSession $session, Question $question): bool
 {
  $index = $this->questionIndexInSequence($this->orderedQuestionsForSession($session), $question);
  if ($index === null) {
   return false;
  }

  $answeredCount = InterviewAnswer::where('interview_session_id', $session->id)
   ->whereNull('retry_of_answer_id')
   ->count();

  return $index <= $answeredCount
   && $index <= (int) ($session->current_question_index ?? 0);
 }

 private function isPreparedInterviewQuestionSequence($questions, InterviewSession $session): bool
 {
  $count = max(1, min(30, (int) ($session->num_questions ?? 1)));

  return $questions->count() === $count + 1
   && $questions->first()?->source_type === 'real_interview_opening'
   && $questions->skip(1)->every(fn (Question $question): bool => $question->source_type === 'ai_generated');
 }

 private function questionIndexInSequence($questionSequence, Question $question):?int
 {
 $index = $questionSequence->values()->search(fn (Question $item) => (int) $item->id === (int) $question->id);

 return $index === false? null: (int) $index;
 }

 private function targetQuestionCountForSession(InterviewSession $session): int
 {
  // Existing interviews may have been started before the 10-question setup cap.
 $count = max(1, min(30, (int) ($session->num_questions?? 1)));
 $hasOpeningQuestion = Question::where('interview_session_id', $session->id)
 ->where('source_type', 'real_interview_opening')
 ->exists();

 return $hasOpeningQuestion? $count + 1: $count;
 }

 private function selectedQuestionTypeForIndex(InterviewSession $session, int $questionIndex):?string
 {
 $selectedTypes = $this->decodeQuestionTypes($session->question_types);
 if ($selectedTypes === []) {
 return null;
 }

 $hasOpeningQuestion = Question::where('interview_session_id', $session->id)
 ->where('source_type', 'real_interview_opening')
 ->exists();
 $scoredIndex = max(0, $questionIndex - ($hasOpeningQuestion? 1: 0));

 return $selectedTypes[$scoredIndex % count($selectedTypes)];
 }

 private function hasNonOpeningQuestion(InterviewSession $session): bool
 {
 return Question::where('interview_session_id', $session->id)
 ->where(function ($query) {
 $query->whereNull('source_type')
 ->orWhere('source_type', '!=', 'real_interview_opening');
 })
 ->exists();
 }

 private function nextQuestionInSequence($questionSequence, int $currentQuestionIndex, int $targetQuestionCount):?Question
 {
 $nextQuestionIndex = $currentQuestionIndex + 1;
 if ($nextQuestionIndex >= $targetQuestionCount) {
 return null;
 }

 return $questionSequence->values()->get($nextQuestionIndex);
 }

 private function nextQuestionResponse(Question $question)
 {
 return response()->json([
 'success' => true,
 'next_question_id' => $question->id,
 'next_question_text' => $question->question_text,
 'source_type' => $question->source_type,
 'ai_provider' => $question->ai_provider,
 ]);
 }

 private function tryAdaptivePreparedInterviewQuestion(
  InterviewSession $session,
  Question $preparedNextQuestion,
  string $answerText,
  $questionSequence,
  int $currentQuestionIndex,
  int $targetQuestionCount
 ): ?Question {
  if ($this->unavailableInterviewAnswerText($answerText)) {
   return null;
  }

  $provider = $this->bestEvaluatedInterviewProvider(
   'question_generation',
   session('active_interview_provider', AIService::defaultProviderKey())
  );
  if ($provider === 'local' || ! AIService::providerIsSupported($provider)) {
   $provider = AIService::defaultProviderKey();
  }
  if (! AIService::providerIsConfigured($provider)) {
   return null;
  }

  $history = InterviewAnswer::with('question')
   ->where('interview_session_id', $session->id)
   ->whereNull('retry_of_answer_id')
   ->orderBy('created_at')
   ->orderBy('id')
   ->get()
   ->map(fn (InterviewAnswer $answer): array => [
    'question' => (string) ($answer->question->question_text ?? ''),
    'answer' => $this->answerTextForFeedback($answer),
   ])->all();
  $requiredQuestionType = $this->selectedQuestionTypeForIndex($session, $currentQuestionIndex + 1);
  $excludedQuestionTexts = $questionSequence->pluck('question_text')
   ->map(fn ($text): string => $this->normalizedQuestionText((string) $text))->all();
  $usedProvider = null;

  try {
   $candidate = AIService::generateChatReply(
    $session,
    $history,
    $answerText,
    $provider,
    $currentQuestionIndex >= $targetQuestionCount - 2,
    $this->currentLanguageConfig(),
    [],
    null,
    $requiredQuestionType,
    function (string $reply) use ($session, $answerText, $history, $requiredQuestionType, $excludedQuestionTexts): bool|string {
     $rejectionGate = null;
     if (! $this->isReliableInterviewFollowUpText($reply, $session, $answerText, $history, false, true, $rejectionGate)) {
      return $rejectionGate ?? 'reliability';
     }
     if ($requiredQuestionType !== null && ! $this->questionMatchesSelectedType($reply, $requiredQuestionType)) {
      return 'question_type';
     }
     if (in_array($this->normalizedQuestionText($reply), $excludedQuestionTexts, true)) {
      return 'duplicate';
     }

     return true;
    },
    $usedProvider,
    45
   );
  } catch (\Throwable $error) {
   Log::warning('Prepared interview adaptive question was unavailable; using its saved role question.', [
    'session_id' => $session->id,
    'question_id' => $preparedNextQuestion->id,
    'error_type' => $error::class,
   ]);

   return null;
  }

  $questionText = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $candidate)) ?? '');
  $usedProvider = AIService::normalizeProviderKey($usedProvider);
  if ($questionText === '' || ! AIService::providerIsConfigured($usedProvider)) {
   return null;
  }

  try {
   $adaptiveQuestion = DB::transaction(function () use ($session, $preparedNextQuestion, $questionText, $usedProvider): ?Question {
    $lockedSession = InterviewSession::whereKey($session->id)
     ->where('user_id', Auth::id())
     ->where('status', 'in_progress')
     ->lockForUpdate()
     ->first();
    if (! $lockedSession) {
     return null;
    }
    $nextQuestion = Question::whereKey($preparedNextQuestion->id)
     ->where('interview_session_id', $session->id)
     ->lockForUpdate()
     ->first();
    if (! $nextQuestion
     || $nextQuestion->source_type !== 'ai_generated'
     || $nextQuestion->question_text !== $preparedNextQuestion->question_text
     || InterviewAnswer::where('interview_session_id', $session->id)
      ->where('question_id', $preparedNextQuestion->id)
      ->whereNull('retry_of_answer_id')
      ->exists()) {
     return null;
    }

    $nextQuestion->forceFill([
     'question_text' => $questionText,
     'source_name' => 'AI-generated answer-based interview question',
     'source_type' => 'ai_generated',
     'ai_provider' => $this->evidenceProviderKey($usedProvider),
     'is_reusable' => false,
    ])->save();
    $this->saveGeneratedQuestionToAdminBank($nextQuestion->only([
     'category_id', 'question_text', 'difficulty', 'type', 'status',
     'expected_guide', 'industry', 'seniority', 'exemplar_answer',
     'mapped_skills', 'source_name', 'source_url', 'source_type', 'ai_provider',
     'target_position', 'position_key', 'language_code', 'reuse_context_key',
     'is_reusable',
    ]));

    return $nextQuestion;
   }, 3);
  } catch (\Throwable $error) {
   Log::warning('Prepared interview adaptive question could not be saved; using its saved role question.', [
    'session_id' => $session->id,
    'question_id' => $preparedNextQuestion->id,
    'error_type' => $error::class,
   ]);

   return null;
  }

  if ($adaptiveQuestion) {
   session(['active_interview_provider' => $usedProvider]);
  }

  return $adaptiveQuestion;
 }

 private function deleteUnansweredFutureQuestions(InterviewSession $session, Question $currentQuestion): void
 {
 $answeredQuestionIds = InterviewAnswer::where('interview_session_id', $session->id)
 ->whereNull('retry_of_answer_id')
 ->pluck('question_id')
 ->filter()
 ->map(fn ($id) => (int) $id)
 ->all();

 Question::where('interview_session_id', $session->id)
 ->where('id', '!=', $currentQuestion->id)
 ->whereNotIn('id', $answeredQuestionIds)
 ->delete();
 }

 private function uniqueQuestionTextForSession(InterviewSession $session, string $questionText, array $existingQuestionTexts,?string $requiredQuestionType = null, string $latestAnswer = ''): string
 {
 $normalizedExisting = collect($existingQuestionTexts)
 ->map(fn ($text) => $this->normalizedQuestionText((string) $text))
 ->filter()
 ->all();

 if (! in_array($this->normalizedQuestionText($questionText), $normalizedExisting, true)) {
 return $questionText;
 }

 $targetPosition = trim((string) $session->target_position)?: 'the role';
 $alignment = app(InterviewQuestionAlignmentService::class);
 $roleAlternative = $alignment->fallbackQuestion($targetPosition, $requiredQuestionType, $latestAnswer);
 if ($roleAlternative !== null) {
 foreach ([$roleAlternative, $alignment->fallbackQuestion($targetPosition, $requiredQuestionType, '')] as $alternative) {
 if ($alternative !== null && ! in_array($this->normalizedQuestionText($alternative), $normalizedExisting, true)) {
 return $alternative;
 }
 }

 $maritimeAlternatives = match ($requiredQuestionType) {
 'Behavioral' => ["Tell me about another time you followed a safety procedure during deck work on a vessel. What did you do?"],
 'Situational' => ["If you noticed a new hazard during deck work on a vessel, how would you alert the crew?"],
 'Technical' => ["What procedure would you use to check deck equipment before a vessel departs?"],
 'Personal' => ["Which strength helps you communicate clearly with a vessel's deck crew?"],
 default => ["What past experience best shows your attention to safety during deck work on a vessel?"],
 };
 foreach ($maritimeAlternatives as $alternative) {
 if (! in_array($this->normalizedQuestionText($alternative), $normalizedExisting, true)) {
 return $alternative;
 }
 }

 // An exhausted local pool may repeat a maritime question, but it must not
 // switch to an unrelated generic template.
 return $roleAlternative;
 }

 $alternatives = match ($requiredQuestionType) {
 'Behavioral' => [
 "Can you describe a different time you solved a work problem relevant to the {$targetPosition} role?",
 "Tell me about another specific experience that shows your judgment in the {$targetPosition} role?",
 ],
 'Situational' => [
 "If a different priority changed suddenly in the {$targetPosition} role, what would you do first?",
 "Suppose a stakeholder disagreed with your approach in the {$targetPosition} role; how would you respond?",
 ],
 'Technical' => [
 "What tools and technical steps would you use to diagnose another problem in the {$targetPosition} role?",
 "How would you test and verify a different solution in the {$targetPosition} role?",
 ],
 'Personal' => [
 "Which other strength would you bring to the {$targetPosition} role?",
 "What career goal would the {$targetPosition} role help you pursue?",
 ],
 default => [
 "Thinking about a different example for the {$targetPosition} role, what result or lesson would you want the interviewer to remember?",
 "For the {$targetPosition} role, what is another specific situation that shows your judgment, ownership, and impact?",
 "What remaining evidence best shows that you can succeed in the {$targetPosition} role?",
 ],
 };

 foreach ($alternatives as $alternative) {
 if (! in_array($this->normalizedQuestionText($alternative), $normalizedExisting, true)) {
 return $alternative;
 }
 }

 return $alternatives[0];
 }

 private function normalizedQuestionText(string $questionText): string
 {
 return trim(preg_replace('/[^\pL\pN]+/u', ' ', Str::lower($questionText))?? '');
 }

 private function fallbackQuestionRecordsForSession(InterviewSession $session, array $selectedQuestionTypes, int $limit): array
 {
 $query = Question::where('category_id', $session->category_id)
 ->whereNull('interview_session_id')
 ->where('status', 'active')
 ->where('difficulty', $session->difficulty)
 ->when(filled($session->job_category), fn ($query) => $query->where('industry', $session->job_category))
 ->when(! in_array((string) $session->question_seniority, ['', 'all'], true), fn ($query) => $query->whereIn('seniority', [$session->question_seniority, 'all']))
 ->when(! empty($selectedQuestionTypes), fn ($query) => $query->whereIn('type', $selectedQuestionTypes));

 $alignment = app(InterviewQuestionAlignmentService::class);
 $roleRelevant = fn (Question $question): bool => $alignment->isRoleRelevant(
 (string) $question->question_text,
 (string) $session->target_position,
 (string) ($session->job_description?? '')
 );
 $questions = $query->inRandomOrder()->limit(max(20, $limit))->get()->filter($roleRelevant);

 if ($questions->isEmpty()) {
 $questions = Question::where('category_id', $session->category_id)
 ->whereNull('interview_session_id')
 ->where('status', 'active')
 ->when(! empty($selectedQuestionTypes), fn ($query) => $query->whereIn('type', $selectedQuestionTypes))
 ->inRandomOrder()
 ->limit(max(20, $limit))
 ->get()
 ->filter($roleRelevant);
 }

 $questions = $questions->take($limit);

 $records = $questions->map(fn (Question $question): array => [
 'question_text' => $question->question_text,
 'type' => $question->type,
 'expected_guide' => $question->expected_guide,
 'industry' => $question->industry,
 'seniority' => $question->seniority,
 'exemplar_answer' => $question->exemplar_answer,
 'mapped_skills' => $question->mapped_skills?? [],
 'source_name' => $question->source_name,
 'source_url' => $question->source_url,
 'source_type' => $question->source_type,
 ])->values()->all();
 $alignedTexts = $this->roleAlignedQuestionTexts(array_column($records, 'question_text'), (string) $session->target_position);

 return array_map(function (array $record, int $index) use ($alignedTexts): array {
 $record['question_text'] = $alignedTexts[$index]?? $record['question_text'];

 return $record;
 }, $records, array_keys($records));
 }

 private function defaultQuestionCoachingMetadata(string $questionType): array
 {
 return match (strtolower(trim($questionType))) {
 'behavioral' => [
 'expected_guide' => 'Use STAR: concise situation and task, your specific action and reasoning, then a true result, effect, or lesson.',
 'mapped_skills' => ['STAR Method', 'Ownership', 'Evidence'],
 ],
 'situational' => [
 'expected_guide' => 'Clarify the goal and constraints, give ordered steps, explain key tradeoffs, and state how you would verify the outcome.',
 'mapped_skills' => ['Judgment', 'Prioritization', 'Verification'],
 ],
 'technical' => [
 'expected_guide' => 'Answer directly, explain the reasoning or diagnostic sequence, mention a relevant constraint or tradeoff, and state how you would verify the result.',
 'mapped_skills' => ['Technical Reasoning', 'Tradeoffs', 'Verification'],
 ],
 default => [
 'expected_guide' => 'Answer the exact question directly, support the main claim with true detail, and connect the response to the interview goal.',
 'mapped_skills' => ['Communication', 'Relevance', 'Evidence'],
 ],
 };
 }

 private function interviewFocus(?string $focus): string
 {
 $focus = trim((string) ($focus?: 'Job Interview'));
 $context = Str::contains(Str::lower($focus), ['philipp', 'filipino'])? $focus: "interview - {$focus}";

 return Str::limit($context, 120, '');
 }

 private function interviewFocusForCategory(Category $category, ?string $submittedFocus): string
 {
 return InterviewScope::focus($category->title);
 }

 private function datasetForSession(InterviewSession $session):?array
 {
 $focus = Str::lower((string) $session->interview_focus);
 $key = match (true) {
 Str::contains($focus, ['bpo', 'customer support', 'contact center']) => 'ph_bpo_communication',
 default => null,
 };

 return QuestionDatasetProvider::find($key)?? ($session->category? QuestionDatasetProvider::forCategory($session->category): null);
 }

 private function isSupportedInterviewCategory(Category $category): bool
 {
 return InterviewScope::isSupportedCoreCategory($category);
 }

 private function interviewScenarioKind(Category $category): string
 {
 return 'job';
 }

 private function resolveInterviewCategory($categoryId = null):?Category
 {
 $activeCoreCategories = Category::where('status', 'active')->where('type', 'core');
 $category =! empty($categoryId)
 ? Category::where('status', 'active')->where('type', 'core')->find($categoryId)
 : (clone $activeCoreCategories)->where('title', 'Job Interview')->first();
 $category??= (clone $activeCoreCategories)
 ->get()
 ->first(fn (Category $candidate) => $this->isSupportedInterviewCategory($candidate));

 if (! $category ||! $this->isSupportedInterviewCategory($category)) {
 return null;
 }

 return $category;
 }

 private function scenarioTargetMismatchMessage(Category $category, string $position):?string
 {
 $scenarioKind = $this->interviewScenarioKind($category);
 $vagueRecommendation = $this->vagueTargetRecommendation($position);

 if ($vagueRecommendation!== null) {
 return $this->vagueTargetRecommendationMessage($vagueRecommendation, $position, $scenarioKind);
 }

 $targetKind = $this->targetScenarioKind($position);

 if ($scenarioKind === 'job' && $targetKind!== 'job' && ! $this->isSpecificCustomJobTitle($position)) {
 return 'Job Interview accepts specific job titles only. Enter a role such as '.QuestionDatasetProvider::targetPositionExamples().', or type another job title.';
 }

 return null;
 }

 private function isSpecificCustomJobTitle(string $position): bool
 {
  $normalized = $this->normalizeScenarioTargetText($position);
  if ($normalized === '' || preg_match('/\b(bs|ba|bsc|bachelor|college|course|degree|program|school|study|studies|practice|improvement|better|skills?|communication|confidence|leadership|learning)\b/', $normalized)) {
   return false;
  }

  $words = preg_split('/\s+/', $normalized)?: [];

  return count($words) >= 1 && count($words) <= 8 && strlen($normalized) >= 5;
 }

 private function vagueTargetRecommendation(string $position):?array
 {
 $target = $this->normalizeScenarioTargetText($position);

 if ($target === '') {
 return null;
 }

 $recommendations = [
 [
 'kind' => 'job',
 'terms' => ['clean', 'cleaning'],
 'topic' => 'cleaning work',
 'examples' => 'Cleaner, Janitor, Housekeeping Attendant, or Janitorial Services',
 ],
 ];

 foreach ($recommendations as $recommendation) {
 if (in_array($target, $recommendation['terms'], true)) {
 return $recommendation;
 }
 }

 return null;
 }

 private function vagueTargetRecommendationMessage(array $recommendation, string $position, string $scenarioKind): string
 {
 $target = Str::headline($this->normalizeScenarioTargetText($position))?: 'This target';

 return "{$target} is too broad for a target position. Recommendation: use a specific job target such as {$recommendation['examples']}, then proceed with Job Interview.";
 }

 private function targetScenarioKind(string $position):?string
 {
 $target = $this->normalizeScenarioTargetText($position);

 if ($target === '') {
 return null;
 }

 $jobIndicators = [
 'accountant',
 'admin',
 'administrator',
 'agent',
 'aide',
 'agricultural',
 'agriculture',
 'analyst',
 'architect',
 'associate',
 'assistant',
 'attendant',
 'auditor',
 'banker',
 'barista',
 'bookkeeper',
 'caregiver',
 'carpenter',
 'call center',
 'cashier',
 'chef',
 'civil engineer',
 'clerk',
 'cleaner',
 'cleaning',
 'consultant',
 'coordinator',
 'cook',
 'crew',
 'custodian',
 'dentist',
 'data encoder',
 'data entry',
 'designer',
 'developer',
 'director',
 'doctor',
 'driver',
 'editor',
 'electrician',
 'employee',
 'engineer',
 'executive',
 'finance',
 'fisheries',
 'fishery',
 'front desk',
 'guard',
 'facilities',
 'healthcare worker',
 'hospitality',
 'hr',
 'housekeeper',
 'housekeeping',
 'instructor',
 'intern',
 'janitor',
 'janitorial',
 'janitorial services',
 'job',
 'lawyer',
 'lead',
 'local government',
 'lgu',
 'manager',
 'marketer',
 'marketing',
 'maintenance',
 'mechanic',
 'medical technologist',
 'midwife',
 'nurse',
 'officer',
 'operator',
 'paralegal',
 'pharmacist',
 'physician',
 'pilot',
 'plumber',
 'principal',
 'professor',
 'programmer',
 'qa',
 'quality assurance',
 'receptionist',
 'recruiter',
 'representative',
 'researcher',
 'sales',
 'scientist',
 'secretary',
 'seo',
 'server',
 'specialist',
 'staff',
 'supervisor',
 'support',
 'teacher',
 'technician',
 'therapist',
 'tourism',
 'trainee',
 'tutor',
 'veterinarian',
 'waiter',
 'worker',
 'writer',
 ];
 return $this->containsScenarioTargetPhrase($target, $jobIndicators)? 'job': null;
 }

 private function containsScenarioTargetPhrase(string $normalizedText, array $phrases): bool
 {
 $haystack = " {$normalizedText} ";

 foreach ($phrases as $phrase) {
 $needle = $this->normalizeScenarioTargetText((string) $phrase);

 if ($needle!== '' && str_contains($haystack, " {$needle} ")) {
 return true;
 }
 }

 return false;
 }

 private function normalizeScenarioTargetText(string $value): string
 {
 $normalized = preg_replace('/[^a-z0-9]+/', ' ', Str::lower($value))?? '';

 return trim(preg_replace('/\s+/', ' ', $normalized)?? '');
 }

 private function builtInFallbackQuestionTexts(InterviewSession $session, array $selectedQuestionTypes, int $limit): array
 {
 $position = trim((string) ($session->target_position?: 'this role'));
 $focus = trim((string) ($session->interview_focus?: 'Job Interview'));
 $limit = max(1, min(30, $limit));

 $templates = [
 'Behavioral' => [
 "Tell me about a school, internship, freelance, or work project that best shows your readiness for a {$position} role in your target context.",
 "Describe a time you received difficult feedback that could affect your performance as {$position}, and how you used it to improve.",
 "Tell me about a time you worked with a Filipino teammate, customer, or stakeholder who had a different point of view, and why that matters for a {$position} role.",
 "Describe a situation where you took ownership of a task relevant to {$position} even though it was not fully explained to you.",
 "Tell me about a mistake you made at work, school, or training and what changed in how you would perform as {$position}.",
 ],
 'Situational' => [
 "If you joined as {$position} in a workplace and found unclear priorities in your first week, how would you respond?",
 "Imagine a {$position} deadline is at risk because requirements changed late. What would you tell your lead or client first?",
 'How would you handle a local HR recruiter asking about salary expectations, availability, or work setup?',
 "If an interviewer asked you, as {$position}, to explain a complex decision to a non-technical audience, how would you structure it?",
 "What would you do if you noticed a quality issue in your {$position} work shortly before delivery to a customer or stakeholder?",
 ],
 'Technical' => [
 "Walk me through the technical strengths that make you a fit for a {$position} role in the target market.",
 "Describe a technical problem you solved that is relevant to {$position}, including the tradeoffs behind your approach.",
 "As {$position}, how do you validate that your work is reliable before handing it off to a teammate, client, or supervisor?",
 "Tell me about a tool, framework, or process you would use as {$position} to improve outcomes in {$focus}.",
 "How would you debug an issue as {$position} when the root cause is not obvious and the team needs an update quickly?",
 ],
 'Personal' => [
 "Why are you interested in a {$position} role in your target context right now?",
 "What strengths would you bring as {$position}, and where are you still growing?",
 "As {$position}, how do you stay motivated when work becomes repetitive, high-volume, or ambiguous?",
 "What workplace setup helps you do your best work as {$position}: onsite, hybrid, remote, shifting, or regular hours?",
 "What do you want a interviewer to remember about your fit for {$position} after this conversation?",
 ],
 ];

 $types = array_values(array_intersect($selectedQuestionTypes, array_keys($templates)));
 if (empty($types)) {
 $types = ['Behavioral', 'Situational', 'Technical', 'Personal'];
 }

 $questions = [];
 $round = 0;
 while (count($questions) < $limit) {
 foreach ($types as $type) {
 $pool = $templates[$type];
 $questions[] = $pool[$round % count($pool)];
 if (count($questions) >= $limit) {
 break 2;
 }
 }
 $round++;
 }

 return $questions;
 }

 private function aiInterviewFollowUpUnavailableResponse(string $message = 'Your answer was saved, but no AI provider returned a reliable role- and answer-based next question. Please try again.'): \Illuminate\Http\JsonResponse
 {
 return response()->json([
 'success' => false,
 'answer_saved' => true,
 'error_code' => 'ai_interview_follow_up_unavailable',
 'error' => $message,
 ], 503);
 }

 private function localInterviewFollowUpText(
  InterviewSession $session,
  array $history,
  string $latestAnswer,
  bool $isFinal,
  ?string $requiredQuestionType,
  array $spokenQuestionTexts
 ): ?string {
  $position = trim((string) $session->target_position);
  if ($position === '') {
   return null;
  }

  $reply = AIService::fallbackInterviewReply($session, $history, $latestAnswer, $isFinal, $requiredQuestionType);
  $baseQuestion = preg_replace('/^For my final question,\s*/i', '', $this->interviewQuestionClause($reply)) ?? '';
  $baseQuestion = trim($baseQuestion, " \t\n\r\0\x0B?");
  $lead = $isFinal ? 'For my final question, ' : '';
  $candidates = [];
  $alignment = app(InterviewQuestionAlignmentService::class);
  $languageCode = (string) ($this->currentLanguageConfig()['code'] ?? 'en');
  $answerDriftsFromRole = $alignment->answerDescribesUnrelatedSpecializedTask(
   $latestAnswer, $position, (string) ($session->job_description ?? '')
  );
   // A local question cannot safely connect an unrelated specialized answer
   // to this role without guessing at the candidate's experience.
   if ($answerDriftsFromRole && ! $this->unavailableInterviewAnswerText($latestAnswer)) {
    return null;
   }

  // The local conversation probe uses the saved answer to choose its intent.
  // Keep a short answer detail in the question clause when possible.
  $excerpt = '';
  if ($baseQuestion !== '' && ! $answerDriftsFromRole && ! $this->unavailableInterviewAnswerText($latestAnswer)) {
   $answerText = trim(preg_replace('/\s+/u', ' ', strip_tags($latestAnswer)) ?? '');
   if (preg_match('/[\p{L}\p{N}][^.!?;]{0,120}/u', $answerText, $match) === 1) {
    $words = preg_split('/\s+/u', trim($match[0])) ?: [];
    $excerpt = trim(implode(' ', array_slice($words, 0, 10)), " \t\n\r\0\x0B\"“”");
    $excerpt = trim(preg_replace('/["“”]+/u', '', $excerpt) ?? '');
   }
  }
  $localized = $this->localizedLocalInterviewFollowUpText(
   $position, $excerpt, $requiredQuestionType, $isFinal, $languageCode
  );
  if ($localized !== null) {
   $candidates[] = $localized;
  }
  if ($excerpt !== '') {
   $candidates[] = $lead."Considering ‘{$excerpt}’ for the {$position} role, ".lcfirst($baseQuestion).'?';
  }

  $roleQuestion = $alignment->fallbackQuestion(
   $position, $requiredQuestionType, $answerDriftsFromRole ? '' : $latestAnswer, $isFinal
  );
  if ($roleQuestion !== null) {
   $candidates[] = $roleQuestion;
  }
  if ($baseQuestion !== '' && ! $answerDriftsFromRole) {
   $candidates[] = $lead."For the {$position} role, ".lcfirst($baseQuestion).'?';
  }
  $candidates[] = $lead.match ($requiredQuestionType) {
   'Behavioral' => "Can you describe a specific experience from work, school, or training relevant to the {$position} role?",
   'Situational' => "If you faced an unfamiliar task in the {$position} role, what would you do first?",
   'Technical' => "What procedure would you use to check your work in the {$position} role?",
   'Personal' => "Which strength would help you succeed in the {$position} role?",
   default => "What specific experience would help you succeed in the {$position} role?",
  };

  $rejectionGates = [];
  foreach ($candidates as $candidate) {
   $candidate = $this->uniqueQuestionTextForSession(
    $session, $candidate, $spokenQuestionTexts, $requiredQuestionType, $latestAnswer
   );
   if (in_array($this->normalizedQuestionText($candidate), $spokenQuestionTexts, true)) {
    continue;
   }
   if ($requiredQuestionType !== null && ! $this->questionMatchesSelectedType($candidate, $requiredQuestionType)) {
    continue;
   }
   $gate = null;
    if ($this->isReliableInterviewFollowUpText(
     $candidate, $session, $latestAnswer, $history, false,
     ! $this->unavailableInterviewAnswerText($latestAnswer), $gate
    )) {
    return $candidate;
   }
   $rejectionGates[$gate ?? 'unknown'] = ($rejectionGates[$gate ?? 'unknown'] ?? 0) + 1;
  }

  // A long interview can outlast the small conversational probe pool when
  // answers are repeatedly skipped. These controlled prompts have distinct
  // competencies and never claim the candidate performed an unstated task.
  $maritimeRole = $alignment->fallbackQuestion($position, $requiredQuestionType, '') !== null;
  $focuses = $maritimeRole
   ? ['a safety check', 'a crew handover', 'a mooring task', 'an equipment issue', 'a weather change',
      'a watch duty', 'a cargo concern', 'an emergency drill', 'a maintenance task', 'a navigation instruction']
   : ['a new task', 'a team handover', 'a quality concern', 'a change in priorities', 'a stakeholder request',
      'an unfamiliar process', 'a deadline', 'a communication gap', 'a resource constraint', 'a decision under pressure'];
  $contexts = ['at the start of a shift', 'during a handover', 'when plans change'];
  foreach ($contexts as $context) {
   foreach ($focuses as $focus) {
    $workContext = $maritimeRole ? "{$context} on a vessel" : $context;
    $candidate = $lead.match ($requiredQuestionType) {
     'Behavioral' => "Can you describe an experience involving {$focus} {$workContext} that would prepare you for the {$position} role?",
     'Situational' => "If you encountered {$focus} {$workContext} in the {$position} role, what would you do first?",
     'Technical' => "What procedure would you use to assess {$focus} {$workContext} in the {$position} role?",
     'Personal' => "Which strength would help you address {$focus} {$workContext} in the {$position} role?",
     default => "What experience or training would help you address {$focus} {$workContext} in the {$position} role?",
    };
    if (! $this->safeLocalInterviewFollowUpTemplate($candidate, $session, $requiredQuestionType, $spokenQuestionTexts)) {
     continue;
    }
    // The similarity heuristic can mistake a fresh competency prompt for an
    // earlier skipped one. Exact text and role/type safety still apply here.
     if ($this->unavailableInterviewAnswerText($latestAnswer)
     || $this->isReliableInterviewFollowUpText($candidate, $session, $latestAnswer, $history)) {
     return $candidate;
    }
   }
  }

  Log::warning('Local interview follow-up candidates exhausted.', [
   'session_id' => $session->id,
   'required_type' => $requiredQuestionType,
   'rejection_gates' => $rejectionGates,
  ]);
  return null;
 }

 private function localizedLocalInterviewFollowUpText(
  string $position,
  string $excerpt,
  ?string $requiredQuestionType,
  bool $isFinal,
  string $languageCode
 ): ?string {
  $detail = $excerpt === '' ? '' : "‘{$excerpt}’";
  if (in_array($languageCode, ['fil', 'tl'], true)) {
   $lead = $isFinal ? 'Para sa huling tanong, ' : '';
   return $lead.ucfirst(match ($requiredQuestionType) {
    'Behavioral' => $detail !== ''
     ? "batay sa {$detail}, maaari mo bang ikuwento ang isang kaugnay na karanasan sa {$position} role?"
     : "maaari mo bang ikuwento ang isang karanasan sa trabaho o pagsasanay na mahalaga sa {$position} role?",
    'Situational' => $detail !== ''
     ? "kung may sitwasyong katulad ng {$detail} sa {$position} role, ano ang una mong gagawin?"
     : "kung may bagong gawain sa {$position} role, ano ang una mong gagawin?",
    'Technical' => $detail !== ''
     ? "batay sa {$detail}, paano mo susuriin ang susunod na hakbang sa {$position} role?"
     : "paano mo susuriin ang gawain sa {$position} role?",
    'Personal' => $detail !== ''
     ? "batay sa {$detail}, alin sa iyong mga lakas ang makakatulong sa {$position} role?"
     : "alin sa iyong mga lakas ang makakatulong sa {$position} role?",
    default => "anong karanasan ang makakatulong sa iyo sa {$position} role?",
   });
  }
  if ($languageCode === 'ceb') {
   $lead = $isFinal ? 'Alang sa katapusang pangutana, ' : '';
   return $lead.ucfirst(match ($requiredQuestionType) {
    'Behavioral' => $detail !== ''
     ? "base sa {$detail}, unsa nga kasinatian ang makatabang nimo sa {$position} role?"
     : "unsa nga kasinatian sa trabaho o pagbansay ang makatabang nimo sa {$position} role?",
    'Situational' => $detail !== ''
     ? "kon adunay kahimtang nga may kalabotan sa {$detail} sa {$position} role, unsa ang una nimong buhaton?"
     : "kon adunay bag-ong buluhaton sa {$position} role, unsa ang una nimong buhaton?",
    'Technical' => $detail !== ''
     ? "base sa {$detail}, unsa nga pamaagi ang imong gamiton sa pagsusi sa buluhaton sa {$position} role?"
     : "unsa nga pamaagi ang imong gamiton sa pagsusi sa buluhaton sa {$position} role?",
    'Personal' => $detail !== ''
     ? "base sa {$detail}, unsa nga kusog nimo ang makatabang sa {$position} role?"
     : "unsa nga kusog nimo ang makatabang sa {$position} role?",
    default => "unsa nga kasinatian ang makatabang nimo sa {$position} role?",
   });
  }

  return null;
 }

 private function safeLocalInterviewFollowUpTemplate(
  string $candidate,
  InterviewSession $session,
  ?string $requiredQuestionType,
  array $spokenQuestionTexts
 ): bool {
  if (substr_count($candidate, '?') !== 1
   || TranscriptService::wordCount($candidate) < 5
   || TranscriptService::wordCount($candidate) > 75
   || app(InterviewConversationService::class)->hasInterviewerMetaCommentary($candidate)
   || in_array($this->normalizedQuestionText($candidate), $spokenQuestionTexts, true)) {
   return false;
  }

  return app(InterviewQuestionAlignmentService::class)->isRoleRelevant(
   $candidate, (string) $session->target_position, (string) ($session->job_description ?? '')
  ) && ($requiredQuestionType === null || $this->questionMatchesSelectedType($candidate, $requiredQuestionType));
 }

 private function isReliableInterviewFollowUpText(
 string $questionText,
 InterviewSession $session,
 string $latestAnswer,
 array $history = [],
 bool $allowNeutralAcknowledgement = false,
 bool $requireAnswerAnchor = false,
 ?string &$rejectionGate = null
 ): bool
 {
 $rejectionGate = null;
 $questionText = trim(preg_replace('/\s+/u', ' ', strip_tags($questionText))?? '');

 if ($questionText === ''
 || substr_count($questionText, '?') !== 1
 || TranscriptService::wordCount($questionText) < 5
 || TranscriptService::wordCount($questionText) > 75
 || app(InterviewConversationService::class)->hasInterviewerMetaCommentary($questionText)) {
 $rejectionGate = 'format';
 return false;
 }

 if (! app(InterviewConversationService::class)->isCoherentFollowUp($questionText, $latestAnswer, $history)) {
 $rejectionGate = 'conversation';
 return false;
 }

 $position = trim((string) $session->target_position);
 if ($position === '') {
 $rejectionGate = 'target_role';
 return false;
 }

 $hasNeutralAcknowledgement = $allowNeutralAcknowledgement
 && preg_match('/^(?:thanks|thank you) for sharing that[.!]?\s+/i', $questionText) === 1;
 $alignment = app(InterviewQuestionAlignmentService::class);
 if (! $alignment->isRoleRelevant($questionText, $position, (string) ($session->job_description?? ''))
 && ! $hasNeutralAcknowledgement) {
 $rejectionGate = 'role_relevance';
 return false;
 }
 if (! $alignment->isAnswerGrounded($questionText, $latestAnswer, $position)) {
 $rejectionGate = 'answer_grounding';
 return false;
 }

 if ($this->hasUnsupportedTechnicalMethodPremise($this->interviewQuestionClause($questionText), $latestAnswer)) {
 $rejectionGate = 'unsupported_method_premise';
 return false;
 }

 // Ground the question the candidate must answer. An acknowledgement that
 // repeats their answer must not make an unrelated question look relevant.
 $questionClause = $this->interviewQuestionClause($questionText);
 $mentionsPosition = Str::contains(Str::lower($questionClause), Str::lower($position));
 $answerTokens = $this->interviewGroundingTokens($latestAnswer, $position);
 $questionTokens = $this->interviewGroundingTokens($questionClause, $position);
 $overlap = $this->interviewGroundingTokenOverlap($answerTokens, $questionTokens);
 $answerWordCount = TranscriptService::wordCount($latestAnswer);
 $hasEvidenceProbe = preg_match('/\b(?:specific|example|situation|experience|result|outcome|impact|decision|action|responsib\w*|role|tradeoff|constraint|stakeholder|tool|process|metric|lesson|learn\w*|improv\w*|test\w*|verif\w*|validat\w*|implement\w*|measur\w*|monitor\w*|diagnos\w*|debug\w*|troubleshoot\w*|logic|mechanism|method|risk|priorit\w*|challenge|handle|apply|evidence|fit|strength|motivat\w*|weakness|ownership|personally|describe|walk|explain|tell|detail|approach|choose|check\w*|consider\w*|happened|difficult|part|interests|skill|prepare|support)\b/i', $questionClause) === 1;
 $hasEvidenceProbe = $hasEvidenceProbe
 || preg_match('/\b(?:paano|ano|alin|bakit|kailan|saan|ikuwento|ikwento|ilarawan|magbigay|unsa|unsaon|ngano|kanus-a|asa|isaysay|ihulagway)\b/iu', $questionClause) === 1;

 if ($requireAnswerAnchor
 && ! $this->unavailableInterviewAnswerText($latestAnswer)
 && ($answerWordCount >= 8 || ($answerWordCount >= 3 && $answerTokens !== []))
 && $overlap === 0) {
 $rejectionGate = 'answer_anchor';
 return false;
 }

 // A short or unavailable answer cannot support a claim about what happened.
 // Ask for evidence in the target role instead of treating a generic probe as
 // proof that an unrelated generated question follows the conversation.
 if ($this->unavailableInterviewAnswerText($latestAnswer)) {
 $accepted = $mentionsPosition && $hasEvidenceProbe;
 $rejectionGate = $accepted ? null : 'unavailable_answer_probe';

 return $accepted;
 }

 if (count($answerTokens) < 4) {
 $accepted = $hasEvidenceProbe && ($mentionsPosition || $overlap > 0 || $hasNeutralAcknowledgement);
 $rejectionGate = $accepted ? null : 'short_answer_probe';

 return $accepted;
 }

 // A role title does not justify assuming the candidate performed a new task.
 if (! $hasNeutralAcknowledgement
 && $overlap === 0
 && preg_match('/\b(?:did you|you did|you made|you handled|your (?:decision|action|result|tradeoff) in)\b/i', $questionClause)) {
 $rejectionGate = 'unsupported_premise';
 return false;
 }

 // Two concrete answer details in the question are stronger evidence of a
 // follow-up than membership in a short probe-word list. One shared generic
 // word such as "team" is not enough on its own.
 $accepted = $hasNeutralAcknowledgement
 || $overlap >= 2
 || ($hasEvidenceProbe && ($overlap > 0 || $mentionsPosition));
 $rejectionGate = $accepted ? null : 'evidence_probe';

 return $accepted;
 }

 private function hasUnsupportedTechnicalMethodPremise(string $question, string $latestAnswer): bool
 {
 // A shared topic such as "retries" cannot establish an unreported technical
 // choice as a past fact. Hypothetical method probes remain allowed.
 if (preg_match('/\b(?:did you (?:choose|ensure|handle|use|configure|implement|set up|apply)|your (?:[a-z-]+\s+){0,2}(?:strategy|configuration|setup)|what was your (?:[a-z-]+\s+){0,2}(?:strategy|configuration|setup))\b/i', $question) !== 1) {
 return false;
 }

 foreach ([
 '/\bback[\s-]?off\b/i',
 '/\bidempoten\w*\b/i',
 '/\bcach\w*\b/i',
 '/\bencrypt\w*\b/i',
 '/\bshard\w*\b/i',
 '/\brollback\b/i',
 '/\bcircuit[\s-]?break\w*\b/i',
 '/\btransact\w*\b/i',
 ] as $methodPattern) {
 if (preg_match($methodPattern, $question) === 1
 && preg_match($methodPattern, $latestAnswer) !== 1) {
 return true;
 }
 }

 return false;
 }

 private function interviewQuestionClause(string $reply): string
 {
 if (preg_match('/(?:^|[.!;]\s+)([^.!;?]*\?)\s*$/u', $reply, $matches) === 1) {
 return trim($matches[1]);
 }

 return trim($reply);
 }

 private function unavailableInterviewAnswerText(string $answerText): bool
 {
 $answerText = trim($answerText);

 return $answerText === ''
 || preg_match('/^(?:\[(?:User skipped|Voice answer saved)|\((?:Skipped or no answer|No answer before the time limit))/i', $answerText) === 1;
 }

 private function interviewGroundingTokens(string $text, string $position): array
 {
 $roleTokens = $this->interviewContentTokens($position);
 $genericTokens = [
 'answer', 'asked', 'background', 'candidate', 'detail', 'evidence', 'example',
 'experience', 'impact', 'interview', 'interviewer', 'question', 'result',
 'role', 'specific', 'situation', 'target', 'yourself',
 ];

 return array_values(array_diff(
 $this->interviewContentTokens($text),
 $roleTokens,
 $genericTokens
 ));
 }

 private function interviewContentTokens(string $text): array
 {
 $normalized = Str::lower(Str::ascii(strip_tags($text)));
 preg_match_all('/\b[a-z][a-z0-9]{3,}\b/', $normalized, $matches);

 $stopWords = [
 'about', 'after', 'again', 'also', 'and', 'are', 'because', 'been', 'before', 'being',
 'could', 'does', 'from', 'have', 'into', 'that', 'their', 'them', 'then', 'there',
 'these', 'they', 'this', 'those', 'through', 'what', 'when', 'where', 'which', 'while',
 'would', 'your', 'with', 'will', 'were', 'should', 'just', 'than', 'such', 'some',
 ];

 return array_values(array_unique(array_filter(
 $matches[0]?? [],
 fn (string $token): bool => ! in_array($token, $stopWords, true)
 )));
 }

 private function interviewGroundingTokenOverlap(array $answerTokens, array $questionTokens): int
 {
 $overlap = 0;

 foreach ($answerTokens as $answerToken) {
  foreach ($questionTokens as $questionToken) {
  if ($answerToken === $questionToken
   || $this->interviewGroundingTokenStem($answerToken) === $this->interviewGroundingTokenStem($questionToken)
  || (strlen($answerToken) >= 6
  && strlen($questionToken) >= 6
  && (str_starts_with($answerToken, substr($questionToken, 0, 6))
  || str_starts_with($questionToken, substr($answerToken, 0, 6))))) {
  $overlap++;
  break;
  }
  }
 }

 return $overlap;
 }

 private function interviewGroundingTokenStem(string $token): string
 {
  if (strlen($token) >= 7 && str_ends_with($token, 'ing')) {
   return substr($token, 0, -3);
  }
  if (strlen($token) >= 6 && str_ends_with($token, 'ied')) {
   return substr($token, 0, -3).'y';
  }
  if (strlen($token) >= 6 && str_ends_with($token, 'ed')) {
   return substr($token, 0, -2);
  }
  if (strlen($token) >= 6 && str_ends_with($token, 'es')) {
   return substr($token, 0, -2);
  }
  if (strlen($token) >= 6 && str_ends_with($token, 's')) {
   return substr($token, 0, -1);
  }

  return $token;
 }

 private function roleAlignedQuestionTexts(array $questions, string $position): array
 {
 return array_values(array_filter(array_map(
 fn ($question) => $this->roleAlignedQuestionText((string) $question, $position),
 $questions
 )));
 }

 private function roleAlignedQuestionText(string $questionText, string $position, bool $preserveInterviewerIntro = false): string
 {
 $questionText = trim($questionText);
 $position = trim($position);

 if ($questionText === '' || $position === '') {
 return $questionText;
 }

 if (! $preserveInterviewerIntro) {
 $questionText = $this->removeRepeatedInterviewerIntro($questionText);
 }

 $rolePhrase = "the {$position} role";
 $replacements = [
 '/\bfor this role\b/i' => "for {$rolePhrase}",
 '/\bfor the role\b/i' => "for {$rolePhrase}",
 '/\bfor your target role\b/i' => "for {$rolePhrase}",
 '/\bthis role\b/i' => $rolePhrase,
 '/\bthe target role\b/i' => $rolePhrase,
 '/\byour target role\b/i' => $rolePhrase,
 ];

 foreach ($replacements as $pattern => $replacement) {
 $questionText = preg_replace($pattern, $replacement, $questionText)?? $questionText;
 }

 if (Str::contains(Str::lower($questionText), Str::lower($position))) {
 return $questionText;
 }

 if (preg_match('/^(.+[.!])\s+([^.!?]+\?)$/s', $questionText, $matches)) {
 $finalQuestion = rtrim(trim($matches[2]), '?');

 return trim($matches[1]).' '.$finalQuestion.' for '.$rolePhrase.'?';
 }

 return 'For your target position of '.$position.', '.lcfirst($questionText);
 }

 private function candidateAskedInterviewerNameQuestion(string $answerText): bool
 {
 $clean = trim(preg_replace('/\s+/u', ' ', $answerText)?? '');

 return $clean!== ''
 && (
 str_contains(Str::lower($clean), 'what is your name')
 || str_contains(Str::lower($clean), "what's your name")
 || preg_match('/\b(?:what(?:\'s| is)|may i know|can i ask|who are you|tell me)\b.*\b(?:your name|you called|who you are)\b/i', $clean)
 || preg_match('/\b(?:your name|name of (?:the )?interviewer)\b/i', $clean)
 );
 }

 private function removeRepeatedInterviewerIntro(string $questionText): string
 {
 $clean = trim(preg_replace('/\s+/u', ' ', $questionText)?? $questionText);
 $patterns = [
 '/^(?:hi|hello|okay|alright|sure)[,.!\s]+/i',
 '/^[a-z][a-z\'-]{1,30},\s*(?:i am|i\'m)\s+(?:mia|karyl),\s*(?:the\s+)?(?:hiring\s+manager|interviewer|ai interviewer|recruiter)[,.!\s]+/i',
 '/^[a-z][a-z\'-]{1,30},\s*(?:my name is|you can call me)\s+(?:mia|karyl),\s*(?:the\s+)?(?:hiring\s+manager|interviewer|ai interviewer|recruiter)[,.!\s]+/i',
 '/^(?:i am|i\'m)\s+(?:mia|karyl)[,.]?\s*(?:nice to meet you(?:,\s*[a-z][a-z\'-]{1,30})?)?[,.!\s]+/i',
 '/^(?:my name is|you can call me)\s+(?:mia|karyl)[,.]?\s*(?:nice to meet you(?:,\s*[a-z][a-z\'-]{1,30})?)?[,.!\s]+/i',
 '/^(?:i am|i\'m)\s+(?:mia|karyl),\s*(?:the\s+)?(?:hiring\s+manager|interviewer|ai interviewer|recruiter)[,.!\s]+/i',
 '/^(?:my name is|you can call me)\s+(?:mia|karyl),\s*(?:the\s+)?(?:hiring\s+manager|interviewer|ai interviewer|recruiter)[,.!\s]+/i',
 '/^(?:as\s+)?(?:the\s+)?(?:hiring\s+manager|interviewer|recruiter)[,.!\s]+/i',
 '/^nice to meet you(?:,\s*[a-z][a-z\'-]{1,30})?[,.!\s]+/i',
 '/^(?:thanks|thank you)\s+for\s+(?:sharing|that\s+background)(?:[,.!]\s+|$)/i',
 '/^(?:here(?:\'s| is)\s+(?:your\s+)?(?:first\s+)?question)[,:.\s]+/i',
 ];

 $changed = true;
 while ($changed) {
 $changed = false;
 foreach ($patterns as $pattern) {
 $next = trim(preg_replace($pattern, '', $clean, 1)?? $clean);
 if ($next!== $clean) {
 $clean = $next;
 $changed = true;
 }
 }
 }

 return $clean;
 }

 private function localizedQuestionTexts(array $questions, string $provider): array
 {
 $questions = array_values(array_filter(array_map(fn ($question) => trim((string) $question), $questions)));
 $languageConfig = $this->currentLanguageConfig();

 if (($languageConfig['code']?? 'en') === 'en' || empty($questions)) {
 return $questions;
 }

 $translations = AIService::translateInterfaceTexts($questions, $languageConfig, $provider);

 return array_map(fn ($question) => $translations[$question]?? $question, $questions);
 }

 private function saveGeneratedQuestionToAdminBank(array $questionData): void
 {
 $isReusable = (bool) ($questionData['is_reusable']?? false);
 Question::firstOrCreate(
 [
 'category_id' => $questionData['category_id'],
 'question_text' => $questionData['question_text'],
 'interview_session_id' => null,
 'position_key' => $questionData['position_key']?? null,
 'difficulty' => $questionData['difficulty'],
 'type' => $questionData['type'],
 'industry' => $questionData['industry']?? null,
 'seniority' => $questionData['seniority']?? null,
 'language_code' => $questionData['language_code']?? null,
 'reuse_context_key' => $questionData['reuse_context_key']?? null,
 'source_name' => $questionData['source_name']?? null,
 'source_type' => $questionData['source_type']?? null,
 ],
 [
 'status' => $questionData['status']?? 'active',
 'is_reusable' => $isReusable,
 'expected_guide' => $questionData['expected_guide']?? null,
 'exemplar_answer' => $questionData['exemplar_answer']?? null,
 'mapped_skills' => $questionData['mapped_skills']?? null,
 'source_url' => $questionData['source_url']?? null,
 'ai_provider' => $questionData['ai_provider']?? null,
 'target_position' => $questionData['target_position']?? null,
 ]
 );
 }

 private function aiGeneratedQuestionSourceMetadata(string $provider): array
 {
 return [
 'source_name' => 'AI-generated interview question',
 'source_url' => null,
 'source_type' => 'ai_generated',
 'ai_provider' => $this->evidenceProviderKey($provider),
 ];
 }

 private function bestEvaluatedInterviewProvider(string $taskType,?string $fallbackProvider = null): string
 {
 $fallbackKey = AIService::normalizeProviderKey($fallbackProvider);
 $fallback = AIService::defaultProviderKey($fallbackProvider);
 if (
 $fallbackKey!== ''
 && $fallbackKey!== 'local'
 && AIService::providerIsSupported($fallbackKey)
 && $this->simulatedProviderFallbackIsAllowed()
 ) {
 $fallback = $fallbackKey;
 }

 try {
 $evaluation = app(AiProviderEvaluationService::class);
 $rankedProvider = $evaluation->bestProviderKeyForInterviewTask($taskType);

 if ($rankedProvider && AIService::providerIsConfigured($rankedProvider)) {
 return $rankedProvider;
 }

 if ($evaluation->hasProviderEvidenceForInterviewTask($taskType)) {
 Log::warning('AI provider routing was blocked because no evaluated provider passed every reliability gate.', [
 'task_type' => $taskType,
 'fallback_provider' => 'local',
 ]);

 return 'local';
 }
 } catch (\Throwable $error) {
 Log::warning('AI provider ranking lookup failed; using configured default provider.', [
 'task_type' => $taskType,
 'fallback_provider' => $fallback,
 'error_type' => $error::class,
 ]);
 }

 return $fallback;
 }

 private function simulatedProviderFallbackIsAllowed(): bool
 {
 return app()->environment('testing')
 &&! filter_var(env('AI_LIVE_TESTS', false), FILTER_VALIDATE_BOOL);
 }

 private function feedbackEvidenceProvider(array $feedback,?string $requestedProvider = null):?string
 {
 return $this->evidenceProviderKey($feedback['_provider_key']?? $requestedProvider);
 }

 private function withPossibleAnswerProviderMetadata(array $coachingFeedback,?string $providerKey,?string $sourceKey = null,?string $answerProviderKey = null): array
 {
 $providerKey = AIService::normalizeProviderKey($answerProviderKey?: $providerKey);
 $sourceKey = trim((string) $sourceKey);
 $source = match ($sourceKey !== ''? $sourceKey: $providerKey) {
 'ai_provider', 'ai_evidence_validated' => 'ai_provider',
 'local_trained_model', 'localmodel' => 'local_trained_model',
 'local_evidence', 'local' => 'local_evidence',
 '' => 'unknown',
 default => $providerKey!== '' && ! in_array($providerKey, ['local', 'localmodel'], true)? 'ai_provider': 'local_evidence',
 };

 if (! is_array($coachingFeedback['content_alignment']?? null)) {
 $coachingFeedback['content_alignment'] = [];
 }

 $coachingFeedback['content_alignment']['possible_answer_source'] = $source;
 $coachingFeedback['content_alignment']['possible_answer_provider'] = $providerKey;
 $evaluationSource = trim((string) ($coachingFeedback['content_alignment']['evaluation_source']?? ''));
 $answerReviewSource = match ($evaluationSource) {
 'ai_evidence_validated' => 'ai_provider',
 'local_trained_model' => 'local_trained_model',
 'local_evidence', 'local_fallback' => 'local_evidence',
 default => $source,
 };
 if ($answerReviewSource === 'ai_provider') {
 $coachingFeedback['content_alignment']['answer_review_source'] = $answerReviewSource;
 $coachingFeedback['content_alignment']['answer_review_provider'] = $providerKey;
 foreach (['missing_points', 'improvement_focus'] as $field) {
 if (($coachingFeedback['content_alignment'][$field.'_source']?? null) === 'ai_provider') {
 $coachingFeedback['content_alignment'][$field.'_provider'] = $providerKey;
 }
 }
 }

 return $coachingFeedback;
 }

 private function evidenceProviderKey(?string $provider):?string
 {
 $providerKey = AIService::normalizeProviderKey($provider);

 if (in_array($providerKey, ['local', 'localmodel'], true)) {
 return $providerKey;
 }

 if ($providerKey === '' ||! AIService::providerIsSupported($providerKey)) {
 return null;
 }

 return $providerKey;
 }

 private function questionTypeForIndex(string $questionText, array $selectedTypes, int $index): string
 {
 $selectedTypes = array_values(array_filter($selectedTypes));
 if (! empty($selectedTypes)) {
 return $selectedTypes[$index % count($selectedTypes)];
 }

 if (preg_match('/\b(code|technical|system design|debug|algorithm|database|api|architecture)\b/i', $questionText)) {
 return 'Technical';
 }

 if (preg_match('/\b(would you|how would|scenario|suppose|imagine)\b/i', $questionText)) {
 return 'Situational';
 }

 if (preg_match('/\b(tell me about yourself|strength|weakness|motivation|why)\b/i', $questionText)) {
 return 'Personal';
 }

 return 'Behavioral';
 }

 private function questionMatchesSelectedType(string $reply, string $requiredType): bool
 {
 $beforeQuestionMark = strstr($reply, '?', true);
 if ($beforeQuestionMark === false) {
 return false;
 }

 $clauses = preg_split('/[.!;]\s+/u', $beforeQuestionMark)?: [];
 $question = trim((string) end($clauses));
 // Quoted answer evidence provides grounding, but its vocabulary does not
 // determine whether the new question is personal, technical, or situational.
 $questionIntent = preg_replace('/“[^”]+”|"[^"]+"|‘[^’]+’/u', 'that answer detail', $question) ?? $question;
 $personal = preg_match('/\b(?:yourself|strengths?|weakness(?:es)?|motivat\w*|career|work style|working style|work preferences?|(?:preferred )?way of working|bring to)\b|\b(?:your|you|candidate.s)\s+(?:own\s+)?(?:interests?|goals?|values?)\b|\b(?:interests?|motivates?)\s+you\b|\b(?:attract\w*|draw\w*|appeal\w*|excit\w*)\s+(?:to\s+)?you\b|\bwhy\s+(?:this|the|our)\s+(?:role|position|job|company)\b|\bvalues?\s+(?:guide|shape|inform)\s+your\b|\bwhy (?:do|did|would|are) you\b.*\b(?:want|interested|apply|applying|pursue)\b|\b(?:tell me about|describe|walk me through)\s+your background\b|\b(?:what|why|how|which)\b.*\bfit\b/i', $questionIntent) === 1;
 $behavioral = (preg_match('/\b(?:tell me about|describe|share|give (?:me )?an example|walk me through|recall|talk about)\b.*\b(?:time|experience|project|incident|challenge|problem|decision|situation|case|work)\b|\bgive (?:me )?an example of how you\b|\b(?:what|how|why|which)\b.*\b(?:did you|have you|was your|you handled|you learned)\b/i', $questionIntent) === 1
 || preg_match('/\b(?:walk me through|describe|tell me about|share|explain)\b.*\b(?:you|your team)\s+(?:personally\s+)?(?:[a-z]+ed|built|made|chose|led|ran|found|took|saw)\b/i', $questionIntent) === 1)
 && preg_match('/\b(?:would you|might you|suppose|imagine)\b/i', $questionIntent) !== 1;
 $technical = preg_match('/\b(?:technical|tools?|checks?|methods?|systems?|software|code|database|api|diagnos\w*|debug\w*|design|test\w*|verif\w*|validat\w*|implement\w*|monitor\w*|logic|mechanism|metrics?|troubleshoot\w*|deploy\w*|architecture|algorithm\w*|procedure|protocol|inspect\w*|assess\w*|perform\w*|administer\w*|reconcil\w*|calculat\w*|operat\w*|maintain\w*)\b/i', $questionIntent) === 1
 || (preg_match('/\b(?:process|workflow|method|steps?)\b/i', $questionIntent) === 1
 && preg_match('/\b(?:solve|check|measure|implement|investigate|improve)\b/i', $questionIntent) === 1);
 $situational = preg_match('/\b(?:if|suppose|imagine|scenario|would you|might you|how would|what would|how do you (?:handle|respond|approach|prioritize|adapt|confirm)|what do you do when)\b/i', $questionIntent) === 1;
 $hasScenario = preg_match('/\b(?:if|suppose|imagine|scenario|in the event|what do you do when)\b/i', $questionIntent) === 1;
 $technicalMethod = preg_match('/\b(?:diagnos\w*|debug\w*|troubleshoot\w*|design|code|test\w*|verif\w*|validat\w*|implement\w*|monitor\w*|configur\w*|architect\w*)\b/i', $questionIntent) === 1;
 $technicalPastMethodProbe = preg_match('/\b(?:how|what|which)\b.{0,80}\b(?:did|do|would|could)\s+you\b.{0,80}\b(?:check\w*|inspect\w*|assess\w*|evaluat\w*|measur\w*|compar\w*|diagnos\w*|debug\w*|troubleshoot\w*|design|cod\w*|test\w*|verif\w*|validat\w*|implement\w*|monitor\w*|configur\w*|architect\w*|secur\w*|protect\w*)\b/i', $questionIntent) === 1;

 // Interviewer replies can be in Filipino, Tagalog, or Cebuano. Recognize
 // their question intent as well as English so the chosen type is not rejected
 // solely because the provider followed the requested output language.
 $personal = $personal || preg_match('/\b(?:lakas|kahinaan|motibasyon|interes|hilig|layunin|pangarap|karera|katangian|kusog|kaluyahon|tinguha|ganahan|pangandoy)\b/iu', $questionIntent) === 1;
 $situational = $situational || preg_match('/\b(?:kung|kapag|sakaling|ipagpalagay|kon|pananglit|gagawin mo|buhaton nimo)\b/iu', $questionIntent) === 1;
 $behavioral = $behavioral || (! $situational
 && preg_match('/\b(?:ikuwento|ikwento|magkuwento|ilarawan|magbigay\s+ng\s+halimbawa|naranasan|karanasan|nangyari|isaysay|ihulagway|pananglitan|kasinatian|nahitabo|gibuhat\s+nimo)\b/iu', $questionIntent) === 1);
 $technical = $technical || preg_match('/\b(?:pamamaraan|paraan|hakbang|proseso|sistema|kasangkapan|sinuri|susuriin|pagsusuri|patunayan|pamaagi|lakang|susihon|gisusi|kumpirma)\b/iu', $questionIntent) === 1;
 $technicalMethod = $technicalMethod || preg_match('/\b(?:sinuri|susuriin|pagsusuri|patunayan|susihon|gisusi|kumpirma)\b/iu', $questionIntent) === 1;
 $technicalPastMethodProbe = $technicalPastMethodProbe || preg_match('/\b(?:paano|unsaon|unsa)\b.{0,80}\b(?:sinuri|susuriin|pagsusuri|patunayan|susihon|gisusi|kumpirma)\b/iu', $questionIntent) === 1;

 return match ($requiredType) {
 'Personal' => $personal,
 'Behavioral' => ! $personal && $behavioral,
 'Technical' => ! $personal && $technical && (! $behavioral || $technicalPastMethodProbe),
 'Situational' => ! $personal && ! $behavioral && $situational && ($hasScenario || ! $technicalMethod),
 default => false,
 };
 }

 private function buildActionPlan(InterviewSession $session, Score $score, Feedback $feedback, $answers): array
 {
 $metrics = [
 'Fluency & Clarity' => (int) ($score->clarity_score?? 0),
 'Answer Match' => (int) ($score->relevance_score?? 0),
 'Professional Tone' => (int) ($score->professionalism_score?? 0),
 ];

 if (! (bool) data_get($session->accommodation_profile, 'separate_language_scoring', false)) {
 $metrics['Grammar'] = (int) ($score->grammar_score?? 0);
 }
 if ($answers->contains(fn (InterviewAnswer $answer): bool => QuestionIntentService::starApplicable($answer->question))) {
 $metrics['STAR Method'] = (int) ($score->star_method_score?? 0);
 }

 asort($metrics);
 $weakest = array_slice($metrics, 0, 3, true);
 $tasks = [];

 foreach ($weakest as $skill => $value) {
 $tasks[] = [
 'skill' => $skill,
 'score' => $value,
 'task' => $this->practiceTaskForSkill($skill),
 ];
 }

 $overall = (int) ($score->overall_readiness_score?? 0);
 $targetScore = min(100, max(60, $overall + 10));
 $weakestSkill = array_key_first($weakest);
 $coachingPriorities = is_array($feedback->coaching_summary)? (array) ($feedback->coaching_summary['priority_actions']?? []): [];
 $topCoachingPriority = collect($coachingPriorities)->first(fn ($priority): bool => is_array($priority) && filled($priority['action']?? null));
 $headline = is_array($topCoachingPriority) && filled($topCoachingPriority['area']?? null)? 'Next focus: '.trim((string) $topCoachingPriority['area']): "Next focus: {$weakestSkill}";
 $summary = is_array($topCoachingPriority)? trim((string) ($topCoachingPriority['action']?? '')): '';

 return [
 'headline' => $headline,
 'target_score' => $targetScore,
 'next_session' => [
 'difficulty' => $overall >= 80? 'hard': ($overall >= 60? 'medium': 'easy'),
 'assistance_level' => $overall >= 75? 'challenge': 'standard',
 'question_types' => $this->recommendedQuestionTypes($weakestSkill, $session),
 ],
 'priorities' => $tasks,
 'recommended_paths' => $this->recommendedPathsFor($weakestSkill),
 'summary' => $summary!== ''? $summary: (trim($feedback->improvement_suggestions?? '')?: 'Practice your lowest-score answer again, then run a shorter targeted interview focused on that skill.'),
 'generated_at' => now()->toIso8601String(),
 ];
 }

 private function practiceTaskForSkill(string $skill): string
 {
 return match ($skill) {
 'Fluency & Clarity' => 'Rewrite one answer in 60-90 seconds: context, main point, example, result.',
 'Answer Match' => 'Before answering, say the question goal in one sentence and link each example to that goal.',
 'Grammar' => 'Speak more slowly and use shorter sentences, then read the answer text for unclear phrasing.',
 'Professional Tone' => 'Replace casual words with clear interview words and show what you did.',
 'STAR Method' => 'Practice a past-example answer and include Situation, Task, Action, and Result.',
 default => 'Practice the lowest-score answer and make the next version easier to check.',
 };
 }

 private function recommendedQuestionTypes(string $weakestSkill, InterviewSession $session): array
 {
 return match ($weakestSkill) {
 'STAR Method', 'Fluency & Clarity' => ['Behavioral', 'Situational'],
 'Answer Match' => ['Technical', 'Situational'],
 'Professional Tone', 'Grammar' => ['Personal', 'Behavioral'],
 default => $this->decodeQuestionTypes($session->question_types)?: ['Behavioral', 'Situational'],
 };
 }

 private function recommendedPathsFor(string $weakestSkill): array
 {
 if ($weakestSkill === 'Grammar') {
 return [
 ['label' => 'Practice Coach', 'url' => route('user.coach')],
 ['label' => 'Mock Interview', 'url' => route('interview.setup')],
 ];
 }

 if (in_array($weakestSkill, ['STAR Method', 'Fluency & Clarity', 'Answer Match'], true)) {
 return [
 ['label' => 'Interview Modules', 'url' => route('user.modules.index')],
 ['label' => 'Mock Interview', 'url' => route('interview.setup')],
 ];
 }

 return [
 ['label' => 'Learning Center', 'url' => route('user.learning')],
 ['label' => 'Mock Interview', 'url' => route('interview.setup')],
 ];
 }

 private function decodeQuestionTypes(?string $questionTypes): array
 {
 if (! $questionTypes) {
 return [];
 }

 $decoded = json_decode($questionTypes, true);

 if (! is_array($decoded)) {
 return [];
 }

 return array_values(array_unique(array_filter(array_map(
 fn ($type):?string => $this->canonicalQuestionType($type),
 $decoded
 ))));
 }

 private function canonicalQuestionType(mixed $type):?string
 {
 if (! is_string($type)) {
 return null;
 }

 foreach (['Behavioral', 'Situational', 'Technical', 'Personal'] as $canonical) {
 if (strcasecmp(trim($type), $canonical) === 0) {
 return $canonical;
 }
 }

 return null;
 }

 private function cleanTranscribedAnswer(?string $answerText): string
 {
 return TranscriptService::clean($answerText);
 }

 private function clampInt($value, int $min, int $max): int
 {
 if (! is_numeric($value)) {
 return $min;
 }

 return max($min, min($max, (int) round($value)));
 }

 private function activeInterviewSession($sessionId = null, $questionId = null):?InterviewSession
 {
 if (! Auth::check()) {
 return null;
 }

 $candidateSessionId = $sessionId?: session('active_interview_id');
 if ($candidateSessionId) {
 $session = InterviewSession::with('category')
 ->where('user_id', Auth::id())
 ->where('status', 'in_progress')
 ->find($candidateSessionId);

 if ($session) {
 session(['active_interview_id' => $session->id]);

 return $session;
 }
 }

 if ($questionId) {
 $questionSessionId = Question::where('id', $questionId)->value('interview_session_id');
 if ($questionSessionId) {
 $session = InterviewSession::with('category')
 ->where('user_id', Auth::id())
 ->where('status', 'in_progress')
 ->find($questionSessionId);

 if ($session) {
 session(['active_interview_id' => $session->id]);

 return $session;
 }
 }
 }

 return null;
 }

 private function gameLevelForSession(InterviewSession $session):?GameLevel
 {
 $gameLevelId = InterviewSession::hasColumn('game_level_id')? (int) ($session->game_level_id?? 0): 0;

 if (! InterviewSession::hasColumn('game_level_id')
 &&! $gameLevelId
 && (int) session('active_interview_id') === (int) $session->id
 && session('active_interview_context') === 'learning_game'
 ) {
 $gameLevelId = (int) session('game_level_id');
 }

 return $gameLevelId > 0? GameLevel::find($gameLevelId): null;
 }

 private function discardActiveInterviewSessions(int $userId,?int $exceptSessionId = null): void
 {
 InterviewSession::where('user_id', $userId)
 ->whereIn('status', ['in_progress', 'processing'])
 ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
 ->get()
 ->each(fn (InterviewSession $session) => $this->deleteInterviewSessionData($session));
 }

 private function deleteInterviewSessionData(InterviewSession $session): void
 {
 $recordingCleanup = app(\App\Services\VoiceRecordingCleanupService::class);
 $recordings = $recordingCleanup->interviewRecordings([(int) $session->id]);

 DB::transaction(function () use ($session) {
 Feedback::where('interview_session_id', $session->id)->delete();
 Score::where('interview_session_id', $session->id)->delete();
 InterviewAnswer::where('interview_session_id', $session->id)->delete();
 Question::where('interview_session_id', $session->id)->delete();
 $session->delete();
 });

 $recordingCleanup->delete($recordings, 'discarded_interview_session');

 if ((int) session('active_interview_id') === (int) $session->id) {
 $this->forgetActiveInterviewKeys();
 }

 if ((int) session('game_level_id') === (int) ($session->game_level_id?? 0)) {
 session()->forget('game_level_id');
 }
 }

 private function forgetActiveInterviewKeys(): void
 {
 session()->forget([
 'active_interview_id',
 'active_interview_provider',
 'active_interview_feedback_provider',
 'active_interview_context',
 ]);
 }

 private function forgetCompletedSessionState(InterviewSession $session,?GameLevel $gameLevel): void
 {
 if ((int) session('active_interview_id') === (int) $session->id) {
 $this->forgetActiveInterviewKeys();
 }

 if ($gameLevel && (int) session('game_level_id') === (int) $gameLevel->id) {
 session()->forget('game_level_id');
 }
 }

 private function completedSessionRedirect(
 InterviewSession $session,?GameLevel $gameLevel,?string $gameStatus = null,?int $gameResultScore = null,
 array $resultContext = []
 ) {
 if ($gameLevel) {
 $payload = $this->gameResultPayload($session, $gameLevel, $gameStatus, $gameResultScore, $resultContext);
 $flashKey = $payload['status'] === 'passed'? 'success': 'error';

 return redirect()
 ->route('user.learning', ['category_id' => $gameLevel->category_id])
 ->with($flashKey, $payload['message'])
 ->with('game_result', $payload);
 }

 return redirect()->route('user.review', $session->id)->with('message', 'Interview completed! Here is your feedback.');
 }

 private function gameResultPayload(
 InterviewSession $session,
 GameLevel $gameLevel,?string $gameStatus,?int $gameResultScore,
 array $context = []
 ): array {
 $profile = Profile::forUser((int) Auth::id());
 $profile->refreshChallengeLivesIfNeeded();
 $progress = GameProgress::where('user_id', Auth::id())
 ->where('game_level_id', $gameLevel->id)
 ->first();

 if ($gameResultScore === null) {
 $sessionScore = Score::where('interview_session_id', $session->id)->value('overall_readiness_score');
 $gameResultScore = max((int) ($progress?->best_score?? 0), (int) ($sessionScore?? 0));
 }

 $passed = $gameStatus === 'victory' || $gameResultScore >= (int) $gameLevel->required_score;
 $status = $passed? 'passed': 'failed';
 $nextLevel = $context['next_level']?? null;
 if (! $nextLevel && $passed) {
 $nextLevel = $this->nextChallengeLevelFor($gameLevel);
 }
 $certificate = null;
 if ($passed &&! $nextLevel && $gameLevel->category) {
 $certificates = app(LearningGameCertificateService::class);
 if ($certificates->isUnlocked(Auth::user(), $gameLevel->category, $this->selectedChallengePosition())) {
 $certificate = [
 'download_url' => route('user.game.certificate.download', $gameLevel->category_id),
 'path_title' => $gameLevel->category->title,
 ];
 }
 }

 $energySpent = $context['energy_spent']?? $this->effectiveGameEnergyCost($gameLevel, $profile);
 $retryEnergyCost = $this->effectiveGameEnergyCost($gameLevel, $profile);
 $nextEnergyCost = $nextLevel? $this->effectiveGameEnergyCost($nextLevel, $profile): null;
 $energyRemaining = (int) ($profile->energy?? 0);

 $message = $passed? 'Victory! You cleared Level '.$gameLevel->level_number.' with '.$gameResultScore.'%.': 'You scored '.$gameResultScore.'% and need '.$gameLevel->required_score.'% to clear this level.';

 return [
 'session_id' => $session->id,
 'level_id' => $gameLevel->id,
 'level_number' => (int) $gameLevel->level_number,
 'level_title' => $gameLevel->title,
 'skill_focus' => $gameLevel->skill_focus,
 'learning_objective' => $gameLevel->learning_objective,
 'success_criteria' => $gameLevel->guidance_checklist,
 'status' => $status,
 'message' => $message,
 'score' => (int) $gameResultScore,
 'required_score' => (int) $gameLevel->required_score,
 'points_to_goal' => max(0, (int) $gameLevel->required_score - (int) $gameResultScore),
 'best_score' => (int) ($progress?->best_score?? $gameResultScore),
 'is_new_best' => (bool) ($context['is_new_best']?? false),
 'xp_earned' => (int) ($context['xp_earned']?? 0),
 'skill_xp_type' => $gameLevel->skill_xp_type,
 'skill_xp_amount' => (int) ($passed? ($gameLevel->skill_xp_amount?? 0): 0),
 'energy_spent' => (int) $energySpent,
 'energy_remaining' => $energyRemaining,
 'retry_hint' => $gameLevel->retry_hint,
 'retry_energy_cost' => (int) $retryEnergyCost,
 'can_retry' => $energyRemaining >= $retryEnergyCost,
 'next_level' => $nextLevel? [
 'id' => $nextLevel->id,
 'level_number' => (int) $nextLevel->level_number,
 'title' => $nextLevel->title,
 'energy_cost' => (int) $nextEnergyCost,
 'can_start' => $energyRemaining >= $nextEnergyCost,
 ]: null,
 'certificate' => $certificate,
 ];
 }

 private function effectiveGameEnergyCost(GameLevel $level, Profile $profile): int
 {
 return $profile->challengeEnergyCost($level);
 }

 private function nextChallengeLevelFor(GameLevel $level):?GameLevel
 {
 return $this->positionAwarePathLevelsFor($level)
 ->filter(fn (GameLevel $candidate): bool => (int) $candidate->level_number > (int) $level->level_number)
 ->sortBy(fn (GameLevel $candidate): int => ((int) $candidate->level_number * 1000000) + (int) $candidate->id)
 ->first();
 }

 private function positionAwarePathLevelsFor(GameLevel $currentLevel): Collection
 {
 $levels = GameLevel::where('category_id', $currentLevel->category_id)
 ->where('is_hidden', false)
 ->orderBy('level_number')
 ->orderBy('id')
 ->get();
 $challengePositions = app(ChallengePositionService::class);
 $selectedPosition = $this->selectedChallengePosition();

 $relatedLevels = $selectedPosition!== ''? $challengePositions->relatedLevels($levels, $selectedPosition): $levels;
 $journeyLevels = $challengePositions->journeyLevels($relatedLevels);

 return $journeyLevels->contains('id', $currentLevel->id)? $journeyLevels: $challengePositions->journeyLevels($levels);
 }

 private function selectedChallengePosition(): string
 {
 $challengePositions = app(ChallengePositionService::class);
 $sessionPosition = $challengePositions->clean(session('learning_challenge_position'));

 return $sessionPosition!== ''? $sessionPosition: $challengePositions->clean(Auth::user()->target_position?? null);
 }

 private function safeInterviewFeedback(
 InterviewSession $session,?GameLevel $gameLevel,
 array $sessionData,
 array $answersData,?string $feedbackProvider = null
 ): array {
 if ($gameLevel) {
 return $this->generateInterviewFeedbackForSession($session, $gameLevel, $sessionData, $answersData, $feedbackProvider);
 }

 if (! SystemSettings::enabled('int_ai_eval', true)) {
   throw new AiFeedbackProviderFailureException([]);
 }

   return $this->generateInterviewFeedbackForSession($session, $gameLevel, $sessionData, $answersData, $feedbackProvider);
 }

 protected function generateInterviewFeedbackForSession(
 InterviewSession $session,?GameLevel $gameLevel,
 array $sessionData,
 array $answersData,?string $feedbackProvider = null
 ): array {
 if ($gameLevel) {
 return $this->learningGameFeedback($gameLevel, $sessionData, $answersData);
 }

 $answerCount = max(1, count($answersData));
  $defaultFinalizationTimeout = max(45, min(60, 15 + ($answerCount * 2)));
  $defaultFinalizationDeadline = 180;

 return AIService::generateFeedback(
 $sessionData,
 $answersData,
 $feedbackProvider?: (AIService::detailedReviewProviderPriority()[0] ?? 'openai'),
 false,
 false,
 [
 'require_provider_narratives' => true,
 'require_overall_feedback' => true,
 'allow_provider_completion' => true,
 'response_validator' => app(DetailedFeedbackReviewService::class)->providerResponseValidator($session),
 'timeout_seconds' => (int) RuntimeConfiguration::get('services.ai_feedback_finalization.timeout_seconds', 'AI_FEEDBACK_FINALIZATION_TIMEOUT', $defaultFinalizationTimeout),
 'deadline_seconds' => (int) RuntimeConfiguration::get('services.ai_feedback_finalization.deadline_seconds', 'AI_FEEDBACK_FINALIZATION_DEADLINE_SECONDS', $defaultFinalizationDeadline),
 'max_attempts' => (int) RuntimeConfiguration::get('services.ai_feedback_finalization.max_attempts', 'AI_FEEDBACK_FINALIZATION_ATTEMPTS', 2),
 'http_attempts' => (int) RuntimeConfiguration::get('services.ai_feedback_finalization.http_attempts', 'AI_FEEDBACK_FINALIZATION_HTTP_ATTEMPTS', 2),
 'retry_delay_ms' => (int) RuntimeConfiguration::get('services.ai_feedback_finalization.retry_delay_ms', 'AI_FEEDBACK_FINALIZATION_RETRY_DELAY_MS', 250),
 ]
 );
 }

 private function learningGameFeedback(GameLevel $gameLevel, array $sessionData, array $answersData): array
 {
 $perQuestion = collect($answersData)
 ->map(fn (array $answer) => $this->scoreLearningGameAnswer($answer, $gameLevel, $sessionData))
 ->values()
 ->all();

 $overall = (int) round(collect($perQuestion)->avg('score')?? 0);
 $starItems = collect($perQuestion)->filter(fn (array $item): bool => (bool) ($item['star_applicable']?? false));
 $starScore = (int) round($starItems->avg('star_method_score')?? 0);
 $lowestArea = $this->lowestGameScoreArea($perQuestion);

 return [
 'per_question_feedback' => $perQuestion,
 'session_feedback' => [
 'overall_readiness_score' => $overall,
 'star_method_score' => $starScore,
 'overall_summary' => ($overall >= 70? 'Across the challenge answers, the responses had enough structure and useful detail to show progress.': 'Across the challenge answers, there was enough material to review, but the answers need stronger detail.').' The next focus is '.$lowestArea.'.',
 'strengths' => $overall >= 70? 'Your challenge answers had enough structure and useful detail to show progress.': 'You sent answers for the challenge, so there was material to review.',
 'weaknesses' => 'The main area to improve is '.$lowestArea.'.',
 'improvement_suggestions' => $gameLevel->retry_hint?: 'Answer each prompt directly, add your own action, and end with a clear result or lesson.',
 ],
 ];
 }

 private function scoreLearningGameAnswer(array $answer, GameLevel $gameLevel, array $sessionData): array
 {
 $answerText = trim((string) ($answer['answer']?? ''));
 $questionText = (string) ($answer['question']?? '');
 $isSkipped = (bool) ($answer['is_skipped']?? false) || $answerText === '' || $answerText === '(Skipped or no answer)';
 $questionExcerpt = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $questionText), 0, 180));
 $starApplicable = $this->gameStarIsApplicable($answer, $gameLevel);

 if ($isSkipped) {
 return [
 'id' => $answer['id']?? null,
 'score' => 0,
 'clarity_score' => 0,
 'relevance_score' => 0,
 'grammar_score' => 0,
 'professionalism_score' => 0,
 'star_applicable' => $starApplicable,
 'star_method_score' => 0,
 'ai_feedback' => 'The challenge question "'.$questionExcerpt.'" was skipped, so there was no answer to check.',
 'better_sample_answer' => '',
 'follow_up_question' => 'What true example or direct answer could you use for "'.$questionExcerpt.'"?',
 'evidence_quotes' => [],
 'missing_evidence' => ['No answer was sent for the question "'.$questionExcerpt.'".'],
 'evaluation_source' => 'deterministic_game_rubric',
 'answer_alignment' => 'skipped',
 'is_skipped' => true,
 'is_too_short' => false,
 ];
 }

 $wordCount = TranscriptService::wordCount($answerText);
 $sentenceCount = max(1, preg_match_all('/[.!?]+/', $answerText)?: 1);
 $fillerCount = preg_match_all('/\b(um|uh|like|you know|basically|actually|literally|sort of|kind of)\b/i', $answerText)?: 0;
 $fillerPenalty = min(18, $fillerCount * 4);
 $bannedHits = $this->gameBannedWordHits($answerText, (string) ($gameLevel->banned_words?? ''));

 $criteriaScore = $this->gameCriteriaScore($answerText, $gameLevel->guidance_checklist?? []);
 $starScore = $starApplicable? $this->gameStarScore($answerText): 0;
 $keywordScore = $this->gameKeywordOverlapScore($answerText, implode(' ', array_filter([
 $questionText,
 $gameLevel->skill_focus,
 $gameLevel->learning_objective,
 $gameLevel->success_criteria,
 ])));

 $clarity = $this->clampInt(
 25
 + min(38, $wordCount * 1.6)
 + ($sentenceCount >= 2? 10: 0)
 + (preg_match('/\b(first|then|because|therefore|so|finally|result|outcome)\b/i', $answerText)? 8: 0)
 - ($wordCount < 15? 14: 0)
 - $fillerPenalty,
 0,
 100
 );

 $relevance = $this->clampInt(
 25
 + $keywordScore
 + round($criteriaScore * 0.32)
 + ($wordCount >= 25? 10: 0)
 - (count($bannedHits) > 0? 8: 0),
 0,
 100
 );

 $grammar = $this->clampInt(
 45
 + min(30, $wordCount)
 + $this->gameGrammarFormattingBonus($answerText, $answer)
 - $fillerPenalty
 - ($this->hasRepeatedAdjacentWords($answerText)? 10: 0),
 0,
 100
 );

 $professionalism = $this->clampInt(
 72
 + ($wordCount >= 30? 8: 0)
 + $this->gameTargetToneBonus($answerText, (string) ($gameLevel->target_tone?? ''))
 - $fillerPenalty
 - (count($bannedHits) * 14)
 - ($wordCount < 12? 18: 0),
 0,
 100
 );

 $gameStructure = $starApplicable? max($criteriaScore, $starScore): $criteriaScore;
 $score = $this->clampInt(
 round(($clarity * 0.24) + ($relevance * 0.34) + ($grammar * 0.14) + ($professionalism * 0.14) + ($gameStructure * 0.14)),
 0,
 100
 );

 $answerExcerpt = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $answerText), 0, 220));
 $alignment = match (true) {
 $wordCount < 10 => 'insufficient_evidence',
 $relevance >= 75 => 'directly_addressed',
 $relevance >= 50 => 'partially_addressed',
 default => 'not_addressed',
 };
 $alignmentSentence = match ($alignment) {
 'directly_addressed' => 'answered the question directly',
 'partially_addressed' => 'answered part of the question',
 'not_addressed' => 'did not clearly answer the question',
 default => 'was too short to check',
 };
 $feedbackParts = [
 'For the challenge question "'.$questionExcerpt.'", the answer '.$alignmentSentence.'. The answer text checked was: "'.$answerExcerpt.'".',
 ];
 $missingEvidence = [];
 if ($criteriaScore < 70) {
 $feedbackParts[] = 'The answer did not show enough of this level\'s checklist yet.';
 $missingEvidence[] = 'The answer did not show enough of the level checklist for "'.$questionExcerpt.'".';
 }
 if ($starScore < 70 && $starApplicable) {
 $feedbackParts[] = 'Use Situation, Task, Action, and Result more completely.';
 $missingEvidence[] = 'The answer did not include complete Situation, Task, Action, and Result details for this prompt.';
 }
 if ($relevance < 75) {
 $missingEvidence[] = 'The answer did not fully address the main focus of "'.$questionExcerpt.'".';
 }
 if (count($bannedHits) > 0) {
 $feedbackParts[] = 'Avoid banned words or phrases: '.implode(', ', $bannedHits).'.';
 }

 return [
 'id' => $answer['id']?? null,
 'score' => $score,
 'clarity_score' => $clarity,
 'relevance_score' => $relevance,
 'grammar_score' => $grammar,
 'professionalism_score' => $professionalism,
 'star_applicable' => $starApplicable,
 'star_method_score' => $starScore,
 'ai_feedback' => AIService::plainUserFeedbackText(
 implode(' ', $feedbackParts),
 [$questionExcerpt, $answerExcerpt]
 ),
 'better_sample_answer' => (function () use ($answerText, $answer, $questionText, $gameLevel): string {
 $assessment = app(TrustworthyAssessmentService::class);
 $questionContext = [
 'question_text' => $questionText,
 'question_type' => $answer['question_type']?? null,
 'expected_guide' => implode(' ', array_filter([
 $gameLevel->learning_objective,
 $gameLevel->success_criteria,
 ])),
 'mapped_skills' => array_filter([(string) ($gameLevel->skill_focus?? '')]),
 ];

 return $assessment->groundedRevisionTemplate(
 $answerText,
 $assessment->answerEvidence($answerText, null, $questionContext)
 );
 })(),
 'follow_up_question' => $starApplicable && $starScore < 70? 'For "'.$questionExcerpt.'", which missing STAR detail can you add using only true facts?': 'What true detail would make your response to "'.$questionExcerpt.'" more direct and complete?',
 'evidence_quotes' => [$answerExcerpt],
 'missing_evidence' => array_values(array_unique($missingEvidence)),
 'evaluation_source' => 'deterministic_game_rubric',
 'answer_alignment' => $alignment,
 'is_skipped' => false,
 'is_too_short' => $wordCount < 10,
 ];
 }

 private function lowestGameScoreArea(array $perQuestion): string
 {
 $averages = [
 'clarity' => collect($perQuestion)->avg('clarity_score')?? 0,
 'relevance' => collect($perQuestion)->avg('relevance_score')?? 0,
 'grammar' => collect($perQuestion)->avg('grammar_score')?? 0,
 'professionalism' => collect($perQuestion)->avg('professionalism_score')?? 0,
 ];
 $starItems = collect($perQuestion)->filter(fn (array $item): bool => (bool) ($item['star_applicable']?? false));
 if ($starItems->isNotEmpty()) {
 $averages['STAR structure'] = $starItems->avg('star_method_score')?? 0;
 }

 asort($averages);

 return (string) array_key_first($averages);
 }

 private function gameCriteriaScore(string $answerText, array $criteria): int
 {
 $criteria = array_values(array_filter($criteria));
 if ($criteria === []) {
 return $this->gameStarScore($answerText);
 }

 $scores = [];
 foreach ($criteria as $criterion) {
 $keywords = $this->gameKeywords((string) $criterion);
 if ($keywords === []) {
 continue;
 }

 $matched = 0;
 foreach ($keywords as $keyword) {
 if (preg_match('/\b'.preg_quote($keyword, '/').'\w*\b/i', $answerText)) {
 $matched++;
 }
 }

 $scores[] = min(100, (int) round(($matched / max(1, count($keywords))) * 100));
 }

 return $scores === []? 0: $this->clampInt(array_sum($scores) / count($scores), 0, 100);
 }

 private function gameKeywordOverlapScore(string $answerText, string $referenceText): int
 {
 $answerKeywords = $this->gameKeywords($answerText);
 $referenceKeywords = $this->gameKeywords($referenceText);

 if ($referenceKeywords === []) {
 return min(35, TranscriptService::wordCount($answerText));
 }

 $matched = count(array_intersect($answerKeywords, $referenceKeywords));

 return $this->clampInt(($matched / max(1, count($referenceKeywords))) * 55, 0, 55);
 }

 private function gameKeywords(string $text): array
 {
 $stopWords = [
 'about', 'after', 'again', 'also', 'answer', 'because', 'before', 'being', 'could', 'during',
 'their', 'there', 'these', 'those', 'through', 'using', 'what', 'when', 'where', 'which',
 'while', 'with', 'would', 'your', 'youre', 'challenge', 'level', 'interview',
 ];

 preg_match_all('/[a-zA-Z][a-zA-Z\-]{3,}/', Str::lower($text), $matches);

 return array_values(array_unique(array_diff($matches[0]?? [], $stopWords)));
 }

 private function gameStarIsApplicable(array $answer, GameLevel $gameLevel): bool
 {
 return QuestionIntentService::starApplicable([
 'question' => $answer['question']?? '',
 'question_type' => $answer['question_type']?? null,
 'expected_guide' => implode(' ', array_filter([
 $gameLevel->learning_objective,
 $gameLevel->success_criteria,
 ])),
 'mapped_skills' => array_filter([(string) ($gameLevel->skill_focus?? '')]),
 ]);
 }

 private function gameStarScore(string $answerText): int
 {
 $signals = 0;
 $signals += preg_match('/\b(situation|context|background|when|while|during)\b/i', $answerText)? 1: 0;
 $signals += preg_match('/\b(task|responsibility|goal|needed|objective|role)\b/i', $answerText)? 1: 0;
 $signals += preg_match('/\b(action|built|created|led|implemented|organized|managed|resolved|improved|coordinated|decided)\b/i', $answerText)? 1: 0;
 $signals += preg_match('/\b(result|outcome|impact|increased|reduced|improved|achieved|delivered|\d+%?|\bpercent\b)\b/i', $answerText)? 1: 0;

 return $signals * 25;
 }

 private function gameBannedWordHits(string $answerText, string $bannedWords): array
 {
 $words = preg_split('/[,;\n]+/', $bannedWords, -1, PREG_SPLIT_NO_EMPTY)?: [];
 $hits = [];

 foreach ($words as $word) {
 $word = trim($word);
 if ($word!== '' && preg_match('/\b'.preg_quote($word, '/').'\b/i', $answerText)) {
 $hits[] = $word;
 }
 }

 return array_values(array_unique($hits));
 }

 private function starAnalysisFromFeedback(InterviewAnswer $answer, array $feedback): array
 {
 $answer->loadMissing('question');

 $question = $answer->question;
 $questionUsesStar = $this->questionUsesStarProgress($question);
 $providerStarApplicable = array_key_exists('star_applicable', $feedback)? (bool) $feedback['star_applicable']: null;
 $starApplicable = $providerStarApplicable === true || $questionUsesStar;
 $isSkipped = (bool) ($feedback['is_skipped']?? $answer->is_skipped?? false);
 $isTooShort = (bool) ($feedback['is_too_short']?? false);

 if (! $starApplicable || $isSkipped || $isTooShort) {
 return [
 'applicable' => false,
 'score' => 0,
 'source' => 'feedback_finalization',
 ];
 }

 $answerText = $this->answerContentForAssessment($answer);
 $score = $this->scoreValue($feedback['star_method_score']?? 0);
 $parts = $this->starPartsFromAnswerText($answerText);

 if (array_key_exists('has_personal_action', $feedback)) {
 $parts['action'] = (bool) $feedback['has_personal_action'];
 }
 if (array_key_exists('has_result', $feedback)) {
 $parts['result'] = (bool) $feedback['has_result'];
 }

 foreach ($this->starPartsFromScore($score) as $part => $present) {
 $parts[$part] = $parts[$part] || $present;
 }

 return array_merge([
 'applicable' => true,
 'score' => $score,
 'suggestion' => $this->starAnalysisSuggestion($feedback, $parts),
 'source' => 'feedback_finalization',
 ], $parts);
 }

 private function questionUsesStarProgress(?Question $question): bool
 {
 if (! $question) {
 return false;
 }

 $intent = QuestionIntentService::classify([
 'question' => $question->question_text?? '',
 'question_type' => $question->type?? null,
 'expected_guide' => $question->expected_guide?? '',
 'mapped_skills' => is_array($question->mapped_skills)? $question->mapped_skills: [],
 ]);

 return in_array($intent, ['behavioral', 'situational'], true);
 }

 private function starPartsFromAnswerText(string $answerText): array
 {
 return [
 'situation' => preg_match('/\b(?:situation|context|background|when|while|during|previously|last|once|one time|there was|we had|i had|at my|in my|in our)\b/iu', $answerText) === 1,
 'task' => preg_match('/\b(?:task|responsibility|responsible|goal|needed|objective|role|assigned|had to|i needed|we needed|my job|my duty)\b/iu', $answerText) === 1,
 'action' => preg_match('/\b(?:i|we)\s+(?:personally\s+)?(?:handled|helped|explained|created|built|led|managed|solved|supported|listened|confirmed|coordinated|organized|implemented|used|worked|communicated|resolved|assisted|improved|decided|checked|prepared|delivered)\b/iu', $answerText) === 1
 || preg_match('/\b(?:action|step|steps|approach)\b/iu', $answerText) === 1,
 'result' => preg_match('/\b(?:result|outcome|impact|as a result|this led to|which led to|resolved|completed|passed|saved|received|achieved|learned|faster|slower|improved|increased|reduced|\d+(?:\.\d+)?%?|\d+\s*(?:hours?|days?|minutes?|customers?|tickets?|calls?|tasks?))\b/iu', $answerText) === 1,
 ];
 }

 private function starPartsFromScore(int $score): array
 {
 $score = $this->scoreValue($score);

 return [
 'situation' => $score >= 25,
 'task' => $score >= 50,
 'action' => $score >= 65,
 'result' => $score >= 85,
 ];
 }

 private function starAnalysisSuggestion(array $feedback, array $parts): string
 {
 foreach ((array) ($feedback['missing_evidence']?? []) as $missing) {
 if (is_scalar($missing) && trim((string) $missing)!== '') {
 return Str::limit(trim((string) $missing), 160, '');
 }
 }

 if (! empty($feedback['follow_up_question']) && is_scalar($feedback['follow_up_question'])) {
 return Str::limit(trim((string) $feedback['follow_up_question']), 160, '');
 }

 foreach ([
 'situation' => 'Add the situation first so the listener understands the context.',
 'task' => 'Name your responsibility or goal before explaining the work.',
 'action' => 'Explain the action you personally took.',
 'result' => 'End with a true result, outcome, lesson, or confirmation step.',
 ] as $part => $suggestion) {
 if (empty($parts[$part])) {
 return $suggestion;
 }
 }

 return 'Keep the STAR flow and make the result specific when the question allows it.';
 }

 private function gameTargetToneBonus(string $answerText, string $tone): int
 {
 $tone = Str::lower(trim($tone));
 if ($tone === '') {
 return 0;
 }

 return match (true) {
 str_contains($tone, 'confident') => preg_match('/\b(I led|I built|I decided|I improved|I delivered|I can|I will)\b/i', $answerText)? 8: -6,
 str_contains($tone, 'empathetic') => preg_match('/\b(team|customer|stakeholder|listen|support|understand)\b/i', $answerText)? 8: -6,
 str_contains($tone, 'professional') => preg_match('/\b(collaborated|prioritized|communicated|resolved|delivered)\b/i', $answerText)? 8: -4,
 default => 0,
 };
 }

 private function gameGrammarFormattingBonus(string $answerText, array $answer): int
 {
 // Typed casing and terminal punctuation are scoreable. ASR formatting is
 // provider-controlled. Eight is the midpoint of the observable typed range
 // (0-16), so provider formatting gets neither minimum nor maximum credit.
 if ($this->gameAnswerUsesAsrFormatting($answer)) {
 return 8;
 }

 return (preg_match('/^\p{Lu}/u', $answerText)? 8: 0)
 + (preg_match('/[.!?]$/u', $answerText)? 8: 0);
 }

 private function gameAnswerUsesAsrFormatting(array $answer): bool
 {
 if (array_key_exists('uses_asr_transcript', $answer)) {
 return filter_var($answer['uses_asr_transcript'], FILTER_VALIDATE_BOOLEAN);
 }

 $mode = $this->normalizeResponseMode($answer['response_mode']?? 'text');
 if ($mode === 'voice') {
 return true;
 }

 return $mode === 'hybrid' && (int) ($answer['voice_duration']?? 0) > 0;
 }

 private function hasRepeatedAdjacentWords(string $text): bool
 {
 return (bool) preg_match('/\b(\w+)\s+\1\b/i', $text);
 }

 private function questionForSession($questionId, InterviewSession $session):?Question
 {
 return Question::where('id', $questionId)
 ->where(function ($query) use ($session) {
 $query->where('interview_session_id', $session->id)
 ->orWhere(function ($query) use ($session) {
 $query->whereNull('interview_session_id')
 ->where('category_id', $session->category_id)
 ->where('status', 'active');
 });
 })
 ->first();
 }

 private function scoreValue($score): int
 {
 if (! is_numeric($score)) {
 return 0;
 }

 return max(0, min(100, (int) round($score)));
 }

 private function answerTextForFeedback(InterviewAnswer $answer): string
 {
 if ((bool) ($answer->is_skipped?? false)) {
 return '(Skipped or no answer)';
 }

 $answerText = $this->answerContentForAssessment($answer);
 if ($answerText!== '') {
 return $answerText;
 }

 if ($this->answerHasStoredVoiceRecording($answer)) {
 return '[Voice answer saved for playback. Automatic transcription was unavailable, so text-based AI feedback is limited.]';
 }

 return '';
 }

 private function interviewAnswerTurnSignature(InterviewAnswer $answer): string
 {
 return hash('sha256', serialize([
 $this->normalizeResponseMode($answer->response_mode?? 'text'),
 $this->answerTextForFeedback($answer),
 (bool) ($answer->is_skipped?? false),
 (bool) ($answer->timed_out?? false),
 ]));
 }

 private function answerContentForAssessment(InterviewAnswer $answer): string
 {
 $deliveryTranscript = trim((string) ($answer->delivery_transcript?? ''));
 if ($this->normalizeResponseMode($answer->response_mode?? 'text') === 'voice') {
 return $deliveryTranscript;
 }

 $answerText = trim((string) ($answer->answer_text?? ''));
 if ($answerText!== '') {
 return $answerText;
 }

 return $deliveryTranscript;
 }

 private function answerContentUsesAsrFormatting(InterviewAnswer $answer): bool
 {
 $mode = $this->normalizeResponseMode($answer->response_mode?? 'text');
 if ($mode === 'voice') {
 return true;
 }

 if ($mode !== 'hybrid') {
 return false;
 }

 $answerText = trim((string) ($answer->answer_text?? ''));
 $deliveryTranscript = trim((string) ($answer->delivery_transcript?? ''));

 if ($deliveryTranscript!== '' && $answerText === $deliveryTranscript) {
 return true;
 }

 return $answerText === ''
 && ($deliveryTranscript!== '' || $this->answerHasStoredVoiceRecording($answer));
 }

 private function answerHasStoredVoiceRecording(InterviewAnswer $answer): bool
 {
 return trim((string) ($answer->voice_recording_path?? ''))!== '';
 }

 public function voiceRecording(InterviewAnswer $answer)
 {
 if (! Auth::check()) {
 abort(403);
 }

 $this->ensureInterviewRuntimeSchema();

 $answer->loadMissing('interviewSession');
 $session = $answer->interviewSession;
 abort_unless($session && (int) $session->user_id === (int) Auth::id(), 403);

 $disk = (string) ($answer->voice_recording_disk?: 'local');
 $path = trim((string) ($answer->voice_recording_path?: ''));
 abort_unless($disk === 'local' && $path!== '', 404, 'Voice recording metadata was not found.');

 $storage = Storage::disk($disk);
 abort_unless($storage->exists($path), 404, 'Voice recording file was not found.');

 $mimeType = $this->safeStoredVoiceRecordingMimeType($answer->voice_recording_mime_type);
 $fileName = 'voice-answer-'.$answer->id.'.'.$this->voiceRecordingExtensionForMimeType($mimeType);

 return $this->voiceRecordingFileResponse($storage->path($path), $mimeType, $fileName, (int) $storage->size($path));
 }

 private function safeStoredVoiceRecordingMimeType(mixed $mimeType): string
 {
 $mimeType = strtolower(trim((string) $mimeType));

 return in_array($mimeType, explode(',', self::VOICE_RECORDING_MIME_TYPES), true)? $this->normalizeStoredVoiceRecordingMimeType($mimeType): 'audio/webm';
 }

 private function voiceRecordingExtensionForMimeType(string $mimeType): string
 {
 return match ($this->safeStoredVoiceRecordingMimeType($mimeType)) {
 'audio/mp4', 'audio/m4a', 'audio/x-m4a', 'video/mp4' => 'm4a',
 'audio/mpeg', 'audio/mpga' => 'mp3',
 'audio/wav', 'audio/x-wav' => 'wav',
 'audio/ogg' => 'ogg',
 default => 'webm',
 };
 }

 private function voiceRecordingFileResponse(string $absolutePath, string $mimeType, string $fileName,?int $knownFileSize = null)
 {
 $fileSize = $knownFileSize?: filesize($absolutePath);
 abort_unless(is_int($fileSize) && $fileSize > 0, 404, 'Voice recording file is empty.');

 $start = 0;
 $end = $fileSize - 1;
 $status = 200;
 $range = request()->headers->get('Range');

 if (is_string($range) && preg_match('/bytes=(\d*)-(\d*)/i', $range, $matches)) {
 $requestedStart = $matches[1]!== ''? (int) $matches[1]: null;
 $requestedEnd = $matches[2]!== ''? (int) $matches[2]: null;

 if ($requestedStart!== null && $requestedStart >= $fileSize) {
 return response('', 416, [
 'Content-Range' => 'bytes */'.$fileSize,
 'Accept-Ranges' => 'bytes',
 ]);
 }

 if ($requestedStart === null && $requestedEnd!== null) {
 $start = max(0, $fileSize - $requestedEnd);
 } else {
 $start = max(0, $requestedStart?? 0);
 }

 $end = $requestedEnd!== null? min($fileSize - 1, max($start, $requestedEnd)): $fileSize - 1;
 $status = 206;
 }

 $length = $end - $start + 1;
 $headers = [
 'Content-Type' => $mimeType,
 'Content-Length' => (string) $length,
 'Accept-Ranges' => 'bytes',
 'Cache-Control' => 'private, no-store, max-age=0',
 'Content-Disposition' => 'inline; filename="'.$this->safeInlineFileName($fileName).'"',
 ];

 if ($status === 206) {
 $headers['Content-Range'] = "bytes {$start}-{$end}/{$fileSize}";
 }

 return response()->stream($this->streamFileRange($absolutePath, $start, $length), $status, $headers);
 }

 private function safeInlineFileName(string $fileName): string
 {
 return str_replace(['\\', '"', "\r", "\n"], ['_', '', '', ''], $fileName);
 }

 private function streamFileRange(string $absolutePath, int $start, int $length): \Closure
 {
 return static function () use ($absolutePath, $start, $length): void {
 $handle = fopen($absolutePath, 'rb');
 if (! $handle) {
 return;
 }

 try {
 fseek($handle, $start);
 $remaining = $length;

 while ($remaining > 0 &&! feof($handle)) {
 $chunk = fread($handle, min(8192, $remaining));
 if ($chunk === false || $chunk === '') {
 break;
 }

 echo $chunk;
 $remaining -= strlen($chunk);
 }
 } finally {
 fclose($handle);
 }
 };
 }

 public function review($id)
 {
 InterviewSession::where('user_id', Auth::id())->whereKey($id)->firstOrFail();

 return redirect()->route('user.review', $id);
 }
}
