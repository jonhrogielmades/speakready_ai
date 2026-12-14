<?php

require __DIR__.'/cohort.php';

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminModuleContentController;
use App\Http\Controllers\AdminAccountController;
use App\Http\Controllers\AdminSessionController;
use App\Http\Controllers\AdminSettingController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\InterviewController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\RecoveryEmailVerificationController;
use App\Http\Controllers\TermsAcceptanceController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserMissionController;
use App\Models\Category;
use App\Services\QuestionDatasetProvider;
use App\Support\InterviewAnswerSchema;
use App\Support\InterviewSessionSchema;
use App\Support\InterviewScope;
use App\Support\QuestionSchema;
use App\Support\ScoreSchema;
use App\Support\SystemSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

Route::get('/', function () {
    $legacyAuthMode = request('auth_modal');
    if (in_array($legacyAuthMode, ['login', 'signup', 'register'], true)) {
        $routeName = in_array($legacyAuthMode, ['signup', 'register'], true) ? 'register' : 'login';
        $query = array_merge(sr_layout_query(request()), array_filter([
            'auth_alert' => request('auth_alert'),
        ]));

        return redirect()->route($routeName, $query);
    }

    try {
        if (Auth::check()) {
            if (Auth::user()->is_admin) {
                return redirect()->route('admin.dashboard', sr_layout_query(request()));
            }

            return redirect()->route('dashboard', sr_layout_query(request()));
        }
    } catch (\Throwable) {
        // Keep the public landing page available when the local database is offline.
        try {
            Auth::logout();
        } catch (\Throwable) {
            //
        }
    }

    return mobile_view('welcome');
});

// Auth Routes
Route::middleware('guest')->group(function () {
    Route::get('/login', fn () => mobile_view('auth.login'))->name('login');
    Route::get('/register', fn () => mobile_view('auth.register'))->name('register');
});
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth')->name('register.submit');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth')->name('login.submit');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('throttle:auth')->name('logout');
Route::post('/request-reactivation', [AuthController::class, 'requestReactivation'])->middleware('throttle:auth')->name('request.reactivation');
Route::get('/forgot-password', [AuthController::class, 'showForgotPasswordForm'])->middleware('guest')->name('password.request');
Route::post('/forgot-password/send-code', [AuthController::class, 'sendRecoveryCode'])->middleware(['guest', 'throttle:auth'])->name('password.recovery.send');
Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->middleware(['guest', 'throttle:auth'])->name('password.email');
Route::post('/forgot-password/reset', [AuthController::class, 'resetWithRecoveryCode'])->middleware(['guest', 'throttle:auth'])->name('password.recovery.reset');
Route::get('/reset-password/{token}', [AuthController::class, 'showResetPasswordForm'])->middleware('guest')->name('password.reset');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware(['guest', 'throttle:auth'])->name('password.update');

Route::get('/auth/google', [AuthController::class, 'redirectToGoogle'])->name('auth.google');
Route::get('/auth/google/login', [AuthController::class, 'redirectToGoogle'])->name('auth.google.login');
Route::get('/auth/google/register', [AuthController::class, 'redirectToGoogle'])->name('auth.google.register');
Route::get('/auth/google/callback', [AuthController::class, 'handleGoogleCallback'])->name('auth.google.callback');

