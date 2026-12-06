
<div class="db-section active animate-fade-up ai-feedback-page{{ ($isMobile ?? false) ? ' review-shell' : '' }}">
 @php
 $sessionEndedEarly = isset($sessionEndedEarly)? (bool) $sessionEndedEarly: ($sessionRecord->status === 'ended' || (bool) data_get($sessionRecord->action_plan?? [], 'ended_early', false));
 $providerReviewVerified = !($providerReviewPending ?? false);
 $report = $providerReviewVerified ? \App\Support\FeedbackReportPresenter::forSession($sessionRecord) : [];
 $comparisonRows = $comparisonRows?? [];
 $preparedAnswerReviews = is_array($preparedAnswerReviews ?? null) ? $preparedAnswerReviews : [];
 $preparedAnswerCount = count($preparedAnswerReviews);
 $isProviderInterview = ! $sessionEndedEarly && $sessionRecord->status === 'completed' && ! $sessionRecord->game_level_id;
 $pageHeading = $sessionEndedEarly ? 'Session Review' : ($isProviderInterview ? 'AI Feedback Review' : 'Practice Feedback Review');
 $reviewState = $sessionEndedEarly ? 'ended' : ($isProviderInterview
 ? (($providerReviewStatus ?? null) === 'failed' ? 'failed' : (($providerReviewPending ?? false) ? 'pending' : 'ready'))
 : 'practice');
 $reviewStateLabel = match ($reviewState) {
 'ended' => 'Ended early',
 'failed' => 'Provider unavailable',
 'pending' => 'AI analysis in progress',
 'ready' => 'AI report ready',
 default => 'Practice review',
 };
 $reviewDescription = match ($reviewState) {
 'ended' => 'Review the responses saved before this interview ended.',
 'failed' => 'The AI provider review is unavailable right now. Your saved answers remain available, and you can retry the review.',
 'pending' => 'Your saved answers are ready. AI feedback appears here as the provider finishes its review.',
 'ready' => 'Review your interview results, answer feedback, and next steps.',
 default => 'Review your practice results and answer feedback.',
 };
 @endphp
 <header class="ai-feedback-hero" aria-labelledby="ai-feedback-page-title">
 <div class="ai-feedback-hero-top">
 <a href="{{ route('user.feedback') }}" class="ai-feedback-back"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span>Feedback Center</span></a>
 <span class="ai-feedback-session-id">Session #{{ $sessionRecord->id }}</span>
 </div>
 <div class="ai-feedback-hero-main">
 <div class="ai-feedback-hero-copy">
 <span class="ai-feedback-eyebrow"><i class="fa-solid fa-sparkles" aria-hidden="true"></i> Post-interview report</span>
 <h1 id="ai-feedback-page-title">{{ $pageHeading }}</h1>
 <p>{{ $reviewDescription }}</p>
 </div>
 <span class="ai-feedback-state ai-feedback-state-{{ $reviewState }}" @if($isProviderInterview) data-review-hero-state @endif><i class="fa-solid {{ $reviewState === 'ready' ? 'fa-circle-check' : ($reviewState === 'failed' || $reviewState === 'ended' ? 'fa-circle-exclamation' : 'fa-circle-notch') }}" aria-hidden="true"></i><span data-review-hero-label>{{ $reviewStateLabel }}</span></span>
 </div>
 <div class="feedback-report-meta ai-feedback-facts" aria-label="Interview session details">
 <div><i class="fa-regular fa-calendar" aria-hidden="true"></i><span><small>Date</small><strong>{{ $sessionRecord->created_at->format('M d, Y') }}</strong></span></div>
 <div><i class="fa-solid fa-layer-group" aria-hidden="true"></i><span><small>Interview</small><strong>{{ $sessionRecord->category->title ?? 'Job Interview' }}</strong></span></div>
 <div><i class="fa-solid fa-signal" aria-hidden="true"></i><span><small>Difficulty</small><strong>{{ ucfirst($sessionRecord->difficulty ?? 'Intermediate') }}</strong></span></div>
 <div><i class="fa-regular fa-clock" aria-hidden="true"></i><span><small>Duration</small><strong>{{ floor(($sessionRecord->duration_seconds ?? 0) / 60) }}m {{ ($sessionRecord->duration_seconds ?? 0) % 60 }}s</strong></span></div>
 </div>
 <div class="feedback-report-header-actions ai-feedback-actions">
 <a href="{{ route('interview.human-review.owner', $sessionRecord) }}" class="ai-feedback-action"><i class="fa-solid fa-user-group" aria-hidden="true"></i>Peer and instructor review</a>
 <button type="button" class="ai-feedback-action" onclick="window.print()"><i class="fa-solid fa-print" aria-hidden="true"></i>Print or save PDF</button>
 </div>
 </header>

 @if(session('error') || session('success'))
 <div class="ai-feedback-flash {{ session('error') ? 'ai-feedback-flash-error' : 'ai-feedback-flash-success' }}" role="{{ session('error') ? 'alert' : 'status' }}">
 <i class="fa-solid {{ session('error') ? 'fa-circle-exclamation' : 'fa-circle-check' }}" aria-hidden="true"></i>
 <span>{{ session('error') ?: session('success') }}</span>
 </div>
 @endif

 @if($sessionEndedEarly)
 <div class="early-ended-review-alert mb-4" role="alert">
 <i class="fa-solid fa-circle-exclamation"></i>
 <div>
 <strong>No feedback is available for this session.</strong>
 <span>Your responses are shown below, but no score or improved answer was generated because you ended the interview early.</span>
 </div>
 </div>
 @endif

 @if(!$sessionEndedEarly && ($providerReviewPending ?? false))
 @php
 $initialProviderReviewStatus = in_array($providerReviewStatus ?? null, ['pending', 'processing', 'failed'], true) ? $providerReviewStatus : 'pending';
 $initialAnswerProgress = is_array($providerAnswerProgress ?? null) ? $providerAnswerProgress : [];
 $initialAnswerTotal = max(0, (int) ($initialAnswerProgress['total'] ?? $sessionRecord->answers->count()));
 $initialAnswersReady = min($initialAnswerTotal, max(0, (int) ($initialAnswerProgress['verified'] ?? $preparedAnswerCount)));
 $initialAnswerPercent = $initialAnswerTotal > 0 ? (int) round($initialAnswersReady * 100 / $initialAnswerTotal) : 0;
 $initialReviewPercent = max(0, min(99, (int) ($providerReviewProgressPercent ?? 0)));
 @endphp
 <section class="ai-feedback-progress-card" data-detailed-review-status data-review-status-url="{{ route('user.review.status', $sessionRecord) }}" data-review-status="{{ $initialProviderReviewStatus }}" data-summary-preview-ready="{{ ($providerSummaryPreviewReady ?? false) ? 'true' : 'false' }}" aria-label="AI review status">
 <div role="status" aria-live="polite" aria-atomic="true">
 <strong class="d-block mb-1" data-review-status-title>{{ ($providerSummaryPreviewReady ?? false)
 ? 'Provider AI session summary is available below.'
 : ($initialProviderReviewStatus === 'failed'
 ? 'AI provider review is unavailable right now.'
 : 'AI provider analysis is in progress.') }}</strong>
 <p class="mb-2" data-review-status-message>{{ ($providerSummaryPreviewReady ?? false)
 ? 'The overall summary has passed provider validation. Remaining answer details are still being prepared.'
 : ($initialProviderReviewStatus !== 'failed'
 ? ($preparedAnswerCount > 0 ? "Provider AI feedback is available below for {$preparedAnswerCount} of {$sessionRecord->answers->count()} answers. The final summary is still being prepared." : 'A provider AI review is being prepared in the background. This page updates when it passes validation.')
 : ($providerReviewFailureMessage ?? 'A provider AI review could not be completed right now. Retry to request fresh provider feedback.')) }}</p>
 <p class="mb-2">{{ $preparedAnswerCount > 0 || ($providerSummaryPreviewReady ?? false)
 ? 'Available AI provider feedback is shown below alongside your saved answers.'
 : 'Your saved answers are shown below. AI feedback will appear after a provider review passes validation.' }}</p>
 <div class="d-flex justify-content-between align-items-center gap-2 mb-1" style="font-size:.85rem;">
 <span>Overall AI review progress</span>
 <strong data-review-progress-percent>{{ $initialReviewPercent }}%</strong>
 </div>
 <div class="progress" data-review-overall-track role="progressbar" aria-label="Overall AI review progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $initialReviewPercent }}" style="height:8px;">
 <div class="progress-bar" data-review-overall-bar style="width:{{ $initialReviewPercent }}%;background:#10b981;"></div>
 </div>
 <div data-review-progress role="group" aria-label="AI provider review progress" style="margin-top:.75rem;">
 <div class="d-flex justify-content-between align-items-center gap-2 mb-1" style="font-size:.85rem;">
 <span>AI provider answer reviews</span>
 <strong data-review-answer-count>{{ $initialAnswersReady }} of {{ $initialAnswerTotal }} ready</strong>
 </div>
 <div class="progress" data-review-answer-track role="progressbar" aria-label="AI provider answer reviews ready" aria-valuemin="0" aria-valuemax="{{ max(1, $initialAnswerTotal) }}" aria-valuenow="{{ $initialAnswersReady }}" style="height:8px;">
 <div class="progress-bar" data-review-answer-bar style="width:{{ $initialAnswerPercent }}%;background:#2563eb;"></div>
 </div>
 <span class="d-block mt-2" data-review-summary-stage style="font-size:.82rem;color:var(--tx3);">Overall AI summary: {{ ($providerSummaryPreviewReady ?? false) ? 'ready' : ($initialProviderReviewStatus === 'failed' ? 'unavailable right now' : 'being prepared') }}</span>
 </div>
 </div>
 <form method="POST" action="{{ route('user.review.refresh', $sessionRecord) }}" class="ai-feedback-retry-form" data-review-retry @if($initialProviderReviewStatus !== 'failed') hidden @endif>
 @csrf
 <button type="submit" class="ai-feedback-retry-button"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Retry AI review</button>
 <span>Your saved answers will remain available.</span>
 </form>
 <button type="button" class="btn btn-primary" data-review-reload hidden>Show completed review</button>
 <noscript>
 <p>Reload this page later to check whether the provider AI review is ready.</p>
 </noscript>
 </section>
 @once
 @push('scripts')
 <script src="{{ asset('js/detailed-review-status.js?v=11') }}" defer></script>
 @endpush
 @endonce
 @endif

 @if(!$sessionEndedEarly)
 @if(!$sessionRecord->score_eligible)
 <div class="alert mb-4" style="background:rgba(59,130,246,.08);border:1px solid rgba(59,130,246,.2);color:var(--tx);border-radius:14px;">
 <i class="fa-solid fa-circle-info me-2 text-primary"></i>
 This was a coached practice session. You can still read the feedback, but it is not used for your readiness score. To get a readiness score, finish a real interview session without live coaching.
 </div>
 @endif

 @if($providerReviewVerified)
 @if($sessionRecord->status === 'completed' && ! $sessionRecord->game_level_id)
 @include('shared.user.ai-feedback-review', ['report' => $report, 'sessionRecord' => $sessionRecord])
 @else
 @include('shared.partials.review-quick-summary', [
 'report' => $report,
 'sessionRecord' => $sessionRecord,
 ])
 @endif
 @elseif($sessionRecord->status === 'completed' && ! $sessionRecord->game_level_id)
 @include('shared.user.pending-feedback-review', ['sessionRecord' => $sessionRecord])
 @endif

 @endif

 <div class="ai-feedback-section-heading" id="answer-feedback">
 <span>Question by question</span>
 <h2 class="answer-review-heading">Answer Review</h2>
 <p>Open a question to see your saved answer and any available AI provider feedback.</p>
 </div>
 <div class="accordion" id="answersAccordion">
 @foreach($sessionRecord->answers as $index => $answer)
 @php
 $headerQuestionText = trim((string) ($answer->question->question_text?? ''));
 @endphp
 <div class="accordion-item premium-panel animate-fade-up answer-review-card" style="animation-delay: {{ 0.5 + ($loop->index * 0.1) }}s;">
 <h2 class="accordion-header" id="answer-heading-{{ $index }}">
 <button class="accordion-button collapsed answer-review-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#collapse{{ $index }}" aria-expanded="false" aria-controls="collapse{{ $index }}">
 <div class="answer-review-header">
 <span class="ai-feedback-question-number" aria-hidden="true">{{ $index + 1 }}</span>
 <span class="answer-review-title">
 <strong>Question {{ $index + 1 }}</strong>
 <small class="answer-review-question-text">{{ $headerQuestionText !== '' ? $headerQuestionText : 'Question text unavailable.' }}</small>
 </span>
 </div>
 </button>
 </h2>
 <div id="collapse{{ $index }}" class="accordion-collapse collapse" aria-labelledby="answer-heading-{{ $index }}" data-bs-parent="#answersAccordion">
 <div class="accordion-body answer-review-body">
 @include('shared.partials.review-answer-detail', [
 'answer' => $answer,
 'sessionRecord' => $sessionRecord,
 'sessionEndedEarly' => $sessionEndedEarly,
 'providerReviewVerified' => $providerReviewVerified,
 'preparedProviderReview' => $preparedAnswerReviews[(int) $answer->id] ?? null,
 'reviewInputsStale' => (bool) ($report['is_stale'] ?? false),
 'providerOnlyReview' => $sessionRecord->status === 'completed' && ! $sessionRecord->game_level_id,
 ])


 </div>
 </div>
 </div>
 @endforeach
 @if($sessionRecord->answers->isEmpty())
 <div class="early-ended-response-card p-4" style="color:var(--tx2);">
 No responses were saved before this session ended.
 </div>
 @endif
 </div>

</div>
