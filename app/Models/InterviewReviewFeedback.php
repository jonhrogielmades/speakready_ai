<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InterviewReviewFeedback extends Model
{
    protected $fillable = [
        'review_video_id', 'invite_id', 'reviewer_user_id', 'clarity_score',
        'relevance_score', 'professionalism_score', 'star_score',
        'overall_comment', 'submitted_at',
    ];

    protected $casts = ['submitted_at' => 'datetime'];

    public function timecodes()
    {
        return $this->hasMany(InterviewReviewTimecode::class, 'review_feedback_id')->orderBy('at_seconds');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }
}