Route::get('/email/verify/{id}/{hash}', [RecoveryEmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::middleware('auth')->group(function () {
    Route::post('/email/verification-notification', [RecoveryEmailVerificationController::class, 'send'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
});

// Contact Form Route
Route::post('/contact/send', [ContactController::class, 'send'])->middleware('throttle:contact')->name('contact.send');
Route::post('/newsletter/subscribe', [ContactController::class, 'subscribe'])
    ->middleware('throttle:6,1')
    ->name('newsletter.subscribe');
Route::get('/newsletter/confirm/{token}', [ContactController::class, 'confirmNewsletter'])
    ->middleware('throttle:6,1')
    ->name('newsletter.confirm');

// Public Legal Routes
Route::get('/privacy-policy', [LegalPageController::class, 'privacy'])->name('legal.privacy');
Route::get('/terms-of-service', [LegalPageController::class, 'terms'])->name('legal.terms');
Route::get('/security', [LegalPageController::class, 'security'])->name('legal.security');
Route::get('/cookie-preferences', [LegalPageController::class, 'cookies'])->name('legal.cookies');

// User Routes
Route::middleware(['auth', 'user', 'auth.session'])->group(function () {
    Route::get('/terms-and-conditions', [TermsAcceptanceController::class, 'show'])->name('terms.acceptance.show');
    Route::post('/terms-and-conditions', [TermsAcceptanceController::class, 'store'])->name('terms.acceptance.store');

    Route::get('/dashboard', [UserController::class, 'dashboard'])->name('dashboard');

    Route::get('/interview/setup', function () {
        if (! SystemSettings::userCan('view_interview_content')) {
            return redirect()->route('dashboard')->with('error', 'Interview content is currently disabled by the administrator.');
        }

        $ensureInterviewSetupSchema = static function (): void {
            if (! app()->runningUnitTests() && Cache::get('interview_setup.schema_verified.v1')) {
                return;
            }

            InterviewSessionSchema::ensure();
            QuestionSchema::ensure();
            InterviewAnswerSchema::ensure();
            ScoreSchema::ensure();

            if (! app()->runningUnitTests()) {
                Cache::put('interview_setup.schema_verified.v1', true, now()->addHours(6));
            }
        };

        $ensureInterviewSetupSchema();

        $loadCategories = static fn () => Category::where('status', 'active')
                ->where('type', 'core')
                ->select(['id', 'title', 'status', 'type', 'sort_order'])
                ->orderBy('sort_order')
                ->orderBy('title')
                ->get()
                ->filter(fn ($category): bool => InterviewScope::isSupportedCoreCategory($category))
                ->values();

        $categories = Schema::hasTable('categories')
            ? (app()->runningUnitTests()
                ? $loadCategories()
                : Cache::remember(Category::INTERVIEW_SETUP_CACHE_KEY, now()->addMinutes(5), $loadCategories))
            : collect();
        $sourceDatasets = QuestionDatasetProvider::all();
        $targetScopes = config('speakready_scope');
        $targetScopes['job_positions'] = QuestionDatasetProvider::targetPositionOptionGroups($sourceDatasets);

        return mobile_view('interview.setup', compact('categories', 'sourceDatasets', 'targetScopes'));
    })->name('interview.setup');

    Route::get('/interview/session', function () {
        InterviewSessionSchema::ensure();
        QuestionSchema::ensure();
        InterviewAnswerSchema::ensure();
        ScoreSchema::ensure();

        $activeInterviewId = session('active_interview_id');

        if (! $activeInterviewId) {
            return redirect()
                ->route('interview.setup')
                ->with('message', 'Start an interview session first.');
        }

        $activeSession = \App\Models\InterviewSession::where('user_id', Auth::id())
            ->where('status', 'in_progress')
            ->find($activeInterviewId);

        if (! $activeSession) {
            session()->forget(['active_interview_id', 'active_interview_provider', 'active_interview_context']);

            return redirect()
                ->route('interview.setup')
                ->with('message', 'Your interview session is no longer active.');
        }

        return mobile_view('interview.session');
    })->name('interview.session');

    Route::post('/interview/suggest-roles', [InterviewController::class, 'suggestRoles'])->middleware('throttle:ai-expensive')->name('interview.suggestRoles');
    Route::post('/interview/start', [InterviewController::class, 'start'])->middleware('throttle:ai-expensive')->name('interview.start');
    Route::post('/interview/answer', [InterviewController::class, 'answer'])->middleware('throttle:ai')->name('interview.answer');
    Route::post('/interview/chat-reply', [InterviewController::class, 'chatReply'])->middleware('throttle:ai')->name('interview.chatReply');
    Route::post('/interview/coach-answer', [InterviewController::class, 'coachAnswer'])->middleware('throttle:ai')->name('interview.coachAnswer');
    Route::post('/interview/closing', [InterviewController::class, 'closing'])->middleware('throttle:ai')->name('interview.closing');
    Route::post('/interview/speech', [InterviewController::class, 'speech'])->middleware('throttle:ai')->name('interview.speech');
    Route::post('/interview/avatar-voice-preview', [InterviewController::class, 'avatarVoicePreview'])
        ->middleware('throttle:12,1')
        ->name('interview.avatarVoicePreview');
    Route::post('/interview/transcribe', [InterviewController::class, 'transcribe'])
        ->middleware('throttle:ai-transcribe')
        ->name('interview.transcribe');
    Route::post('/interview/save-state', [InterviewController::class, 'saveSessionState'])->name('interview.saveState');
    Route::post('/interview/finish', [InterviewController::class, 'finish'])->middleware('throttle:ai-expensive')->name('interview.finish');
    Route::post('/interview/abort', [InterviewController::class, 'abortSession'])->name('interview.abort');
    Route::get('/interview/{id}/review', [InterviewController::class, 'review'])->name('interview.review');
    Route::post('/interview/answers/{answer}/star-self-assessment', [\App\Http\Controllers\InterviewStarSelfAssessmentController::class, 'update'])->name('interview.answer.starSelfAssessment');
    Route::get('/interview/answers/{answer}/voice-recording', [InterviewController::class, 'voiceRecording'])->name('interview.answer.voiceRecording');
    Route::get('/interview/review-invitations', [\App\Http\Controllers\InterviewHumanReviewController::class, 'inbox'])->name('interview.human-review.inbox');
    Route::get('/interview/review-invitations/{invite}', [\App\Http\Controllers\InterviewHumanReviewController::class, 'reviewInvite'])->name('interview.human-review.invite');
    Route::post('/interview/review-invitations/{invite}/videos/{video}/feedback', [\App\Http\Controllers\InterviewHumanReviewController::class, 'storeFeedback'])->name('interview.human-review.feedback');
    Route::get('/interview/review-videos/{video}', [\App\Http\Controllers\InterviewHumanReviewController::class, 'streamVideo'])->name('interview.human-review.video');
    Route::delete('/interview/review-videos/{video}', [\App\Http\Controllers\InterviewHumanReviewController::class, 'deleteVideo'])->name('interview.human-review.video.delete');
    Route::get('/interview/sessions/{session}/human-review', [\App\Http\Controllers\InterviewHumanReviewController::class, 'ownerDashboard'])->name('interview.human-review.owner');
    Route::post('/interview/sessions/{session}/questions/{question}/review-video', [\App\Http\Controllers\InterviewHumanReviewController::class, 'uploadVideo'])->whereNumber('question')->middleware('throttle:12,1')->name('interview.human-review.video.upload');
    Route::post('/interview/sessions/{session}/human-review/invite', [\App\Http\Controllers\InterviewHumanReviewController::class, 'invite'])->middleware('throttle:12,1')->name('interview.human-review.invite.store');
    Route::post('/interview/review-invitations/{invite}/revoke', [\App\Http\Controllers\InterviewHumanReviewController::class, 'revoke'])->name('interview.human-review.invite.revoke');
    Route::post('/interview/answers/{answer}/retry', [InterviewController::class, 'retryAnswer'])->middleware('throttle:ai-expensive')->name('interview.answer.retry');

    // User Side Features
    Route::get('/account', [UserController::class, 'account'])->name('user.account');
    Route::post('/language', [UserController::class, 'updateLanguage'])->name('user.language.update');
    Route::post('/language/translate', [UserController::class, 'translateLanguage'])->middleware('throttle:ai-translation')->name('user.language.translate');
    Route::post('/onboarding/progress', [UserController::class, 'updateOnboardingProgress'])->name('user.onboarding.progress');
    Route::post('/onboarding/personalization', [UserController::class, 'updateOnboardingPersonalization'])->name('user.onboarding.personalization');
    Route::post('/onboarding/speech', [UserController::class, 'onboardingSpeech'])->middleware('throttle:ai-voice')->name('user.onboarding.speech');
    Route::post('/account/profile', [UserController::class, 'updateProfile'])->middleware('throttle:30,1')->name('user.account.profile');
    Route::post('/account/password', [UserController::class, 'updatePassword'])->middleware('throttle:auth')->name('user.account.password');
    Route::post('/account/recovery-code', [UserController::class, 'rotateRecoveryCode'])->middleware('throttle:auth')->name('user.account.recovery-code');
    Route::post('/account/recovery-code/acknowledge', [UserController::class, 'acknowledgeRecoveryCode'])->name('user.account.recovery-code.acknowledge');
    Route::post('/account/delete', [UserController::class, 'deleteAccount'])->middleware('throttle:auth')->name('user.account.delete');
    Route::post('/account/delete/google', [AuthController::class, 'redirectToGoogleAccountDeletion'])->middleware('throttle:auth')->name('user.account.delete.google');

    Route::get('/notifications', [UserController::class, 'notifications'])->name('user.notifications');
    Route::get('/notifications/fetch', [UserController::class, 'fetchNotifications'])->name('user.notifications.fetch');
    Route::get('/notifications/push/key', [PushSubscriptionController::class, 'publicKey'])->name('user.notifications.push.key');
    Route::post('/notifications/push/subscribe', [PushSubscriptionController::class, 'store'])->middleware('throttle:push')->name('user.notifications.push.subscribe');
    Route::post('/notifications/push/test', [PushSubscriptionController::class, 'test'])->middleware('throttle:push')->name('user.notifications.push.test');
    Route::delete('/notifications/push/unsubscribe', [PushSubscriptionController::class, 'destroy'])->middleware('throttle:push')->name('user.notifications.push.unsubscribe');
    Route::post('/notifications/read-all', [UserController::class, 'markAllNotificationsAsRead'])->name('user.notifications.readAll');
    Route::delete('/notifications/clear-all', [UserController::class, 'clearAllNotifications'])->name('user.notifications.clearAll');
    Route::post('/notifications/{id}/read', [UserController::class, 'markNotificationAsRead'])->name('user.notifications.read');
    Route::delete('/notifications/{id}', [UserController::class, 'deleteNotification'])->name('user.notifications.delete');
    Route::get('/feedback', [UserController::class, 'feedback'])->name('user.feedback');
    Route::get('/feedback/metrics', [UserController::class, 'feedbackMetrics'])->name('user.feedback.metrics');
    Route::get('/coach', [UserController::class, 'coach'])->name('user.coach');
    Route::post('/coach/chat', [UserController::class, 'coachChat'])->middleware('throttle:ai')->name('user.coach.chat');
    Route::post('/coach/transcribe', [UserController::class, 'coachTranscribe'])->middleware('throttle:ai-transcribe')->name('user.coach.transcribe');
    Route::get('/coach/conversation/{id}', [UserController::class, 'loadCoachConversation'])->name('user.coach.load');
    Route::delete('/coach/conversation/{id}', [UserController::class, 'deleteCoachConversation'])->name('user.coach.delete');
    Route::delete('/coach/conversations', [UserController::class, 'clearCoachConversations'])->name('user.coach.clear');
    Route::get('/learning', [UserController::class, 'learning'])->name('user.learning');
    Route::post('/learning/position', [UserController::class, 'updateLearningChallengePosition'])
        ->middleware('throttle:10,1')
        ->name('user.learning.position');
    Route::get('/skills', [UserController::class, 'skills'])->name('user.skills');
    Route::post('/skills/unlock', [UserController::class, 'unlockPerk'])->name('user.skills.unlock');

    Route::get('/missions', [UserMissionController::class, 'index'])->name('user.missions');
    Route::post('/missions/generate', [UserMissionController::class, 'generate'])->middleware('throttle:ai-expensive')->name('user.missions.generate');
    Route::post('/missions/submit', [UserMissionController::class, 'submit'])->middleware('throttle:ai')->name('user.missions.submit');

    // User Learning Modules
    Route::get('/modules', [UserController::class, 'modules'])->name('user.modules.index');
    Route::post('/modules/position', [UserController::class, 'updateLearningModulePosition'])
        ->middleware('throttle:10,1')
        ->name('user.modules.position');
    Route::post('/modules/{id}/progress', [UserController::class, 'updateModuleProgress'])
        ->middleware('throttle:30,1')
        ->name('user.modules.progress');
    Route::post('/modules/{id}/reading', [UserController::class, 'updateModuleReading'])
        ->middleware('throttle:120,1')
        ->name('user.modules.reading');
    Route::post('/modules/{module}/activities/{activity}', [UserController::class, 'submitModulePractice'])
        ->middleware('throttle:30,1')
        ->name('user.modules.activities.submit');
    Route::get('/modules/{module}/resources/{resource}', [UserController::class, 'downloadModuleResource'])
        ->name('user.modules.resources.download');
    Route::get('/modules/{id}', [UserController::class, 'moduleShow'])->name('user.modules.show');

    // Arena Gamification Routes
    Route::post('/game/level/{id}/start', [\App\Http\Controllers\GameController::class, 'startLevel'])->middleware('throttle:ai-expensive')->name('user.game.start');
    Route::get('/game/match', [\App\Http\Controllers\GameController::class, 'arenaSession'])->name('user.game.match');
    Route::post('/game/answer', [\App\Http\Controllers\GameController::class, 'answer'])->middleware('throttle:ai')->name('user.game.answer');
    Route::post('/game/speech', [\App\Http\Controllers\GameController::class, 'speech'])->middleware('throttle:ai')->name('user.game.speech');
    Route::post('/game/transcribe', [\App\Http\Controllers\GameController::class, 'transcribe'])
        ->middleware('throttle:ai-transcribe')
        ->name('user.game.transcribe');
    Route::post('/game/interviewer-reply', [\App\Http\Controllers\GameController::class, 'interviewerReply'])->middleware('throttle:ai')->name('user.game.interviewerReply');
    Route::post('/game/save-state', [\App\Http\Controllers\GameController::class, 'saveState'])->name('user.game.saveState');
    Route::post('/game/finish', [\App\Http\Controllers\GameController::class, 'finish'])->middleware('throttle:ai-expensive')->name('user.game.finish');
    Route::get('/game/answers/{answer}/voice-recording', [\App\Http\Controllers\GameController::class, 'voiceRecording'])->name('user.game.answer.voiceRecording');
    Route::get('/game/certificates/{category}/download', [\App\Http\Controllers\GameController::class, 'downloadCertificate'])->name('user.game.certificate.download');

    Route::get('/learning/assistant', [UserController::class, 'learningAssistant'])->name('user.learning.assistant');
    Route::get('/progress', [UserController::class, 'progress'])->name('user.progress');
    Route::get('/practice-activity-calendar', [UserController::class, 'practiceActivityCalendar'])->name('user.practice.calendar');
    Route::get('/session/{id}/review', [UserController::class, 'review'])->name('user.review');
    Route::get('/session/{id}/review/status', [UserController::class, 'reviewStatus'])->middleware('throttle:60,1')->name('user.review.status');
    Route::post('/session/{id}/review/refresh', [UserController::class, 'refreshReview'])->middleware('throttle:ai-expensive')->name('user.review.refresh');
    Route::get('/session/{session}/export', [UserController::class, 'exportSession'])->name('user.sessions.export');
    Route::delete('/session/{id}', [UserController::class, 'destroySession'])->middleware('throttle:10,1')->name('user.sessions.destroy');
    Route::delete('/sessions/clear', [UserController::class, 'clearSessions'])->middleware('throttle:5,1')->name('user.sessions.clear');
    Route::get('/reports', [UserController::class, 'reports'])->name('user.reports');
});

// Admin Routes
Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('/admin/dashboard', [AdminController::class, 'dashboard'])->name('admin.dashboard');

    Route::get('/admin/account', [AdminAccountController::class, 'edit'])->name('admin.account');
    Route::post('/admin/account/profile', [AdminAccountController::class, 'updateProfile'])->name('admin.account.profile');
    Route::post('/admin/account/password', [AdminAccountController::class, 'updatePassword'])->name('admin.account.password');
    Route::post('/admin/account/recovery-code', [AdminAccountController::class, 'rotateRecoveryCode'])->name('admin.account.recovery-code');

    // System Settings
    Route::get('/admin/settings', [AdminSettingController::class, 'index'])->name('admin.settings.index');
    Route::post('/admin/settings', [AdminSettingController::class, 'update'])->name('admin.settings.update');

    Route::prefix('admin/users')->name('admin.users.')->group(function () {
        Route::get('/', [AdminUserController::class, 'index'])->name('index');
        Route::post('/', [AdminUserController::class, 'store'])->name('store');
        Route::post('/{user}/restore', [AdminUserController::class, 'restore'])->whereNumber('user')->name('restore');
        Route::put('/{user}', [AdminUserController::class, 'update'])->name('update');
        Route::delete('/{user}', [AdminUserController::class, 'destroy'])->name('destroy');
        Route::get('/{user}', [AdminUserController::class, 'show'])->name('show');
        Route::post('/{user}/approve-reactivation', [AdminUserController::class, 'approveReactivation'])->name('approve-reactivation');
    });

    Route::get('/admin/review-instructors', [\App\Http\Controllers\AdminInstructorVerificationController::class, 'index'])->name('admin.review-instructors.index');
    Route::post('/admin/review-instructors/{user}/verify', [\App\Http\Controllers\AdminInstructorVerificationController::class, 'verify'])->name('admin.review-instructors.verify');
    Route::post('/admin/review-instructors/{user}/revoke', [\App\Http\Controllers\AdminInstructorVerificationController::class, 'revoke'])->name('admin.review-instructors.revoke');

    Route::get('/admin/categories', function () {
        $categories = \App\Models\Category::withCount('questions')
            ->orderBy('sort_order')
            ->orderBy('title')
            ->paginate(5);

        return mobile_view('admin.categories', ['categories' => $categories]);
    })->name('admin.categories');

    // Admin Routes - Categories
    Route::post('/admin/categories', [AdminController::class, 'storeCategory'])->name('admin.categories.store');
    Route::put('/admin/categories/{category}', [AdminController::class, 'updateCategory'])->name('admin.categories.update');
    Route::delete('/admin/categories/{category}', [AdminController::class, 'destroyCategory'])->name('admin.categories.destroy');
    Route::patch('/admin/categories/{category}/status', [AdminController::class, 'toggleCategoryStatus'])->name('admin.categories.status');
    Route::get('/admin/categories/{category}/details', [AdminController::class, 'categoryDetails'])->name('admin.categories.details');

    Route::get('/admin/questions', [AdminController::class, 'questionsDashboard'])->name('admin.questions');

    // Admin Routes - Questions
    Route::post('/admin/questions', [AdminController::class, 'storeQuestion'])->name('admin.questions.store');
    Route::post('/admin/questions/ai-generate', [AdminController::class, 'generateAiQuestion'])->name('admin.questions.ai-generate');
    Route::post('/admin/questions/import', [AdminController::class, 'importQuestions'])->name('admin.questions.import');
    Route::post('/admin/questions/import-dataset', [AdminController::class, 'importDataset'])->name('admin.questions.import-dataset');
    Route::get('/admin/questions/export', [AdminController::class, 'exportQuestions'])->name('admin.questions.export');
    Route::post('/admin/questions/bulk-delete', [AdminController::class, 'bulkDestroyQuestions'])->name('admin.questions.bulk-delete');
    Route::put('/admin/questions/{question}', [AdminController::class, 'updateQuestion'])->name('admin.questions.update');
    Route::delete('/admin/questions/{question}', [AdminController::class, 'destroyQuestion'])->name('admin.questions.destroy');
    Route::patch('/admin/questions/{question}/status', [AdminController::class, 'toggleQuestionStatus'])->name('admin.questions.status');
    Route::get('/admin/questions/{question}/analytics', [AdminController::class, 'questionAnalytics'])->name('admin.questions.analytics');

    Route::get('/admin/modules', [AdminController::class, 'modulesDashboard'])->name('admin.modules');

    // Admin Routes - Modules
    Route::get('/admin/modules/{module}/edit', [AdminController::class, 'editModule'])->name('admin.modules.edit');
    Route::post('/admin/modules/generate', [AdminController::class, 'generateModule'])->name('admin.modules.generate');
    Route::post('/admin/modules/{module}/ai-fill', [AdminController::class, 'autofillModule'])->name('admin.modules.autofill');
    Route::post('/admin/modules', [AdminController::class, 'storeModule'])->name('admin.modules.store');
    Route::put('/admin/modules/{module}', [AdminController::class, 'updateModule'])->name('admin.modules.update');
    Route::delete('/admin/modules/{module}', [AdminController::class, 'destroyModule'])->name('admin.modules.destroy');
    // Admin Routes - Learning Games
    Route::get('/admin/game', [\App\Http\Controllers\AdminGameController::class, 'index'])->name('admin.game');
    Route::post('/admin/game', [\App\Http\Controllers\AdminGameController::class, 'store'])->name('admin.game.store');
    Route::post('/admin/game/generate', [\App\Http\Controllers\AdminGameController::class, 'generate'])->name('admin.game.generate');
    Route::put('/admin/game/{arena_level}', [\App\Http\Controllers\AdminGameController::class, 'update'])->name('admin.game.update');
    Route::delete('/admin/game/{arena_level}', [\App\Http\Controllers\AdminGameController::class, 'destroy'])->name('admin.game.destroy');

    // Admin Routes - Module Chapters
    Route::post('/admin/modules/{module}/chapters/generate', [AdminController::class, 'generateModuleChapter'])->name('admin.modules.chapters.generate');
    Route::post('/admin/modules/{module}/chapters', [AdminController::class, 'storeModuleChapter'])->name('admin.modules.chapters.store');
    Route::put('/admin/modules/{module}/chapters/{chapter}', [AdminController::class, 'updateModuleChapter'])->name('admin.modules.chapters.update');
    Route::delete('/admin/modules/{module}/chapters/{chapter}', [AdminController::class, 'destroyModuleChapter'])->name('admin.modules.chapters.destroy');
    Route::post('/admin/modules/{module}/resources', [AdminModuleContentController::class, 'storeResource'])->name('admin.modules.resources.store');
    Route::put('/admin/modules/{module}/resources/{resource}', [AdminModuleContentController::class, 'updateResource'])->name('admin.modules.resources.update');
    Route::delete('/admin/modules/{module}/resources/{resource}', [AdminModuleContentController::class, 'destroyResource'])->name('admin.modules.resources.destroy');
    Route::post('/admin/modules/{module}/quizzes', [AdminModuleContentController::class, 'storeQuiz'])->name('admin.modules.quizzes.store');
    Route::put('/admin/modules/{module}/quizzes/{quiz}', [AdminModuleContentController::class, 'updateQuiz'])->name('admin.modules.quizzes.update');
    Route::delete('/admin/modules/{module}/quizzes/{quiz}', [AdminModuleContentController::class, 'destroyQuiz'])->name('admin.modules.quizzes.destroy');
    Route::post('/admin/modules/{module}/quizzes/{quiz}/questions', [AdminModuleContentController::class, 'storeQuestion'])->name('admin.modules.quizzes.questions.store');
    Route::put('/admin/modules/{module}/quizzes/{quiz}/questions/{question}', [AdminModuleContentController::class, 'updateQuestion'])->name('admin.modules.quizzes.questions.update');
    Route::delete('/admin/modules/{module}/quizzes/{quiz}/questions/{question}', [AdminModuleContentController::class, 'destroyQuestion'])->name('admin.modules.quizzes.questions.destroy');
    Route::post('/admin/modules/{module}/practice', [AdminModuleContentController::class, 'storePractice'])->name('admin.modules.practice.store');
    Route::put('/admin/modules/{module}/practice/{activity}', [AdminModuleContentController::class, 'updatePractice'])->name('admin.modules.practice.update');
    Route::delete('/admin/modules/{module}/practice/{activity}', [AdminModuleContentController::class, 'destroyPractice'])->name('admin.modules.practice.destroy');

    // Admin Session Monitoring
    Route::get('/admin/sessions', [AdminSessionController::class, 'index'])->name('admin.sessions.index');
    Route::get('/admin/sessions/archive', [AdminSessionController::class, 'archiveIndex'])->name('admin.sessions.archive');
    Route::delete('/admin/sessions/clear', [AdminSessionController::class, 'clear'])->name('admin.sessions.clear');
    Route::get('/admin/sessions/{session}', [AdminSessionController::class, 'show'])->name('admin.sessions.show');
    Route::get('/admin/sessions/{session}/review', [AdminSessionController::class, 'review'])->name('admin.sessions.review');
    Route::post('/admin/sessions/{session}/flag', [AdminSessionController::class, 'flag'])->name('admin.sessions.flag');
    Route::post('/admin/sessions/{session}/archive', [AdminSessionController::class, 'archive'])->name('admin.sessions.doArchive');
    Route::post('/admin/sessions/{session}/restore', [AdminSessionController::class, 'restore'])->name('admin.sessions.restore');
    Route::delete('/admin/sessions/{session}', [AdminSessionController::class, 'destroy'])->name('admin.sessions.destroy');
    Route::get('/admin/reports/sessions/export', [AdminSessionController::class, 'export'])->name('admin.sessions.export');

    // Admin Contacts
    Route::get('/admin/contacts', [App\Http\Controllers\AdminContactController::class, 'index'])->name('admin.contacts.index');
    Route::get('/admin/contacts/{contact}', [App\Http\Controllers\AdminContactController::class, 'show'])->name('admin.contacts.show');
    Route::post('/admin/contacts/{contact}/reply', [App\Http\Controllers\AdminContactController::class, 'reply'])->name('admin.contacts.reply');
    Route::delete('/admin/contacts/{contact}', [App\Http\Controllers\AdminContactController::class, 'destroy'])->name('admin.contacts.destroy');

    // Admin Feedback Audit Features
    Route::get('/admin/feedback', [App\Http\Controllers\AdminFeedbackController::class, 'index'])->name('admin.feedback.index');
    Route::get('/admin/feedback/export', [App\Http\Controllers\AdminFeedbackController::class, 'export'])->name('admin.feedback.export');
    Route::get('/admin/feedback/{answer}', [App\Http\Controllers\AdminFeedbackController::class, 'show'])->name('admin.feedback.show');
    Route::post('/admin/feedback/{answer}/verify', [App\Http\Controllers\AdminFeedbackController::class, 'verify'])->name('admin.feedback.verify');
    Route::patch('/admin/feedback/{answer}/status', [App\Http\Controllers\AdminFeedbackController::class, 'updateStatus'])->name('admin.feedback.status');
    Route::post('/admin/feedback/{answer}/notes', [App\Http\Controllers\AdminFeedbackController::class, 'addNote'])->name('admin.feedback.notes');

    // Admin AI Providers Features
    Route::prefix('admin/ai')->name('admin.ai.')->group(function () {
        Route::get('/evaluation', [\App\Http\Controllers\AdminAiController::class, 'evaluation'])->name('evaluation');
        Route::get('/evaluation/realtime', [\App\Http\Controllers\AdminAiController::class, 'evaluationRealtime'])->name('evaluation.realtime');
        Route::post('/evaluation/run', [\App\Http\Controllers\AdminAiController::class, 'runEvaluation'])->middleware('throttle:admin-ai')->name('evaluation.run');
        Route::post('/evaluation/smoke-test', [\App\Http\Controllers\AdminAiController::class, 'smokeEvaluation'])->middleware('throttle:admin-ai')->name('evaluation.smoke');
        Route::get('/evaluation/export', [\App\Http\Controllers\AdminAiController::class, 'exportEvaluation'])->name('evaluation.export');
        Route::post('/evaluation/clear', [\App\Http\Controllers\AdminAiController::class, 'clearEvaluation'])->name('evaluation.clear');
        Route::get('/evaluation/report', [\App\Http\Controllers\AdminAiController::class, 'evaluationReport'])->name('evaluation.report');
        Route::get('/providers', [\App\Http\Controllers\AdminAiController::class, 'providers'])->name('providers');
        Route::post('/providers', [\App\Http\Controllers\AdminAiController::class, 'storeProvider'])->name('providers.store');
        Route::put('/providers/{provider}', [\App\Http\Controllers\AdminAiController::class, 'updateProvider'])->name('providers.update');
        Route::delete('/providers/{provider}', [\App\Http\Controllers\AdminAiController::class, 'destroyProvider'])->name('providers.destroy');
        Route::post('/providers/{provider}/test', [\App\Http\Controllers\AdminAiController::class, 'testProvider'])->middleware('throttle:admin-ai')->name('providers.test');
        Route::post('/providers/{provider}/primary', [\App\Http\Controllers\AdminAiController::class, 'setPrimaryProvider'])->name('providers.primary');
        Route::post('/providers/{provider}/fallback', [\App\Http\Controllers\AdminAiController::class, 'setFallbackProvider'])->name('providers.fallback');
    });

    // Admin Notifications & Activities
    Route::get('/admin/api/latest-activities', [\App\Http\Controllers\AdminController::class, 'fetchLatestActivities'])->name('admin.api.latest-activities');
    Route::post('/admin/api/activities/mark-all-read', [\App\Http\Controllers\AdminController::class, 'markAllActivitiesRead']);
    Route::delete('/admin/api/activities/clear-all', [\App\Http\Controllers\AdminController::class, 'clearAllActivities']);
    Route::post('/admin/api/activities/{id}/mark-read', [\App\Http\Controllers\AdminController::class, 'markActivityRead']);
    Route::delete('/admin/api/activities/{id}', [\App\Http\Controllers\AdminController::class, 'deleteActivity']);

    Route::get('/admin/notifications', [\App\Http\Controllers\AdminNotificationController::class, 'index'])->name('admin.notifications.index');
    Route::post('/admin/notifications/send', [\App\Http\Controllers\AdminNotificationController::class, 'store'])->name('admin.notifications.store');
    Route::delete('/admin/notifications/{id}', [\App\Http\Controllers\AdminNotificationController::class, 'destroy'])->name('admin.notifications.destroy');
});
