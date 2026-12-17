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

        $conn->create('student_leave_requests', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUlid('batch_id')->constrained('batches')->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->foreignUlid('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reviewer_remarks')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'status']);
        });

        $db->statement(
            "ALTER TABLE student_leave_requests ADD CONSTRAINT student_leave_requests_status_check CHECK (status IN ('pending', 'approved', 'rejected'))"
        );

        $conn->create('staff_leave_requests', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->string('leave_code', 32)->unique();
            $table->foreignUlid('staff_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('department_id')->constrained('departments')->restrictOnDelete();
            $table->string('funding_stream', 16);
            $table->string('leave_type', 20);
            $table->date('from_date');
            $table->date('to_date');
            $table->string('session_type', 16)->default('full_day');
            $table->decimal('total_days', 4, 1);
            $table->text('reason');
            $table->jsonb('work_arrangement')->nullable();
            $table->string('overall_status', 32)->default('pending_hod');
            $table->string('hod_status', 16)->default('pending');
            $table->foreignUlid('hod_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('hod_remarks')->nullable();
            $table->timestamp('hod_acted_at')->nullable();
            $table->string('final_approver_role', 20);
            $table->string('final_status', 16)->default('pending');
            $table->foreignUlid('final_approver_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('final_remarks')->nullable();
            $table->timestamp('final_acted_at')->nullable();
            $table->timestamps();

            $table->index(['staff_user_id', 'overall_status']);
            $table->index(['department_id', 'overall_status']);
        });

        $db->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_funding_stream_check CHECK (funding_stream IN ('AIDED', 'SF', 'SHARED'))"
        );
        $db->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_leave_type_check CHECK (leave_type IN ('cl', 'ccl', 'duty', 'medical', 'special', 'lop'))"
        );
        $db->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_session_type_check CHECK (session_type IN ('full_day', 'fn', 'an'))"
        );
        $db->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_overall_status_check CHECK (overall_status IN ('pending_hod', 'pending_coordinator', 'pending_principal', 'approved', 'rejected'))"
        );
        $db->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_hod_status_check CHECK (hod_status IN ('pending', 'approved', 'rejected', 'na'))"
        );
        $db->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_final_approver_role_check CHECK (final_approver_role IN ('coordinator', 'principal'))"
        );
        $db->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_final_status_check CHECK (final_status IN ('pending', 'approved', 'rejected', 'na'))"
        );

        $conn->create('staff_ccl_credits', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->foreignUlid('staff_user_id')->constrained('users')->cascadeOnDelete();
            $table->date('duty_date');
            $table->decimal('earned_days', 3, 1);
            $table->decimal('used_days', 3, 1)->default(0);
            $table->date('valid_until');
            $table->string('reason', 255);
            $table->foreignUlid('credited_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['staff_user_id', 'status']);
        });

        $db->statement(
            "ALTER TABLE staff_ccl_credits ADD CONSTRAINT staff_ccl_credits_status_check CHECK (status IN ('active', 'used', 'expired'))"
        );

        AuditTrigger::attach(table: 'student_leave_requests', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'staff_leave_requests', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'staff_ccl_credits', secretColumns: [], piiColumns: []);

        if ($conn->hasTable('permissions') && $conn->hasTable('roles') && $conn->hasTable('role_permission')) {
            $now = now();
            $definitions = [
                [
                    'key' => 'leave.student.view',
                    'name' => 'View Student Leaves',
                    'description' => 'View student leave requests.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'leave.student.apply',
                    'name' => 'Apply Student Leave',
                    'description' => 'Submit student leave requests.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'leave.student.review',
                    'name' => 'Review Student Leave',
                    'description' => 'Approve or reject student leave requests.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor'],
                ],
                [
                    'key' => 'leave.staff.view',
                    'name' => 'View Staff Leaves',
                    'description' => 'View staff leave requests.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor', 'lecturer'],
                ],
                [
                    'key' => 'leave.staff.apply',
                    'name' => 'Apply Staff Leave',
                    'description' => 'Submit staff leave requests.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'tutor', 'lecturer'],
                ],
                [
                    'key' => 'leave.staff.approve_hod',
                    'name' => 'Approve Staff Leave (Tier 1 HOD)',
                    'description' => 'Approve or reject staff leave requests at HOD tier.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator'],
                ],
                [
                    'key' => 'leave.staff.approve_final',
                    'name' => 'Approve Staff Leave (Final Tier)',
                    'description' => 'Grant final approval for staff leave requests.',
                    'roles' => ['super_admin', 'principal', 'academic_coordinator'],
                ],
                [
                    'key' => 'leave.ccl.manage',
                    'name' => 'Manage CCL Credits',
                    'description' => 'View and issue staff compensatory casual leave credits.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator'],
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
                        'module' => 'leave',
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
        $conn->dropIfExists('staff_ccl_credits');
        $conn->dropIfExists('staff_leave_requests');
        $conn->dropIfExists('student_leave_requests');
    }
};
