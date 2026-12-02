<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InterviewReviewFeedback extends Model
{
    protected $fillable = [
        'review_video_id', 'invite_id', 'reviewer_user_id', 'clarity_score',
        'relevance_score', 'professionalism_score', 'star_score',
        'overall_comment', 'submitted_at',
    ];

    protected $casts = ['submitted_at' => 'datetime'];

    /** @return HasMany<InterviewReviewTimecode, $this> */
    public function timecodes(): HasMany
    {
        return $this->hasMany(InterviewReviewTimecode::class, 'review_feedback_id')->orderBy('at_seconds');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }
}
