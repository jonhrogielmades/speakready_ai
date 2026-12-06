<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property bool $is_reusable */
class Question extends Model
{
    protected $fillable = [
        'category_id',
        'question_text',
        'difficulty',
        'interview_session_id',
        'type',
        'status',
        'expected_guide',
        'industry',
        'seniority',
        'exemplar_answer',
        'mapped_skills',
        'source_name',
        'source_url',
        'source_type',
        'ai_provider',
        'target_position',
        'position_key',
        'language_code',
        'reuse_context_key',
        'is_reusable',
    ];

    protected $casts = [
        'mapped_skills' => 'array',
        'is_reusable' => 'boolean',
    ];

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function answers()
    {
        return $this->hasMany(InterviewAnswer::class);
    }
}
