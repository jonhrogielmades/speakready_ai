@php
$savedStarChoices = is_array($answer->star_self_assessment) ? $answer->star_self_assessment : null;
$starSelfReview = $savedStarChoices === null ? null : \App\Services\StarSelfAssessmentService::review(
    $savedStarChoices,
    trim((string) ($answer->answer_text ?: $answer->delivery_transcript ?: ''))
);
@endphp
<section class="mt-3 p-3" style="background:var(--sf);border:1px solid var(--bd);border-radius:12px;" aria-label="STAR self-assessment">
 <h6 style="color:var(--tx);font-weight:800;">Your STAR self-assessment</h6>
 <p style="color:var(--tx3);font-size:.82rem;">Check the parts you believe your saved answer contains. Keyword cues help you review your choices; they do not change your score.</p>
 <form method="POST" action="{{ route('interview.answer.starSelfAssessment', $answer) }}">
 @csrf
 <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px;margin-bottom:10px;">
 @foreach(['situation' => 'Situation: context', 'task' => 'Task: your responsibility', 'action' => 'Action: what you did', 'result' => 'Result: outcome or lesson'] as $part => $label)
 <label style="color:var(--tx2);font-size:.82rem;display:flex;gap:6px;align-items:center;">
 <input type="checkbox" name="star_self_assessment[{{ $part }}]" value="1" @checked((bool) ($savedStarChoices[$part] ?? false))> {{ $label }}
 </label>
 @endforeach
 </div>
 <button type="submit" class="btn btn-sm btn-outline-primary">Save self-assessment</button>
 </form>
 @if($starSelfReview)
 @if($starSelfReview['needs_evidence'] !== [])
 <p style="color:var(--tx2);font-size:.8rem;margin:10px 0 0;">Review your saved answer for clearer {{ implode(', ', array_map('ucfirst', $starSelfReview['needs_evidence'])) }} evidence.</p>
 @else
 <p style="color:var(--tx2);font-size:.8rem;margin:10px 0 0;">Your marked parts have matching transcript keyword cues.</p>
 @endif
 <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:9px;font-size:.76rem;" aria-label="STAR transcript keyword tags">
 @foreach($starSelfReview['keyword_tags'] as $part => $tags)
 @foreach($tags as $tag)
 <span style="border:1px solid var(--bd);border-radius:999px;padding:2px 7px;color:var(--tx2);">{{ ucfirst($part) }}: {{ $tag }}</span>
 @endforeach
 @endforeach
 </div>
 @endif
</section>
