@php
$starSelfReviews = collect(data_get($gameResult, 'goal_breakdown.per_question', []))
 ->filter(fn ($item) => count(array_filter((array) data_get($item, 'star_self_assessment.selected', []))) > 0)
 ->values();
@endphp
@if($starSelfReviews->isNotEmpty())
<div class="mt-3">
 <div style="font-weight:900;color:var(--tx);margin-bottom:8px;">Your STAR self-assessment</div>
 @foreach($starSelfReviews as $item)
 @php
 $review = (array) ($item['star_self_assessment'] ?? []);
 $selected = array_keys(array_filter((array) ($review['selected'] ?? [])));
 $needsEvidence = (array) ($review['needs_evidence'] ?? []);
 @endphp
 <div class="ai-scorecard-question" style="display:block;margin-bottom:6px;">
 <strong>Q{{ ((int) ($item['question_index'] ?? 0)) + 1 }}</strong>
 <span>You marked {{ implode(', ', array_map('ucfirst', $selected)) }}.</span>
 @if($needsEvidence !== [])
 <span>Review the transcript for clearer {{ implode(', ', array_map('ucfirst', $needsEvidence)) }} evidence.</span>
 @else
 <span>Keyword cues were found for your marked parts.</span>
 @endif
 @foreach((array) ($review['keyword_tags'] ?? []) as $part => $tags)
 @foreach((array) $tags as $tag)
 <span style="display:inline-block;border:1px solid var(--bd);border-radius:999px;padding:2px 7px;margin:3px 3px 0 0;font-size:.75rem;">{{ ucfirst($part) }}: {{ $tag }}</span>
 @endforeach
 @endforeach
 </div>
 @endforeach
 <p style="font-size:.75rem;color:var(--tx3);margin:5px 0 0;">Keyword cues support self-review; they do not change the challenge score.</p>
</div>
@endif
