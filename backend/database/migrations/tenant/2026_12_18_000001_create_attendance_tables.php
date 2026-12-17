<?php

declare(strict_types=1);

use App\Core\Audit\AuditTrigger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        $conn->create('attendance_sessions', function (Blueprint $table): void {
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

        $db->statement('ALTER TABLE attendance_sessions ADD CONSTRAINT attendance_sessions_period_number_check CHECK (period_number BETWEEN 1 AND 10)');
        $db->statement("ALTER TABLE attendance_sessions ADD CONSTRAINT attendance_sessions_status_check CHECK (status IN ('open', 'locked'))");

        $conn->create('attendance_records', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('attendance_session_id')->constrained('attendance_sessions')->cascadeOnDelete();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('remarks', 255)->nullable();
            $table->timestamps();

            $table->unique(['attendance_session_id', 'student_id']);
        });

        $db->statement("ALTER TABLE attendance_records ADD CONSTRAINT attendance_records_status_check CHECK (status IN ('present', 'absent', 'duty_leave'))");

        $conn->create('special_attendances', function (Blueprint $table): void {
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

        $db->statement('ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_semester_check CHECK (semester BETWEEN 1 AND 6)');
        $db->statement("ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_duty_type_check CHECK (duty_type IN ('official_duty', 'ncc_nss', 'sports', 'medical_grace', 'principal_special'))");
        $db->statement('ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_credited_hours_check CHECK (credited_hours BETWEEN 1 AND 10)');
        $db->statement("ALTER TABLE special_attendances ADD CONSTRAINT special_attendances_status_check CHECK (status IN ('approved', 'revoked'))");

        AuditTrigger::attach(table: 'attendance_sessions', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'attendance_records', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'special_attendances', secretColumns: [], piiColumns: []);

        if ($conn->hasTable('permissions') && $conn->hasTable('roles') && $conn->hasTable('role_permission')) {
            $now = now();
            $definitions = [
                [
                    'key' => 'attendance.sessions.view',
                    'name' => 'View Attendance Sessions',
                    'description' => 'View attendance sessions and logs.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'attendance.sessions.mark',
                    'name' => 'Mark Attendance Sessions',
                    'description' => 'Mark and update class attendance sessions.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer'],
                ],
                [
                    'key' => 'attendance.sessions.lock',
                    'name' => 'Lock Attendance Sessions',
                    'description' => 'Lock attendance sessions against further edits.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor'],
                ],
                [
                    'key' => 'attendance.special.manage',
                    'name' => 'Manage Special Attendance',
                    'description' => 'Grant and revoke special/duty attendance credits.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor'],
                ],
                [
                    'key' => 'attendance.reports.view',
                    'name' => 'View Attendance Reports',
                    'description' => 'View attendance summaries and R21/R26 eligibility tiers.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
            ];

            foreach ($definitions as $def) {
                $perm = $db->table('permissions')->where('key', $def['key'])->first();
                if ($perm === null) {
                    $permId = (string) Str::ulid();
                    $db->table('permissions')->insert([
                        'id' => $permId,
                        'key' => $def['key'],
                        'name' => $def['name'],
                        'module' => 'attendance',
                        'description' => $def['description'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $permId = $perm->id;
                }

                foreach ($def['roles'] as $roleKey) {
                    $role = $db->table('roles')->where('key', $roleKey)->first();
                    if ($role !== null) {
                        $db->table('role_permission')->insertOrIgnore([
                            'role_id' => $role->id,
                            'permission_id' => $permId,
                        ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');
        $conn->dropIfExists('special_attendances');
        $conn->dropIfExists('attendance_records');
        $conn->dropIfExists('attendance_sessions');
    }
};
