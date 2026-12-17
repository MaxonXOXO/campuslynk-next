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
        Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('course_offering_id')->constrained('course_offerings')->cascadeOnDelete();
            $table->foreignUlid('batch_id')->constrained('batches')->cascadeOnDelete();
            $table->foreignUlid('sub_batch_id')->nullable()->constrained('sub_batches')->cascadeOnDelete();
            $table->foreignUlid('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->date('session_date');
            $table->smallInteger('period_number');
            $table->text('topics_covered')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamps();

            $table->index(['batch_id', 'session_date']);
            $table->index(['course_offering_id', 'session_date']);
        });

        DB::statement('ALTER TABLE attendance_sessions ADD CONSTRAINT attendance_sessions_period_number_check CHECK (period_number BETWEEN 1 AND 10)');
        DB::statement("ALTER TABLE attendance_sessions ADD CONSTRAINT attendance_sessions_status_check CHECK (status IN ('open', 'locked'))");

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('attendance_session_id')->constrained('attendance_sessions')->cascadeOnDelete();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('remarks', 255)->nullable();
            $table->timestamps();

            $table->unique(['attendance_session_id', 'student_id']);
        });

        DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT attendance_records_status_check CHECK (status IN ('present', 'absent', 'duty_leave'))");

        Schema::create('special_attendances', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUlid('batch_id')->constrained('batches')->cascadeOnDelete();
            $table->smallInteger('semester');
            $table->date('duty_date');
            $table->string('duty_type', 32);
            $table->smallInteger('credited_hours');
            $table->string('reason', 255);
            $table->string('reference_no', 80)->nullable();
            $table->foreignUlid('approved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('approved');
            $table->timestamps();

            $table->index(['batch_id', 'semester']);
            $table->index(['student_id', 'semester']);
        });

        DB::statement('ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_semester_check CHECK (semester BETWEEN 1 AND 6)');
        DB::statement("ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_duty_type_check CHECK (duty_type IN ('official_duty', 'ncc_nss', 'sports', 'medical_grace', 'principal_special'))");
        DB::statement('ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_credited_hours_check CHECK (credited_hours BETWEEN 1 AND 10)');
        DB::statement("ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_status_check CHECK (status IN ('approved', 'revoked'))");

        AuditTrigger::attach(table: 'attendance_sessions', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'attendance_records', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'special_attendances', secretColumns: [], piiColumns: []);

        if (Schema::hasTable('permissions')) {
            $permissions = [
                ['name' => 'attendance.sessions.view', 'module' => 'attendance', 'description' => 'View attendance sessions'],
                ['name' => 'attendance.sessions.mark', 'module' => 'attendance', 'description' => 'Mark attendance sessions'],
                ['name' => 'attendance.sessions.lock', 'module' => 'attendance', 'description' => 'Lock attendance sessions'],
                ['name' => 'attendance.special.manage', 'module' => 'attendance', 'description' => 'Manage special attendances'],
                ['name' => 'attendance.reports.view', 'module' => 'attendance', 'description' => 'View attendance reports and summaries'],
            ];

            foreach ($permissions as $perm) {
                DB::table('permissions')->updateOrInsert(['name' => $perm['name']], $perm + ['created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('special_attendances');
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('attendance_sessions');
    }
};
