<div class="db-section active animate-fade-up" id="review-invitations-page">
    <header class="sr-page-hero review-invitations-hero">
        <div class="sr-page-hero-inner">
            <div class="sr-page-hero-copy">
                <span class="review-invitations-hero-icon" aria-hidden="true"><i class="fa-solid fa-users"></i></span>
                <div>
                    <h1 class="sr-page-hero-title text-gradient-primary">Review invitations</h1>
                    <p class="sr-page-hero-subtitle">Private answer videos shared with you for peer or instructor feedback.</p>
                </div>
            </div>
        </div>
        <svg class="sr-page-hero-art" viewBox="0 0 220 150" aria-hidden="true">
            <defs>
                <linearGradient id="reviewInvitePanel" x1="40" y1="18" x2="182" y2="132" gradientUnits="userSpaceOnUse">
                    <stop stop-color="#F8FAFF"/><stop offset="1" stop-color="#DBEAFE"/>
                </linearGradient>
                <linearGradient id="reviewInvitePlay" x1="126" y1="45" x2="182" y2="103" gradientUnits="userSpaceOnUse">
                    <stop stop-color="#3B82F6"/><stop offset="1" stop-color="#06B6D4"/>
                </linearGradient>
            </defs>
            <rect x="34" y="25" width="154" height="104" rx="19" fill="url(#reviewInvitePanel)" stroke="#BFDBFE" stroke-width="3"/>
            <circle cx="79" cy="70" r="18" fill="#93C5FD"/>
            <path d="M51 108c2-18 14-28 28-28s26 10 28 28" fill="#60A5FA"/>
            <circle cx="150" cy="73" r="31" fill="url(#reviewInvitePlay)"/>
            <path d="m143 59 22 14-22 14V59Z" fill="#fff"/>
            <path d="M38 139h40M155 139h27" stroke="#93C5FD" stroke-width="5" stroke-linecap="round" opacity=".7"/>
        </svg>
    </header>

    <div class="review-invitations-heading">
        <div>
            <span class="review-invitations-eyebrow">Review workspace</span>
            <h2>Invitations to review</h2>
        </div>
        <span class="review-invitations-count">{{ $invites->count() }} active {{ \Illuminate\Support\Str::plural('invitation', $invites->count()) }}</span>
    </div>

    <div class="review-invitations-list">
        @forelse($invites as $invite)
            @php($ownerName = $invite->session?->user?->name ?? 'Interview owner')
            <article class="review-invitation-card">
                <div class="review-invitation-owner">
                    <span class="review-invitation-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($ownerName, 0, 1)) }}</span>
                    <div class="review-invitation-copy">
                        <span class="review-invitation-label">Invitation from</span>
                        <h3>{{ $ownerName }}</h3>
                        <p>{{ $invite->session?->target_position ?: 'Interview answer videos' }}</p>
                    </div>
                </div>
                <div class="review-invitation-details">
                    <span class="review-invitation-role"><i class="fa-solid {{ $invite->reviewer_role === 'instructor' ? 'fa-chalkboard-user' : 'fa-user-group' }}" aria-hidden="true"></i>{{ $invite->reviewer_role === 'instructor' ? 'Verified instructor' : 'Peer reviewer' }}</span>
                    <span class="review-invitation-date"><i class="fa-regular fa-clock" aria-hidden="true"></i>Invited <time datetime="{{ $invite->created_at?->toIso8601String() }}">{{ $invite->created_at?->format('M j, Y g:i A') }}</time></span>
                </div>
                <a class="review-invitation-open" href="{{ route('interview.human-review.invite', $invite) }}" aria-label="Open review invitation from {{ $ownerName }}">
                    Open review <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                </a>
            </article>
        @empty
            <section class="review-invitations-empty" aria-labelledby="review-invitations-empty-title">
                <div class="review-invitations-empty-icon" aria-hidden="true"><i class="fa-solid fa-users"></i><span><i class="fa-solid fa-play"></i></span></div>
                <span class="review-invitations-empty-kicker">Your review inbox</span>
                <h3 id="review-invitations-empty-title">No active review invitations</h3>
                <p>When an interview owner invites you, their private answer videos will appear here for you to review.</p>
                <div class="review-invitations-empty-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>Ask the owner to invite the email address on your SpeakReady account.</span></div>
            </section>
        @endforelse
    </div>
</div>
