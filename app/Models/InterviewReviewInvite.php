<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InterviewReviewInvite extends Model
{
    protected $fillable = [
        'interview_session_id', 'reviewer_user_id', 'invited_by_user_id',
        'reviewer_role', 'revoked_at',
    ];

    protected $casts = ['revoked_at' => 'datetime'];

    public function session()
    {
        return $this->belongsTo(InterviewSession::class, 'interview_session_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    public function feedback()
    {
        return $this->hasMany(InterviewReviewFeedback::class, 'invite_id');
    }
}
