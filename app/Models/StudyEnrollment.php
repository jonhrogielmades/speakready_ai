<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudyEnrollment extends Model
{
    protected $fillable = ['study_cohort_id', 'user_id'];

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(StudyCohort::class, 'study_cohort_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(StudyAssessment::class);
    }
}
