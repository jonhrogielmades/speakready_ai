<?php

namespace App\Support;

use App\Models\InterviewSession;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InterviewSessionSchema
{
    private static bool $checked = false;
    private static bool $ready = false;

    public static function ensure(bool $force = false, bool $createIfMissing = true): void
    {
        if (! $force && ! app()->runningUnitTests() && ! app()->runningInConsole()
            && ! filter_var(env('RUN_SCHEMA_REPAIRS_ON_REQUEST', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        if (! $force && self::$checked && self::$ready && ! app()->runningUnitTests()) {
            return;
        }

        if (! Schema::hasTable('interview_sessions')) {
            if ($createIfMissing) {
                self::createTable();
            }

            self::$checked = true;
            self::$ready = $createIfMissing;
            self::flushModelColumnCache();

            return;
        }

        $missing = self::missingColumns(self::requiredColumns());
        if ($missing !== []) {
            Schema::table('interview_sessions', function (Blueprint $table) use ($missing): void {
                self::addMissingColumns($table, $missing);
            });
        }

        self::normalizeDefaults();

        self::$checked = true;
        self::$ready = true;
        self::flushModelColumnCache();
    }

    public static function hasRequiredColumns(): bool
    {
        return Schema::hasTable('interview_sessions')
            && self::missingColumns(self::requiredColumns()) === [];
    }

    private static function createTable(): void
    {
        Schema::create('interview_sessions', function (Blueprint $table): void {
            $table->id();
            self::foreignId($table, 'user_id', 'users');
            self::foreignId($table, 'game_level_id', 'game_levels', true);
            self::foreignId($table, 'category_id', 'categories', true);
            $table->string('difficulty')->default('medium');
            $table->string('target_position')->nullable();
            $table->string('job_category', 100)->nullable();
            $table->string('question_seniority', 16)->default('all');
            $table->longText('resume_text')->nullable();
            $table->longText('job_description')->nullable();
            $table->integer('num_questions')->default(5);
            $table->string('coach_focus_mode')->default('balanced');
            $table->string('response_mode')->default('text');
            $table->string('interviewer_avatar', 40)->default(InterviewerAvatar::DEFAULT);
            $table->string('tts_provider', 32)->nullable();
            $table->string('tts_model')->nullable();
            $table->string('tts_voice')->nullable();
            $table->string('interview_focus')->nullable();
            $table->integer('time_limit')->default(0);
            $table->string('question_types')->nullable();
            $table->string('ai_assistance_level')->default('standard');
            $table->string('live_feedback_mode')->default('coaching');
            $table->boolean('pressure_mode')->default(false);
            $table->string('assessment_mode')->default('legacy');
            $table->json('accommodation_profile')->nullable();
            $table->boolean('score_eligible')->default(false);
            $table->string('status')->default('pending');
            $table->string('feedback_status', 24)->nullable();
            $table->string('feedback_failure_code', 80)->nullable();
            $table->unsignedInteger('feedback_attempts')->default(0);
            $table->timestamp('feedback_started_at')->nullable();
            $table->timestamp('feedback_completed_at')->nullable();
            $table->string('feedback_input_fingerprint', 64)->nullable();
            $table->string('feedback_processing_token', 64)->nullable();
            $table->timestamp('feedback_processing_started_at')->nullable();
            $table->text('notes')->nullable();
            $table->integer('duration_seconds')->default(0);
            $table->integer('current_question_index')->default(0);
            $table->longText('session_state')->nullable();
            $table->json('action_plan')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->string('flag_reason')->nullable();
            $table->timestamps();
        });
    }

    /**
     * @param  array<int, string>  $missing
     */
    private static function addMissingColumns(Blueprint $table, array $missing): void
    {
        if (self::isMissing($missing, 'user_id')) {
            self::foreignId($table, 'user_id', 'users', true);
        }
        if (self::isMissing($missing, 'game_level_id')) {
            self::foreignId($table, 'game_level_id', 'game_levels', true);
        }
        if (self::isMissing($missing, 'category_id')) {
            self::foreignId($table, 'category_id', 'categories', true);
        }
        if (self::isMissing($missing, 'difficulty')) {
            $table->string('difficulty')->default('medium');
        }
        if (self::isMissing($missing, 'target_position')) {
            $table->string('target_position')->nullable();
        }
        if (self::isMissing($missing, 'job_category')) {
            $table->string('job_category', 100)->nullable();
        }
        if (self::isMissing($missing, 'question_seniority')) {
            $table->string('question_seniority', 16)->default('all');
        }
        if (self::isMissing($missing, 'resume_text')) {
            $table->longText('resume_text')->nullable();
        }
        if (self::isMissing($missing, 'job_description')) {
            $table->longText('job_description')->nullable();
        }
        if (self::isMissing($missing, 'num_questions')) {
            $table->integer('num_questions')->default(5);
        }
        if (self::isMissing($missing, 'coach_focus_mode')) {
            $table->string('coach_focus_mode')->default('balanced');
        }
        if (self::isMissing($missing, 'response_mode')) {
            $table->string('response_mode')->default('text');
        }
        if (self::isMissing($missing, 'interviewer_avatar')) {
            $table->string('interviewer_avatar', 40)->default(InterviewerAvatar::DEFAULT);
        }
        if (self::isMissing($missing, 'tts_provider')) {
            $table->string('tts_provider', 32)->nullable();
        }
        if (self::isMissing($missing, 'tts_model')) {
            $table->string('tts_model')->nullable();
        }
        if (self::isMissing($missing, 'tts_voice')) {
            $table->string('tts_voice')->nullable();
        }
        if (self::isMissing($missing, 'interview_focus')) {
            $table->string('interview_focus')->nullable();
        }
        if (self::isMissing($missing, 'time_limit')) {
            $table->integer('time_limit')->default(0);
        }
        if (self::isMissing($missing, 'question_types')) {
            $table->string('question_types')->nullable();
        }
        if (self::isMissing($missing, 'ai_assistance_level')) {
            $table->string('ai_assistance_level')->default('standard');
        }
        if (self::isMissing($missing, 'live_feedback_mode')) {
            $table->string('live_feedback_mode')->default('coaching');
        }
        if (self::isMissing($missing, 'pressure_mode')) {
            $table->boolean('pressure_mode')->default(false);
        }
        if (self::isMissing($missing, 'assessment_mode')) {
            $table->string('assessment_mode')->default('legacy');
        }
        if (self::isMissing($missing, 'accommodation_profile')) {
            $table->json('accommodation_profile')->nullable();
        }
        if (self::isMissing($missing, 'score_eligible')) {
            $table->boolean('score_eligible')->default(false);
        }
        if (self::isMissing($missing, 'status')) {
            $table->string('status')->default('pending');
        }
        if (self::isMissing($missing, 'feedback_status')) {
            $table->string('feedback_status', 24)->nullable();
        }
        if (self::isMissing($missing, 'feedback_failure_code')) {
            $table->string('feedback_failure_code', 80)->nullable();
        }
        if (self::isMissing($missing, 'feedback_attempts')) {
            $table->unsignedInteger('feedback_attempts')->default(0);
        }
        if (self::isMissing($missing, 'feedback_started_at')) {
            $table->timestamp('feedback_started_at')->nullable();
        }
        if (self::isMissing($missing, 'feedback_completed_at')) {
            $table->timestamp('feedback_completed_at')->nullable();
        }
        if (self::isMissing($missing, 'feedback_input_fingerprint')) {
            $table->string('feedback_input_fingerprint', 64)->nullable();
        }
        if (self::isMissing($missing, 'feedback_processing_token')) {
            $table->string('feedback_processing_token', 64)->nullable();
        }
        if (self::isMissing($missing, 'feedback_processing_started_at')) {
            $table->timestamp('feedback_processing_started_at')->nullable();
        }
        if (self::isMissing($missing, 'notes')) {
            $table->text('notes')->nullable();
        }
        if (self::isMissing($missing, 'duration_seconds')) {
            $table->integer('duration_seconds')->default(0);
        }
        if (self::isMissing($missing, 'current_question_index')) {
            $table->integer('current_question_index')->default(0);
        }
        if (self::isMissing($missing, 'session_state')) {
            $table->longText('session_state')->nullable();
        }
        if (self::isMissing($missing, 'action_plan')) {
            $table->json('action_plan')->nullable();
        }
        if (self::isMissing($missing, 'is_archived')) {
            $table->boolean('is_archived')->default(false);
        }
        if (self::isMissing($missing, 'flag_reason')) {
            $table->string('flag_reason')->nullable();
        }
        if (self::isMissing($missing, 'created_at')) {
            $table->timestamp('created_at')->nullable();
        }
        if (self::isMissing($missing, 'updated_at')) {
            $table->timestamp('updated_at')->nullable();
        }
    }

    private static function normalizeDefaults(): void
    {
        foreach (self::columnDefaults() as $column => $default) {
            if (Schema::hasColumn('interview_sessions', $column)) {
                DB::table('interview_sessions')->whereNull($column)->update([$column => $default]);
            }
        }
    }

    private static function foreignId(Blueprint $table, string $column, string $relatedTable, bool $nullable = false): void
    {
        if (Schema::hasTable($relatedTable)) {
            $definition = $table->foreignId($column);

            if ($nullable) {
                $definition->nullable();
            }

            $definition->constrained($relatedTable);
            $nullable ? $definition->nullOnDelete() : $definition->cascadeOnDelete();

            return;
        }

        $definition = $table->unsignedBigInteger($column);

        if ($nullable) {
            $definition->nullable();
        }
    }

    /**
     * @return array<int, string>
     */
    private static function requiredColumns(): array
    {
        return [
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
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function columnDefaults(): array
    {
        return [
            'difficulty' => 'medium',
            'num_questions' => 5,
            'coach_focus_mode' => 'balanced',
            'response_mode' => 'text',
            'interviewer_avatar' => InterviewerAvatar::DEFAULT,
            'time_limit' => 0,
            'ai_assistance_level' => 'standard',
            'live_feedback_mode' => 'coaching',
            'pressure_mode' => false,
            'assessment_mode' => 'legacy',
            'score_eligible' => false,
            'status' => 'pending',
            'feedback_attempts' => 0,
            'duration_seconds' => 0,
            'current_question_index' => 0,
            'is_archived' => false,
        ];
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<int, string>
     */
    private static function missingColumns(array $columns): array
    {
        return array_values(array_filter(
            $columns,
            fn (string $column): bool => ! Schema::hasColumn('interview_sessions', $column)
        ));
    }

    /**
     * @param  array<int, string>  $missing
     */
    private static function isMissing(array $missing, string $column): bool
    {
        return in_array($column, $missing, true);
    }

    private static function flushModelColumnCache(): void
    {
        if (method_exists(InterviewSession::class, 'flushColumnCache')) {
            InterviewSession::flushColumnCache();
        }
    }
}
