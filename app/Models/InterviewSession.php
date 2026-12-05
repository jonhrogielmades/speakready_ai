<?php

namespace App\Models;

use App\Support\InterviewerAvatar;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;

/** @property string|null $question_seniority */
class InterviewSession extends Model
{
    private static ?array $columnCache = null;

    protected $fillable = [
        'user_id',
        'game_level_id',
        'category_id',
        'difficulty',
        'target_position',
        'job_category',
        'question_seniority',
        'resume_text',
        'job_description',
        'num_questions',
        'coach_focus_mode',
        'response_mode',
        'interviewer_avatar',
        'tts_provider',
        'tts_model',
        'tts_voice',
        'interview_focus',
        'time_limit',
        'question_types',
        'ai_assistance_level',
        'live_feedback_mode',
        'pressure_mode',
        'assessment_mode',
        'accommodation_profile',
        'score_eligible',
        'status',
        'feedback_status',
        'feedback_failure_code',
        'feedback_attempts',
        'feedback_started_at',
        'feedback_completed_at',
        'feedback_input_fingerprint',
        'feedback_processing_token',
        'feedback_processing_started_at',
        'notes',
        'duration_seconds',
        'current_question_index',
        'session_state',
        'action_plan',
        'is_archived',
        'flag_reason',
    ];

    protected $casts = [
        'is_archived' => 'boolean',
        'duration_seconds' => 'integer',
        'current_question_index' => 'integer',
        'num_questions' => 'integer',
        'time_limit' => 'integer',
        'action_plan' => 'array',
        'accommodation_profile' => 'array',
        'score_eligible' => 'boolean',
        'pressure_mode' => 'boolean',
        'feedback_attempts' => 'integer',
        'feedback_started_at' => 'datetime',
        'feedback_completed_at' => 'datetime',
        'feedback_processing_started_at' => 'datetime',
    ];

    public static function hasColumn(string $column): bool
    {
        self::$columnCache ??= Schema::hasTable('interview_sessions')
            ? array_flip(Schema::getColumnListing('interview_sessions'))
            : [];

        return isset(self::$columnCache[$column]);
    }

    public static function flushColumnCache(): void
    {
        self::$columnCache = null;
    }

    public function scopeReadinessEligible($query)
    {
        return self::applyReadinessEligibility($query);
    }

    public static function applyReadinessEligibility($query, string $table = 'interview_sessions')
    {
        $hasScoreEligible = self::hasColumn('score_eligible');
        $hasAssessmentMode = self::hasColumn('assessment_mode');

        if (! $hasAssessmentMode) {
            return $query;
        }

        return $query->where(function ($inner) use ($table, $hasScoreEligible, $hasAssessmentMode) {
            if ($hasScoreEligible) {
                $inner->where($table.'.score_eligible', true);
            }

            if ($hasAssessmentMode) {
                $method = $hasScoreEligible ? 'orWhere' : 'where';
                $inner->{$method}($table.'.assessment_mode', 'legacy');
            }
        });
    }

    public function readinessScoreEligible(): bool
    {
        return (bool) ($this->getRawOriginal('score_eligible') ?? false)
            || $this->assessment_mode === 'legacy';
    }

    public function setAttribute($key, $value)
    {
        if ($this->isFillable($key) && ! self::hasColumn($key)) {
            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    public function getAssessmentModeAttribute($value): string
    {
        return $value ?: 'legacy';
    }

    public function getInterviewerAvatarAttribute($value): string
    {
        return InterviewerAvatar::normalize(is_string($value) ? $value : null);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function gameLevel()
    {
        return $this->belongsTo(GameLevel::class);
    }

    /** @return HasMany<InterviewAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(InterviewAnswer::class);
    }

    /** @return HasOne<Score, $this> */
    public function score(): HasOne
    {
        return $this->hasOne(Score::class);
    }

    /** @return HasOne<Feedback, $this> */
    public function feedback(): HasOne
    {
        return $this->hasOne(Feedback::class);
    }
}
