<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_cohorts', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedSmallInteger('graduation_year');
            $table->string('target_position');
            $table->string('difficulty', 20);
            $table->unsignedTinyInteger('question_count');
            $table->json('question_types');
            $table->string('response_mode', 20);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('study_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_cohort_id')->constrained('study_cohorts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['study_cohort_id', 'user_id']);
        });

        Schema::create('study_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_enrollment_id')->constrained('study_enrollments')->cascadeOnDelete();
            $table->string('phase', 8);
            $table->foreignId('interview_session_id')->constrained('interview_sessions')->cascadeOnDelete();
            $table->unsignedTinyInteger('self_reported_confidence');
            $table->unsignedInteger('score_version');
            $table->string('assessment_mode', 40);
            $table->json('measurement');
            $table->timestamp('captured_at');
            $table->timestamps();
            $table->unique(['study_enrollment_id', 'phase']);
            $table->unique('interview_session_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_assessments');
        Schema::dropIfExists('study_enrollments');
        Schema::dropIfExists('study_cohorts');
    }
};
