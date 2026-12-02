<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        // MariaDB may retain columns after an interrupted migration. Add only
        // missing columns so a retry can finish without discarding evidence.
        $columns = [
            'instructor_affiliation' => fn (Blueprint $table) => $table->string('instructor_affiliation', 160)->nullable(),
            'instructor_verification_basis' => fn (Blueprint $table) => $table->text('instructor_verification_basis')->nullable(),
            'instructor_verified_at' => fn (Blueprint $table) => $table->timestamp('instructor_verified_at')->nullable(),
            'instructor_verified_by_user_id' => fn (Blueprint $table) => $table->unsignedBigInteger('instructor_verified_by_user_id')->nullable(),
            'instructor_verification_revoked_at' => fn (Blueprint $table) => $table->timestamp('instructor_verification_revoked_at')->nullable(),
            'instructor_verification_revoked_by_user_id' => fn (Blueprint $table) => $table->unsignedBigInteger('instructor_verification_revoked_by_user_id')->nullable(),
        ];

        foreach ($columns as $name => $addColumn) {
            if (! Schema::hasColumn('users', $name)) {
                Schema::table('users', $addColumn);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $columns = [
            'instructor_affiliation',
            'instructor_verification_basis',
            'instructor_verified_at',
            'instructor_verified_by_user_id',
            'instructor_verification_revoked_at',
            'instructor_verification_revoked_by_user_id',
        ];
        $existing = array_values(array_filter($columns, fn (string $name): bool => Schema::hasColumn('users', $name)));
        if ($existing !== []) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn($existing));
        }
    }
};
