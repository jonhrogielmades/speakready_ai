<div class="feedback-reliability-card">
    <div class="feedback-reliability-metrics">
        <div>
            <span class="feedback-section-label">System Accuracy</span>
            <strong>{{ $feedbackSystemAccuracy->measured ? $feedbackSystemAccuracy->score.'%' : 'Benchmark needed' }}</strong>
        </div>
        <div>
            <span class="feedback-section-label">System Reliability</span>
            <strong>{{ $feedbackSystemReliability->measured ? $feedbackSystemReliability->score.'%' : 'No completed reviews' }}</strong>
        </div>
    </div>
    <p><b>System Accuracy:</b> {{ $feedbackSystemAccuracy->description }}</p>
    <p><b>System Reliability:</b> {{ $feedbackSystemReliability->description }}</p>
    @if($feedbackSystemAccuracy->measured || $feedbackSystemReliability->measured)
        <div class="feedback-reliability-tags">
            @if($feedbackSystemAccuracy->measured)
                <span>{{ $feedbackSystemAccuracy->coverage_label }}</span>
            @endif
            @if($feedbackSystemReliability->measured)
                <span>{{ $feedbackSystemReliability->coverage_label }}</span>
            @endif
        </div>
    @endif
</div>
