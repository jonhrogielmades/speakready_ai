<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudyCohort extends Model
{
    protected $fillable = ['name', 'graduation_year', 'target_position', 'difficulty', 'question_count', 'question_types', 'response_mode', 'created_by'];

    protected $casts = ['graduation_year' => 'integer', 'question_count' => 'integer', 'question_types' => 'array'];

    /** @return HasMany<StudyEnrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(StudyEnrollment::class);
    }
}
