@php
    $providerCoaching = is_array($answer->coaching_feedback ?? null) ? $answer->coaching_feedback : [];
    $providerNote = static fn ($value): string => is_scalar($value)
        ? review_feedback_without_question_text(trim((string) $value), $question)
        : '';
    $coachingNotes = [
        'Keep' => $providerNote($providerCoaching['keep'] ?? ''),
        'Improve' => $providerNote($providerCoaching['improve'] ?? ''),
        'Why it matters' => $providerNote($providerCoaching['impact'] ?? ''),
        'Next try' => $providerNote($providerCoaching['next_try'] ?? ''),
        'Success check' => $providerNote($providerCoaching['success_check'] ?? ''),
    ];
    $nextSteps = is_array($providerCoaching['next_attempt_steps'] ?? null)
        ? array_values(array_filter(array_map($providerNote, $providerCoaching['next_attempt_steps'])))
        : [];
@endphp

<section class="retry-provider-coaching" aria-label="AI provider answer coaching">
    <h4>AI Answer Coaching</h4>
    <p>{{ $providerNote($answer->ai_feedback) }}</p>
    @foreach($coachingNotes as $label => $note)
        @if($note !== '')
            <div class="retry-provider-coaching-note">
                <h5>{{ $label }}</h5>
                <p>{{ $note }}</p>
            </div>
        @endif
    @endforeach
    @if($nextSteps !== [])
        <div class="retry-provider-coaching-note">
            <h5>Next attempt steps</h5>
            <ol>
                @foreach($nextSteps as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        </div>
    @endif
</section>
