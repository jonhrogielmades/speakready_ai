<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('game_answers') && ! Schema::hasColumn('game_answers', 'star_self_assessment')) {
            Schema::table('game_answers', fn (Blueprint $table) => $table->json('star_self_assessment')->nullable());
        }

        if (Schema::hasTable('interview_answers') && ! Schema::hasColumn('interview_answers', 'star_self_assessment')) {
            Schema::table('interview_answers', fn (Blueprint $table) => $table->json('star_self_assessment')->nullable());
        }

        if (Schema::hasTable('questions')) {
            $missing = array_filter(['industry', 'seniority', 'exemplar_answer'],
                fn (string $column): bool => ! Schema::hasColumn('questions', $column));
            if ($missing !== []) {
                Schema::table('questions', function (Blueprint $table) use ($missing): void {
                    if (in_array('industry', $missing, true)) $table->string('industry')->nullable()->index();
                    if (in_array('seniority', $missing, true)) $table->string('seniority', 16)->nullable()->index();
                    if (in_array('exemplar_answer', $missing, true)) $table->text('exemplar_answer')->nullable();
                });
            }
        }

        if (Schema::hasTable('interview_sessions') && ! Schema::hasColumn('interview_sessions', 'question_seniority')) {
            Schema::table('interview_sessions', fn (Blueprint $table) => $table->string('question_seniority', 16)->default('all'));
        }
    }

    public function down(): void
    {
        foreach (['game_answers' => ['star_self_assessment'], 'interview_answers' => ['star_self_assessment'], 'questions' => ['industry', 'seniority', 'exemplar_answer'], 'interview_sessions' => ['question_seniority']] as $tableName => $columns) {
            if (! Schema::hasTable($tableName)) continue;
            $existing = array_filter($columns, fn (string $column): bool => Schema::hasColumn($tableName, $column));
            if ($existing !== []) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn(array_values($existing)));
            }
        }
    }
};
