<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('interview_review_videos')) {
            Schema::create('interview_review_videos', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('interview_session_id')->constrained('interview_sessions')->cascadeOnDelete();
                $table->foreignId('interview_answer_id')->unique()->constrained('interview_answers')->cascadeOnDelete();
                $table->string('disk', 32)->default('local');
                $table->string('path');
                $table->string('mime_type', 64);
                $table->unsignedInteger('byte_size');
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->unsignedInteger('reported_duration_seconds')->nullable();
                $table->timestamp('recorded_at')->nullable();
                $table->timestamps();
            });

        }

        if (! Schema::hasTable('interview_review_invites')) {
            Schema::create('interview_review_invites', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('interview_session_id')->constrained('interview_sessions')->cascadeOnDelete();
                $table->foreignId('reviewer_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('invited_by_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('reviewer_role', 20);
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }
        // Explicit short name also permits resuming a MySQL migration interrupted
        // after table creation (MySQL DDL is not transactionally rolled back).
        if (! Schema::hasIndex('interview_review_invites', ['interview_session_id', 'reviewer_user_id'], 'unique')) {
            Schema::table('interview_review_invites', function (Blueprint $table): void {
                $table->unique(['interview_session_id', 'reviewer_user_id'], 'review_invites_session_reviewer_unique');
            });
        }

        if (! Schema::hasTable('interview_review_feedback')) {
            Schema::create('interview_review_feedback', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('review_video_id')->constrained('interview_review_videos')->cascadeOnDelete();
                $table->foreignId('invite_id')->constrained('interview_review_invites')->cascadeOnDelete();
                $table->foreignId('reviewer_user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedTinyInteger('clarity_score');
                $table->unsignedTinyInteger('relevance_score');
                $table->unsignedTinyInteger('professionalism_score');
                $table->unsignedTinyInteger('star_score')->nullable();
                $table->text('overall_comment')->nullable();
                $table->timestamp('submitted_at');
                $table->timestamps();
                $table->unique(['review_video_id', 'invite_id']);
            });

        }

        if (! Schema::hasTable('interview_review_timecodes')) {
            Schema::create('interview_review_timecodes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('review_feedback_id')->constrained('interview_review_feedback')->cascadeOnDelete();
                $table->unsignedInteger('at_seconds');
                $table->text('comment');
                $table->timestamps();
                $table->index(['review_feedback_id', 'at_seconds']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('interview_review_timecodes');
        Schema::dropIfExists('interview_review_feedback');
        Schema::dropIfExists('interview_review_invites');
        Schema::dropIfExists('interview_review_videos');
    }
};
