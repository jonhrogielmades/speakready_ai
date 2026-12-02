<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class InterviewAnswer extends Model
{
    private static ?array $columnCache = null;

    protected $fillable = [
        'interview_session_id',
        'retry_of_answer_id',
        'attempt_number',
        'question_id',
        'answer_text',
        'delivery_transcript',
        'transcript_timeline',
        'paste_event_count',
        'pasted_character_count',
        'ai_generated_likelihood',
        'answer_integrity_flags',
        'observation_data',
        'pronunciation_analysis',
        'pronunciation_score',
        'voice_recording_disk',
        'voice_recording_path',
        'voice_recording_mime_type',
        'voice_recording_byte_size',
        'voice_recording_original_name',
        'voice_recording_transcription_status',
        'voice_recording_transcription_source',
        'voice_recording_uploaded_at',
        'coaching_feedback',
        'response_mode',
        'ai_feedback',
        'better_sample_answer',
        'follow_up_question',
        'score',
        'is_skipped',
        'timed_out',
        'elapsed_seconds',
        'voice_duration',
        'wpm',
        'filler_words_count',
        'pause_count',
        'eye_contact_score',
        'posture_score',
        'clarity_score',
        'relevance_score',
        'confidence_score',
        'self_reported_confidence',
        'scoring_confidence',
        'grammar_score',
        'audit_status',
        'flagged_reason',
        'star_analysis',
        'star_self_assessment',
        'recommendation_text',
        'evidence_map',
        'rubric_level',
        'improved_answer_source',
        'ai_provider',
    ];

    protected $casts = [
        'star_analysis' => 'array',
        'star_self_assessment' => 'array',
        'transcript_timeline' => 'array',
        'answer_integrity_flags' => 'array',
        'observation_data' => 'array',
        'pronunciation_analysis' => 'array',
        'coaching_feedback' => 'array',
        'is_skipped' => 'boolean',
        'timed_out' => 'boolean',
        'evidence_map' => 'array',
        'voice_recording_uploaded_at' => 'datetime',
    ];

    public static function hasColumn(string $column): bool
    {
        self::$columnCache ??= Schema::hasTable('interview_answers')
            ? array_flip(Schema::getColumnListing('interview_answers'))
            : [];

        return isset(self::$columnCache[$column]);
    }

    public static function flushColumnCache(): void
    {
        self::$columnCache = null;
    }

    public function setAttribute($key, $value)
    {
        if ($this->isFillable($key) && ! self::hasColumn($key)) {
            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    /** @return BelongsTo<InterviewSession, $this> */
    public function interviewSession(): BelongsTo
    {
        return $this->belongsTo(InterviewSession::class);
    }

    public function originalAnswer()
    {
        return $this->belongsTo(self::class, 'retry_of_answer_id');
    }

    /** @return HasMany<self, $this> */
    public function retryAttempts(): HasMany
    {
        return $this->hasMany(self::class, 'retry_of_answer_id')->orderBy('attempt_number');
    }

    public function auditLogs()
    {
        return $this->hasMany(FeedbackAuditLog::class);
    }

    public function scopeFlagged($query)
    {
        return $query->where('audit_status', 'flagged');
    }

    public function scopePending($query)
    {
        return $query->where('audit_status', 'under_review');
    }
}
