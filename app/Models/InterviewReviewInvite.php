<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InterviewReviewInvite extends Model
{
    protected $fillable = [
        'interview_session_id', 'reviewer_user_id', 'invited_by_user_id',
        'reviewer_role', 'revoked_at',
    ];

    protected $casts = ['revoked_at' => 'datetime'];

    /** @return BelongsTo<InterviewSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(InterviewSession::class, 'interview_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    /** @return HasMany<InterviewReviewFeedback, $this> */
    public function feedback(): HasMany
    {
        return $this->hasMany(InterviewReviewFeedback::class, 'invite_id');
    }
}
