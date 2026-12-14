@extends('desktop.layouts.app')
@section('title', 'Feedback Center')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/desktop/user/feedback.css?v=20') }}" data-page-style="user-feedback">
@endpush

@section('content')
@php
 $hasActiveFeedbackFilters = filled($feedbackFilters['scenario']?? '') || filled($feedbackFilters['search']?? '');
 $feedbackEvidence = $feedbackEvidence ?? null;
@endphp

<div class="db-section active animate-fade-up feedback-shell">
 <style>
 @media (min-width: 992px) {
 html body.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero {
 background: linear-gradient(105deg, rgba(29, 78, 216, 0.95) 0%, rgba(15, 95, 232, 0.94) 50%, rgba(31, 182, 213, 0.92) 100%)!important;
 }

 html:not(.lm) body.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero,
 html[data-theme="dark"] body.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero,
 body.dm.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero {
 background: linear-gradient(105deg, rgba(30, 64, 175, 0.96) 0%, rgba(15, 82, 217, 0.95) 52%, rgba(18, 158, 192, 0.93) 100%)!important;
 }

 html body.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero.feedback-title {
 background: none!important;
 color: #ffffff!important;
 -webkit-text-fill-color: #ffffff!important;
 }

 html body.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero.feedback-subtitle {
 color: rgba(248, 251, 255, 0.92)!important;
 -webkit-text-fill-color: rgba(248, 251, 255, 0.92)!important;
 }

 html body.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero.feedback-chat-mark {
 background: rgba(255, 255, 255, 0.94)!important;
 border-color: rgba(255, 255, 255, 0.62)!important;
 color: #1d4ed8!important;
 -webkit-text-fill-color: #1d4ed8!important;
 }

 html body.user-desktop-shell:not(.admin-shell) #dashboard.db-content.feedback-shell.feedback-hero.feedback-chat-mark:is(path, circle) {
 color: #1d4ed8!important;
 -webkit-text-fill-color: #1d4ed8!important;
 stroke: currentColor!important;
 }
 }
 </style>
 <div class="feedback-hero" id="feedbackModulesLikeHero" style="background:linear-gradient(105deg, rgba(29, 78, 216, 0.95) 0%, rgba(15, 95, 232, 0.94) 50%, rgba(31, 182, 213, 0.92) 100%)!important;">
 <div class="feedback-hero-copy">
 <svg class="feedback-chat-mark" viewBox="0 0 64 64" aria-hidden="true" style="background:rgba(255,255,255,.94)!important;border-color:rgba(255,255,255,.62)!important;color:#1d4ed8!important;-webkit-text-fill-color:#1d4ed8!important;">
 <path d="M13 46.5 8 56l12.6-3.8c3.4 1.6 7.3 2.4 11.4 2.4 14.4 0 26-9.8 26-22S46.4 10.5 32 10.5 6 20.3 6 32.4c0 5.5 2.4 10.5 7 14.1Z" fill="none" stroke="currentColor" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/>
 <path d="M20 25h24M20 35h16" fill="none" stroke="currentColor" stroke-width="4.5" stroke-linecap="round"/>
 <circle cx="45" cy="42" r="4.5" fill="currentColor" opacity=".72"/>
 </svg>
 <div>
 <h4 class="feedback-title" style="background:none!important;color:#ffffff!important;-webkit-text-fill-color:#ffffff!important;">Feedback Center</h4>
 <p class="feedback-subtitle" style="color:rgba(248,251,255,.92)!important;-webkit-text-fill-color:rgba(248,251,255,.92)!important;">See the evidence behind each score, how reliable it is, and what to practice next.</p>
 </div>
 </div>
 <svg class="feedback-hero-art" viewBox="0 0 270 190" aria-hidden="true">
 <defs>
 <linearGradient id="feedbackBubble" x1="20" y1="16" x2="225" y2="160"><stop stop-color="#EFF6FF"/><stop offset="1" stop-color="#DBEAFE"/></linearGradient>
 <linearGradient id="feedbackCheck" x1="181" y1="22" x2="234" y2="78"><stop stop-color="#2563EB"/><stop offset="1" stop-color="#1D4ED8"/></linearGradient>
 </defs>
 <path d="M30 34h186c15 0 27 12 27 27v58c0 15-12 27-27 27h-95l-50 30 13-30H30c-15 0-27-12-27-27V61c0-15 12-27 27-27Z" fill="url(#feedbackBubble)" stroke="#BFDBFE" stroke-width="2"/>
 <path d="M45 71h105M45 95h132M45 119h112" stroke="#93C5FD" stroke-width="8" stroke-linecap="round"/>
 <path d="M45 142h59M124 142h76" stroke="#60A5FA" stroke-width="8" stroke-linecap="round" opacity=".88"/>
 <circle cx="211" cy="61" r="31" fill="url(#feedbackCheck)"/>
 <path d="m197 60 10 10 20-24" fill="none" stroke="#fff" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/>
 <path d="M-4 11h12M2 5v12M-27 88h8M-23 84v8" stroke="#60A5FA" stroke-width="5" stroke-linecap="round"/>
 <circle cx="-5" cy="126" r="6" fill="#93C5FD" opacity=".85"/>
 </svg>
 </div>

 <div class="feedback-insight-grid" aria-label="Feedback Center priority insights">
 <section class="feedback-insight-panel" id="feedbackAiSummary" aria-labelledby="feedback-ai-summary-title">
 <div class="feedback-insight-head">
 <span class="feedback-insight-icon" aria-hidden="true"><i class="fa-solid fa-wand-magic-sparkles"></i></span>
 <div>
 <h5 class="feedback-insight-title" id="feedback-ai-summary-title">Evidence-Based Feedback Summary</h5>
 <p class="feedback-insight-subtitle">Score, confidence, and proof coverage.</p>
 </div>
 </div>
 @if($feedbackSummary)
 @php
 $summaryOverall = $feedbackSummary->overall;
 $summaryColor = $summaryOverall === null? '#64748b': ($summaryOverall >= 80? '#10b981': ($summaryOverall >= 60? '#2563eb': ($summaryOverall >= 45? '#f59e0b': '#ef4444')));
 @endphp
 <div class="feedback-summary-layout">
 <div class="feedback-summary-score" style="--summary-color: {{ $summaryColor }};">
 @if($summaryOverall === null)
 <strong style="font-size:1.25rem;">Pending</strong>
 @else
 <strong>{{ $summaryOverall }}%</strong>
 @endif
 <span>{{ $summaryOverall === null ? $feedbackSummary->rating : 'Total Score · '.$feedbackSummary->rating }}</span>
 <small>{{ $feedbackSummary->scenario }} - {{ $feedbackSummary->date }}</small>
 </div>
 <div class="feedback-summary-copy">
 <p class="feedback-summary-headline">{{ $feedbackSummary->headline }}</p>
 @if($feedbackEvidence)
 <div class="feedback-proof-strip">
 <span style="--proof-color: {{ $feedbackEvidence->reliability->color }};"><i class="fa-solid fa-shield-check"></i>{{ $feedbackEvidence->reliability->label }}</span>
 <span><i class="fa-solid fa-quote-left"></i>{{ $feedbackEvidence->proof_stats->with_evidence }}/{{ $feedbackEvidence->proof_stats->answers }} answers with proof</span>
 <span><i class="fa-solid fa-triangle-exclamation"></i>{{ $feedbackEvidence->proof_stats->needs_practice }} need practice</span>
 </div>
 @endif
 @if($feedbackSummary->has_voice_recording ?? false)
 <div class="feedback-proof-strip">
 <span><i class="fa-solid fa-microphone-lines"></i>{{ $feedbackSummary->voice_answer_label }}</span>
 @if($feedbackSummary->voice_recording_url)
 <span><i class="fa-solid fa-wave-square"></i><a href="{{ $feedbackSummary->voice_recording_url }}" style="color:inherit;text-decoration:none;">Voice answer session</a></span>
 @endif
 <span><i class="fa-solid fa-circle-check"></i>{{ $feedbackSummary->voice_answer_detail }}</span>
 </div>
 @endif
 @if($feedbackSummary->metrics->count() > 0)
 <div class="feedback-section-label">Category Breakdown</div>
 <div class="feedback-metric-grid" aria-label="Latest score metrics">
 @foreach($feedbackSummary->metrics->take(4) as $metric)
 <div class="feedback-metric-chip" style="--metric-color: {{ $metric->color }};">
 <i class="fa-solid {{ $metric->icon }}" aria-hidden="true"></i>
 <span>{{ $metric->label }}</span>
 <strong>{{ $metric->value }}%</strong>
 </div>
 @endforeach
 </div>
 @endif
 <div class="feedback-summary-actions {{ $latestFeedbackSession ? 'feedback-summary-actions-pair' : 'feedback-summary-actions-single' }}">
 <a href="{{ route('interview.setup') }}" class="feedback-summary-action feedback-summary-action-primary">
 <i class="fa-solid fa-rotate-right" aria-hidden="true"></i>
 Practice again
 </a>
 @if($latestFeedbackSession)
 @php
 $latestReviewReady = $latestFeedbackSession->status !== 'completed' || (bool) $latestFeedbackSession->game_level_id || (bool) ($latestFeedbackSession->provider_review_ready ?? false);
 @endphp
 <a href="{{ route('user.review', $latestFeedbackSession->id) }}" class="feedback-summary-action">
 <i class="fa-solid fa-chart-simple" aria-hidden="true"></i>
 {{ $latestReviewReady ? 'AI Feedback Review' : ($latestFeedbackSession->feedback_status === 'failed' ? 'Retry AI review' : 'Check AI progress') }}
 </a>
 @endif
 </div>
 </div>
 </div>
 @else
 <div class="feedback-feature-empty">
 Complete a mock interview to unlock your summary.
 </div>
 @endif
 </section>

 <section class="feedback-insight-panel feedback-proof-panel" id="feedbackReliability" aria-labelledby="feedback-reliability-title">
 <div class="feedback-insight-head">
 <span class="feedback-insight-icon" aria-hidden="true"><i class="fa-solid fa-fingerprint"></i></span>
 <div>
 <h5 class="feedback-insight-title" id="feedback-reliability-title">Accuracy and Reliability</h5>
 <p class="feedback-insight-subtitle">System-wide provider evaluations and request outcomes. Goals are within 80–90%.</p>
 </div>
 </div>
 <div class="feedback-reliability-card">
 <div class="feedback-reliability-metrics">
 <div>
 <span class="feedback-section-label">System Accuracy</span>
 <strong>{{ $feedbackSystemAccuracy->score === null ? 'Not measured' : $feedbackSystemAccuracy->score.'%' }}</strong>
 <span class="feedback-section-label">Goal: {{ config('feedback_system.accuracy_goal_percent') }}%</span>
 </div>
 <div>
 <span class="feedback-section-label">System Reliability</span>
 <strong>{{ $feedbackSystemReliability->score === null ? 'Not measured' : $feedbackSystemReliability->score.'%' }}</strong>
 <span class="feedback-section-label">Goal: {{ config('feedback_system.reliability_goal_percent') }}%</span>
 </div>
 </div>
 <p><b>System Accuracy:</b> {{ $feedbackSystemAccuracy->description }}</p>
 <p><b>System Reliability:</b> {{ $feedbackSystemReliability->description }}</p>
 <div class="feedback-reliability-tags">
 <span>{{ $feedbackSystemAccuracy->coverage_label }}</span>
 <span>{{ $feedbackSystemReliability->coverage_label }}</span>
 </div>
 </div>
 @if($latestFeedbackSession)
 <div class="feedback-reliability-card" aria-label="Latest session measurements">
 <p><b>Latest session:</b> Results from this interview's reviewed answers and provider reviews.</p>
 <div class="feedback-reliability-metrics">
 <div>
 <span class="feedback-section-label">Human Review Approval</span>
 <strong>{{ $feedbackSessionAccuracy->score === null ? 'Not measured' : $feedbackSessionAccuracy->score.'%' }}</strong>
 </div>
 <div>
 <span class="feedback-section-label">Provider Review Success</span>
 <strong>{{ $feedbackSessionReliability->score === null ? 'Not measured' : $feedbackSessionReliability->score.'%' }}</strong>
 </div>
 </div>
 <p><b>Human Review Approval:</b> {{ $feedbackSessionAccuracy->description }}</p>
 <p><b>Provider Review Success:</b> {{ $feedbackSessionReliability->description }}</p>
 <div class="feedback-reliability-tags">
 <span>{{ $feedbackSessionAccuracy->coverage_label }}</span>
 <span>{{ $feedbackSessionReliability->coverage_label }}</span>
 </div>
 </div>
 @endif
 @if($feedbackEvidence)
 <div class="feedback-proof-stat-grid">
 <div><span>Answers</span><strong>{{ $feedbackEvidence->proof_stats->answers }}</strong></div>
 <div><span>Evidence Quotes</span><strong>{{ $feedbackEvidence->proof_stats->with_evidence }}</strong></div>
 <div><span>Missing Points</span><strong>{{ $feedbackEvidence->proof_stats->missing_points }}</strong></div>
 <div><span>Practice Targets</span><strong>{{ $feedbackEvidence->proof_stats->needs_practice }}</strong></div>
 </div>
 @else
 <p class="feedback-feature-empty">Complete a mock interview to see evidence from your own answers here.</p>
 @endif
 </section>

 </div>

 @include('shared.user.recent-sessions-card', [
 'recentSessions' => $practiceHistorySessions,
 'recentSessionsCardId' => 'card-practice-history',
 'recentSessionsTitle' => 'Practice History',
 'recentSessionsSubtitle' => 'Review completed mock interviews and saved feedback.',
 'recentSessionsEmptyText' => $hasActiveFeedbackFilters
 ? 'No practice history matches your current filters.'
 : 'Complete a practice interview to generate feedback.',
 'recentSessionsClientPager' => true,
 'recentSessionsPageSizeDesktop' => 6,
 'recentSessionsPageSizeMobile' => 3,
 ])
