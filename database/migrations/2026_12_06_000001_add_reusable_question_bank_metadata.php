<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('questions')) {
            return;
        }

        foreach ([
            'target_position' => fn (Blueprint $table) => $table->string('target_position')->nullable(),
            'position_key' => fn (Blueprint $table) => $table->string('position_key')->nullable(),
            'language_code' => fn (Blueprint $table) => $table->string('language_code', 16)->nullable(),
            'reuse_context_key' => fn (Blueprint $table) => $table->string('reuse_context_key', 64)->nullable(),
            'is_reusable' => fn (Blueprint $table) => $table->boolean('is_reusable')->default(false),
        ] as $column => $definition) {
            if (! Schema::hasColumn('questions', $column)) {
                Schema::table('questions', $definition);
            }
        }

        if (! Schema::hasIndex('questions', 'questions_bank_position_reuse_index')) {
            Schema::table('questions', fn (Blueprint $table) => $table->index(
                ['category_id', 'position_key', 'is_reusable'],
                'questions_bank_position_reuse_index'
            ));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('questions')) {
            return;
        }

        Schema::table('questions', function (Blueprint $table): void {
            if (Schema::hasIndex('questions', 'questions_bank_position_reuse_index')) {
                $table->dropIndex('questions_bank_position_reuse_index');
            }
            $columns = array_filter([
                'target_position', 'position_key', 'language_code',
                'reuse_context_key', 'is_reusable',
            ], fn (string $column): bool => Schema::hasColumn('questions', $column));
            if ($columns !== []) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
