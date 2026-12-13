<?php

declare(strict_types=1);

use App\Core\Audit\AuditTrigger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        // 1. Expand user_identifiers_kind_check to include sbte_number
        $db->statement('ALTER TABLE user_identifiers DROP CONSTRAINT IF EXISTS user_identifiers_kind_check');
        $db->statement(
            "ALTER TABLE user_identifiers ADD CONSTRAINT user_identifiers_kind_check CHECK (kind IN ('email', 'mobile', 'registration_number', 'admission_number', 'sbte_number'))"
        );

        // 2. students table
        $conn->create('students', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('home_department_id')->constrained('departments')->restrictOnDelete();
            $table->string('admission_number', 50)->unique();
            $table->string('registration_number', 50)->unique();
            $table->string('sbte_number', 50)->nullable();
            $table->smallInteger('admission_year');
            $table->string('admission_type', 20)->default('regular');
            $table->string('quota', 20)->nullable();
            $table->string('phone', 20)->nullable();
            $table->date('date_of_joining')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('guardian_name', 120)->nullable();
            $table->string('guardian_relationship', 50)->nullable();
            $table->string('guardian_mobile', 20)->nullable();
            $table->timestamps();

            $table->index('home_department_id');
        });

        $db->statement(
            "ALTER TABLE students ADD CONSTRAINT students_admission_type_check CHECK (admission_type IN ('regular', 'let'))"
        );
        $db->statement(
            'CREATE UNIQUE INDEX students_sbte_number_unique ON students (sbte_number) WHERE sbte_number IS NOT NULL'
        );

        AuditTrigger::attach(
            table: 'students',
            secretColumns: [],
            piiColumns: ['phone', 'date_of_birth', 'guardian_name', 'guardian_mobile'],
        );

        // 3. batch_enrollments table
        $conn->create('batch_enrollments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUlid('batch_id')->constrained('batches')->restrictOnDelete();
            $table->integer('roll_number')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('enrolled_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'is_active']);
        });

        $db->statement(
            'CREATE UNIQUE INDEX batch_enrollments_active_student_unique ON batch_enrollments (student_id) WHERE is_active = true'
        );
        $db->statement(
            'CREATE UNIQUE INDEX batch_enrollments_active_roll_unique ON batch_enrollments (batch_id, roll_number) WHERE is_active = true AND roll_number IS NOT NULL'
        );

        AuditTrigger::attach(
            table: 'batch_enrollments',
            secretColumns: [],
            piiColumns: [],
        );

        // 4. student_import_batches & student_import_rows
        $conn->create('student_import_batches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('batch_id')->constrained('batches')->restrictOnDelete();
            $table->string('filename', 255);
            $table->string('file_hash', 64);
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->string('status', 30)->default('previewed');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('warning_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('skipped_duplicate_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->jsonb('error_summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'status']);
        });

        $db->statement(
            "ALTER TABLE student_import_batches ADD CONSTRAINT student_import_batches_status_check CHECK (status IN ('previewed', 'queued', 'processing', 'completed', 'failed'))"
        );

        AuditTrigger::attach(
            table: 'student_import_batches',
            secretColumns: [],
            piiColumns: [],
        );

        $conn->create('student_import_rows', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('batch_id')->constrained('student_import_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('status', 30);
            $table->jsonb('payload');
            $table->jsonb('warnings')->nullable();
            $table->jsonb('errors')->nullable();
            $table->char('created_user_id', 26)->nullable();
            $table->char('created_student_id', 26)->nullable();
            $table->timestamps();

            $table->unique(['batch_id', 'row_number']);
            $table->index(['batch_id', 'status']);
        });

        $db->statement(
            "ALTER TABLE student_import_rows ADD CONSTRAINT student_import_rows_status_check CHECK (status IN ('valid', 'warning', 'invalid', 'duplicate', 'created', 'skipped', 'failed'))"
        );
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        $conn->dropIfExists('student_import_rows');
        $conn->dropIfExists('student_import_batches');
        $conn->dropIfExists('batch_enrollments');
        $conn->dropIfExists('students');

        $db->statement('ALTER TABLE user_identifiers DROP CONSTRAINT IF EXISTS user_identifiers_kind_check');
        $db->statement(
            "ALTER TABLE user_identifiers ADD CONSTRAINT user_identifiers_kind_check CHECK (kind IN ('email', 'mobile', 'registration_number', 'admission_number'))"
        );
    }
};
