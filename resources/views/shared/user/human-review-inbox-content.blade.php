<div class="container py-4" style="max-width:900px;color:var(--tx);">
    <h1 class="h3 fw-bold">Review invitations</h1>
    <p style="color:var(--tx2);">Interview owners have invited you to review their private answer videos.</p>
    @forelse($invites as $invite)
        <div class="card mb-3" style="background:var(--sf);color:var(--tx);border-color:var(--bd);"><div class="card-body d-flex justify-content-between align-items-center gap-3 flex-wrap">
            <div><strong>{{ $invite->session?->user?->name ?? 'Interview owner' }}</strong> invited you as a {{ $invite->reviewer_role }}.<br><small style="color:var(--tx3);">{{ $invite->created_at?->format('M j, Y g:i A') }}</small></div>
            <a class="btn btn-primary" href="{{ route('interview.human-review.invite', $invite) }}">Open review</a>
        </div></div>
    @empty
        <p>No active review invitations.</p>
    @endforelse
</div>
