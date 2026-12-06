@php
    $providerPreview = app(\App\Services\ProviderSessionPreviewService::class)->forSession($sessionRecord);
    $providerSummary = is_array($providerPreview['session_feedback'] ?? null)
        ? $providerPreview['session_feedback'] : null;
    $overallFeedback = review_feedback_without_question_text(trim((string) ($providerSummary['overall_feedback'] ?? '')));
    $providerKey = \App\Services\AIService::normalizeProviderKey($providerPreview['provider_key'] ?? null);
    $providerNames = ['openai' => 'OpenAI', 'gemini' => 'Gemini', 'groq' => 'Groq', 'cohere' => 'Cohere'];
    $providerName = $providerNames[$providerKey] ?? ucfirst($providerKey);
@endphp

@if($providerSummary !== null && $overallFeedback !== '')
<section class="review-quick-panel premium-panel animate-fade-up" aria-labelledby="pending-feedback-review-title" style="animation-delay:.1s;">
    <div class="review-quick-head">
        <div>
            <div class="review-kicker">AI provider session review · {{ $providerName }}</div>
            <h4 id="pending-feedback-review-title" style="margin:0 0 .35rem;color:var(--tx);font-weight:800;">AI Feedback Review</h4>
            <span style="color:var(--tx3);font-size:.88rem;">Provider-written overall feedback is validated against your saved answers. The full report is still being prepared.</span>
        </div>
    </div>

    <div class="review-quick-grid">
        <section class="review-quick-block review-quick-block-wide" aria-labelledby="pending-feedback-overall-title">
            <div class="review-block-title" id="pending-feedback-overall-title"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i><span>Overall Feedback</span></div>
            <p>{{ $overallFeedback }}</p>
        </section>
        <section class="review-quick-block" aria-labelledby="pending-feedback-strengths-title">
            <div class="review-block-title review-title-success" id="pending-feedback-strengths-title"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span>Strengths</span></div>
            <p>{{ $providerSummary['strengths'] }}</p>
        </section>
        <section class="review-quick-block" aria-labelledby="pending-feedback-weaknesses-title">
            <div class="review-block-title review-title-warning" id="pending-feedback-weaknesses-title"><i class="fa-solid fa-bullseye" aria-hidden="true"></i><span>Weaknesses</span></div>
            <p>{{ $providerSummary['weaknesses'] }}</p>
        </section>
        <section class="review-quick-block review-quick-block-wide" aria-labelledby="pending-feedback-next-step-title">
            <div class="review-block-title" id="pending-feedback-next-step-title"><i class="fa-solid fa-arrow-trend-up" aria-hidden="true"></i><span>What to Practice Next</span></div>
            <p>{{ $providerSummary['improvement_suggestions'] }}</p>
        </section>
    </div>
</section>
@endif