</div>

@push('scripts')
<script>
 document.addEventListener("DOMContentLoaded", function() {
 if (typeof window.createSpeakReadyTour!== 'function') return;

 const stepsMobile = [
 { element: '#feedbackModulesLikeHero', popover: { title: 'Feedback Center', description: 'Use this page to review completed interviews, proof signals, and practice history.', side: 'bottom', align: 'start' }},
 { element: '#feedbackAiSummary', popover: { title: 'Evidence-Based Summary', description: 'Review the latest score, rating, scenario, summary, and how many answers have supporting proof.', side: 'bottom', align: 'start' }},
 { element: '.feedback-metric-grid', popover: { title: 'Category Breakdown', description: 'Scan the latest category scores to spot which interview skills are strongest or need attention.', side: 'top', align: 'start' }},
 { element: '#feedbackReliability', popover: { title: 'Accuracy and Reliability', description: 'See measured system accuracy and reliability, plus evidence from your interviews after you complete one.', side: 'top', align: 'start' }},
 { element: '.feedback-summary-actions', popover: { title: 'Act On Feedback', description: 'Start another practice session or open AI Feedback Review for the latest interview.', side: 'top', align: 'start' }},
 { element: '#feedbackAiSummary .feedback-feature-empty', popover: { title: 'Unlock Summary', description: 'Complete a mock interview to generate your AI feedback summary.', side: 'top', align: 'start' }},
 { element: '#card-practice-history', popover: { title: 'Practice History', description: 'Review completed interviews, scores, and saved feedback using the same session layout as Reports.', side: 'top', align: 'start' }},
 { element: '#card-practice-history .sr-session-row-actions', popover: { title: 'Open Review', description: 'Use the row actions to open feedback or delete an old interview session.', side: 'top', align: 'center' }},
 { element: '#card-practice-history .sr-recent-session-pager', popover: { title: 'Pagination', description: 'Move through older interview feedback records from here.', side: 'top', align: 'center' }}
 ];

 const stepsDesktop = [
 { element: '#feedbackModulesLikeHero', popover: { title: 'Feedback Center', description: 'Use this page to review completed interviews, proof signals, and practice history.', side: 'bottom', align: 'start' }},
 { element: '#feedbackAiSummary', popover: { title: 'Evidence-Based Summary', description: 'Review the latest score, rating, scenario, summary, and how many answers have supporting proof.', side: 'bottom', align: 'start' }},
 { element: '.feedback-metric-grid', popover: { title: 'Category Breakdown', description: 'Scan the latest category scores to spot which interview skills are strongest or need attention.', side: 'top', align: 'start' }},
 { element: '#feedbackReliability', popover: { title: 'Accuracy and Reliability', description: 'See measured system accuracy and reliability, plus evidence from your interviews after you complete one.', side: 'top', align: 'start' }},
 { element: '.feedback-summary-actions', popover: { title: 'Act On Feedback', description: 'Start another practice session or open AI Feedback Review for the latest interview.', side: 'top', align: 'start' }},
 { element: '#feedbackAiSummary .feedback-feature-empty', popover: { title: 'Unlock Summary', description: 'Complete a mock interview to generate your AI feedback summary.', side: 'top', align: 'start' }},
 { element: '#card-practice-history', popover: { title: 'Practice History', description: 'Review completed interviews, scores, and saved feedback using the same session layout as Reports.', side: 'top', align: 'start' }},
 { element: '#card-practice-history .sr-session-row-actions', popover: { title: 'Open Review', description: 'Use the row actions to open feedback or delete an old interview session.', side: 'top', align: 'center' }},
 { element: '#card-practice-history .sr-recent-session-pager', popover: { title: 'Pagination', description: 'Move through older interview feedback records from here.', side: 'top', align: 'end' }}
 ];

 const filterTourSteps = (steps) => steps.filter((step) => document.querySelector(step.element));
 const visibleMobileSteps = filterTourSteps(stepsMobile);
 const visibleDesktopSteps = filterTourSteps(stepsDesktop);

 if (!visibleMobileSteps.length &&!visibleDesktopSteps.length) return;

 window.createSpeakReadyTour({
 completionKey: 'onboarding_completed_feedback',
 serverDetectedMobile: false,
 stepsMobile: visibleMobileSteps,
 stepsDesktop: visibleDesktopSteps,
 autoStartDelay: 500,
 });
 });
</script>
@endpush
@endsection
