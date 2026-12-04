<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudyAssessment extends Model
{
    protected $fillable = ['study_enrollment_id', 'phase', 'interview_session_id', 'self_reported_confidence', 'score_version', 'assessment_mode', 'measurement', 'captured_at'];

    protected $casts = ['self_reported_confidence' => 'integer', 'score_version' => 'integer', 'measurement' => 'array', 'captured_at' => 'datetime'];

    /** @return BelongsTo<StudyEnrollment, $this> */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudyEnrollment::class, 'study_enrollment_id');
    }

    /** @return BelongsTo<InterviewSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(InterviewSession::class, 'interview_session_id');
    }
}
