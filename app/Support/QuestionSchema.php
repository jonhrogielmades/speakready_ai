<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class QuestionSchema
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

        if (! Schema::hasTable('questions')) {
            if ($createIfMissing && Schema::hasTable('categories')) {
                self::createTable();
            }

            self::$checked = true;
            self::$ready = $createIfMissing && Schema::hasTable('questions');

            return;
        }

        $missing = self::missingColumns([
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
            'created_at',
            'updated_at',
        ]);

        if ($missing !== []) {
            Schema::table('questions', function (Blueprint $table) use ($missing): void {
                if (self::isMissing($missing, 'category_id')) {
                    self::foreignId($table, 'category_id', 'categories', true);
                }
                if (self::isMissing($missing, 'question_text')) {
                    $table->text('question_text')->nullable();
                }
                if (self::isMissing($missing, 'difficulty')) {
                    $table->string('difficulty')->default('medium');
                }
                if (self::isMissing($missing, 'interview_session_id')) {
                    self::foreignId($table, 'interview_session_id', 'interview_sessions', true);
                }
                if (self::isMissing($missing, 'type')) {
                    $table->string('type')->default('Behavioral');
                }
                if (self::isMissing($missing, 'status')) {
                    $table->string('status')->default('active');
                }
                if (self::isMissing($missing, 'expected_guide')) {
                    $table->text('expected_guide')->nullable();
                }
                if (self::isMissing($missing, 'industry')) {
                    $table->string('industry')->nullable()->index();
                }
                if (self::isMissing($missing, 'seniority')) {
                    $table->string('seniority', 16)->nullable()->index();
                }
                if (self::isMissing($missing, 'exemplar_answer')) {
                    $table->text('exemplar_answer')->nullable();
                }
                if (self::isMissing($missing, 'mapped_skills')) {
                    $table->json('mapped_skills')->nullable();
                }
                if (self::isMissing($missing, 'source_name')) {
                    $table->string('source_name')->nullable();
                }
                if (self::isMissing($missing, 'source_url')) {
                    $table->text('source_url')->nullable();
                }
                if (self::isMissing($missing, 'source_type')) {
                    $table->string('source_type')->nullable();
                }
                if (self::isMissing($missing, 'ai_provider')) {
                    $table->string('ai_provider')->nullable()->index();
                }
                if (self::isMissing($missing, 'target_position')) {
                    $table->string('target_position')->nullable();
                }
                if (self::isMissing($missing, 'position_key')) {
                    $table->string('position_key')->nullable()->index();
                }
                if (self::isMissing($missing, 'language_code')) {
                    $table->string('language_code', 16)->nullable();
                }
                if (self::isMissing($missing, 'reuse_context_key')) {
                    $table->string('reuse_context_key', 64)->nullable();
                }
                if (self::isMissing($missing, 'is_reusable')) {
                    $table->boolean('is_reusable')->default(false);
                }
                if (self::isMissing($missing, 'created_at')) {
                    $table->timestamp('created_at')->nullable();
                }
                if (self::isMissing($missing, 'updated_at')) {
                    $table->timestamp('updated_at')->nullable();
                }
            });
        }

        self::$checked = true;
        self::$ready = true;
    }

    public static function hasRequiredColumns(): bool
    {
        return Schema::hasTable('questions')
            && self::missingColumns([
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
                'created_at',
                'updated_at',
            ]) === [];
    }

    private static function createTable(): void
    {
        Schema::create('questions', function (Blueprint $table): void {
            $table->id();
            self::foreignId($table, 'category_id', 'categories');
            $table->text('question_text');
            $table->string('difficulty')->default('medium');
            self::foreignId($table, 'interview_session_id', 'interview_sessions', true);
            $table->string('type')->default('Behavioral');
            $table->string('status')->default('active');
            $table->text('expected_guide')->nullable();
            $table->string('industry')->nullable()->index();
            $table->string('seniority', 16)->nullable()->index();
            $table->text('exemplar_answer')->nullable();
            $table->json('mapped_skills')->nullable();
            $table->string('source_name')->nullable();
            $table->text('source_url')->nullable();
            $table->string('source_type')->nullable();
            $table->string('ai_provider')->nullable()->index();
            $table->string('target_position')->nullable();
            $table->string('position_key')->nullable()->index();
            $table->string('language_code', 16)->nullable();
            $table->string('reuse_context_key', 64)->nullable();
            $table->boolean('is_reusable')->default(false);
            $table->timestamps();
        });
    }

    private static function foreignId(Blueprint $table, string $column, string $relatedTable, bool $nullable = false): void
    {
        if (Schema::hasTable($relatedTable)) {
            $definition = $table->foreignId($column);

            if ($nullable) {
                $definition->nullable();
            }

            $definition->constrained($relatedTable)->cascadeOnDelete();

            return;
        }

        $definition = $table->unsignedBigInteger($column);

        if ($nullable) {
            $definition->nullable();
        }
    }

    private static function missingColumns(array $columns): array
    {
        return array_values(array_filter(
            $columns,
            fn (string $column): bool => ! Schema::hasColumn('questions', $column)
        ));
    }

    private static function isMissing(array $missing, string $column): bool
    {
        return in_array($column, $missing, true);
    }
}
