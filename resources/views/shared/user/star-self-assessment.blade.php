<fieldset id="gameStarSelfAssessment" class="game-star-self-assessment" hidden style="margin:10px 0;padding:12px;border:1px solid var(--bd);border-radius:10px;">
 <legend style="float:none;width:auto;padding:0 4px;font-size:.82rem;font-weight:700;color:var(--tx);">Your STAR checklist</legend>
 <p style="font-size:.75rem;color:var(--tx3);margin:0 0 8px;">For this past-experience question, check each part you believe your answer includes. Your choices help you review your answer and do not raise your score.</p>
 <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:6px;">
 @foreach(['situation' => 'Situation: context', 'task' => 'Task: your responsibility', 'action' => 'Action: what you did', 'result' => 'Result: outcome or lesson'] as $part => $label)
 <label style="display:flex;align-items:center;gap:6px;font-size:.78rem;color:var(--tx2);">
 <input type="checkbox" data-star-part="{{ $part }}"> {{ $label }}
 </label>
 @endforeach
 </div>
</fieldset>
