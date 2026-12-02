<div class="db-section active" id="sec-admin-review-instructors">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
        <div>
            <h1 class="h3 fw-bold mb-2">Instructor verification</h1>
            <p class="mb-0" style="color:var(--tx2);">Verify a career adviser or instructor before students can invite them in the instructor role. Peer invitations need no verification.</p>
        </div>
        <a href="{{ route('admin.users.index') }}" class="btn btn-outline-secondary">Back to users</a>
    </div>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

    <div class="card mb-4" style="background:var(--sf);color:var(--tx);border-color:var(--bd);">
        <div class="card-body">
            <p class="mb-2">An administrator must independently check the person's affiliation and instructor or career-adviser credentials before verifying. Record what you checked below. The account holder cannot grant this status to themselves.</p>
            <p class="mb-0 small" style="color:var(--tx2);">Revoking verification immediately closes all active instructor invitations and video access. Existing peer invitations remain active.</p>
        </div>
    </div>

    <form method="GET" action="{{ route('admin.review-instructors.index') }}" class="d-flex gap-2 mb-4">
        <input type="search" name="search" class="form-control" value="{{ $search }}" maxlength="160" placeholder="Search name, email, or affiliation" aria-label="Search instructors">
        <button type="submit" class="btn btn-outline-primary">Search</button>
    </form>

    @forelse($users as $user)
        <div class="card mb-3" style="background:var(--sf);color:var(--tx);border-color:var(--bd);">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h2 class="h5 fw-bold mb-1">{{ $user->name }}</h2>
                        <div class="small" style="color:var(--tx2);">{{ $user->email }} · Account {{ $user->status }}</div>
                    </div>
                    @if($user->isVerifiedInstructor())
                        <span class="badge text-bg-success">Verified instructor</span>
                    @elseif($user->instructor_verification_revoked_at)
                        <span class="badge text-bg-secondary">Verification revoked</span>
                    @else
                        <span class="badge text-bg-secondary">Not verified</span>
                    @endif
                </div>

                @if($user->instructor_verified_at)
                    <p class="small mb-1"><strong>Affiliation:</strong> {{ $user->instructor_affiliation }}</p>
                    <p class="small mb-1"><strong>Verification record:</strong> {{ $user->instructor_verification_basis }}</p>
                    <p class="small mb-3" style="color:var(--tx2);">Verified {{ $user->instructor_verified_at->format('M j, Y g:i A') }} by admin #{{ $user->instructor_verified_by_user_id }}@if($user->instructor_verification_revoked_at) · Revoked {{ $user->instructor_verification_revoked_at->format('M j, Y g:i A') }} by admin #{{ $user->instructor_verification_revoked_by_user_id }}@endif</p>
                @endif

                @if($user->instructor_verified_at && ! $user->instructor_verification_revoked_at)
                    <form method="POST" action="{{ route('admin.review-instructors.revoke', $user) }}" onsubmit="return confirm('Revoke this verification and all active instructor invitations?');">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm">Revoke instructor verification</button>
                    </form>
                @elseif($user->status === 'active')
                    <form method="POST" action="{{ route('admin.review-instructors.verify', $user) }}" class="row g-2">
                        @csrf
                        <div class="col-md-5"><label class="form-label" for="affiliation-{{ $user->id }}">Verified affiliation</label><input id="affiliation-{{ $user->id }}" name="affiliation" type="text" class="form-control" required minlength="3" maxlength="160" value="{{ $user->instructor_affiliation }}" placeholder="University or organization"></div>
                        <div class="col-md-7"><label class="form-label" for="basis-{{ $user->id }}">How credentials were checked (admin only)</label><input id="basis-{{ $user->id }}" name="verification_basis" type="text" class="form-control" required minlength="10" maxlength="1000" placeholder="For example: university directory and direct confirmation"></div>
                        <div class="col-12"><label class="form-check-label"><input type="checkbox" name="verification_confirmed" value="1" class="form-check-input me-1" required> I independently checked this person's affiliation and qualifications.</label></div>
                        <div class="col-12"><button type="submit" class="btn btn-primary btn-sm">Verify instructor</button></div>
                    </form>
                @else
                    <p class="small mb-0" style="color:var(--tx2);">Activate this account before verification.</p>
                @endif
            </div>
        </div>
    @empty
        <div class="alert alert-info">No matching user accounts.</div>
    @endforelse

    {{ $users->links() }}
</div>
