<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InterviewReviewTimecode extends Model
{
    protected $fillable = ['review_feedback_id', 'at_seconds', 'comment'];
}
