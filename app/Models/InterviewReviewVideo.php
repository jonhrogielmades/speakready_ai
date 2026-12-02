<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InterviewReviewVideo extends Model
{
    protected $fillable = [
        'interview_session_id', 'interview_answer_id', 'disk', 'path',
        'mime_type', 'byte_size', 'duration_seconds', 'reported_duration_seconds', 'recorded_at',
    ];

    protected $casts = ['recorded_at' => 'datetime'];

    /** @return BelongsTo<InterviewAnswer, $this> */
    public function answer(): BelongsTo
    {
        return $this->belongsTo(InterviewAnswer::class, 'interview_answer_id');
    }

    /** @return BelongsTo<InterviewSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(InterviewSession::class, 'interview_session_id');
    }

    /** @return HasMany<InterviewReviewFeedback, $this> */
    public function feedback(): HasMany
    {
        return $this->hasMany(InterviewReviewFeedback::class, 'review_video_id');
    }
}
