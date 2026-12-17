<?php

declare(strict_types=1);

use App\Core\Audit\AuditTrigger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_leave_requests', function (Blueprint $table) {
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

        DB::connection('tenant')->statement(
            "ALTER TABLE student_leave_requests ADD CONSTRAINT student_leave_requests_status_check CHECK (status IN ('pending', 'approved', 'rejected'))"
        );

        Schema::create('staff_leave_requests', function (Blueprint $table) {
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

        DB::connection('tenant')->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_funding_stream_check CHECK (funding_stream IN ('AIDED', 'SF', 'SHARED'))"
        );
        DB::connection('tenant')->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_leave_type_check CHECK (leave_type IN ('cl', 'ccl', 'duty', 'medical', 'special', 'lop'))"
        );
        DB::connection('tenant')->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_session_type_check CHECK (session_type IN ('full_day', 'fn', 'an'))"
        );
        DB::connection('tenant')->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_overall_status_check CHECK (overall_status IN ('pending_hod', 'pending_coordinator', 'pending_principal', 'approved', 'rejected'))"
        );
        DB::connection('tenant')->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_hod_status_check CHECK (hod_status IN ('pending', 'approved', 'rejected', 'na'))"
        );
        DB::connection('tenant')->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_final_approver_role_check CHECK (final_approver_role IN ('coordinator', 'principal'))"
        );
        DB::connection('tenant')->statement(
            "ALTER TABLE staff_leave_requests ADD CONSTRAINT staff_leave_requests_final_status_check CHECK (final_status IN ('pending', 'approved', 'rejected', 'na'))"
        );

        Schema::create('staff_ccl_credits', function (Blueprint $table) {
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

        DB::connection('tenant')->statement(
            "ALTER TABLE staff_ccl_credits ADD CONSTRAINT staff_ccl_credits_status_check CHECK (status IN ('active', 'used', 'expired'))"
        );

        AuditTrigger::attach(table: 'student_leave_requests', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'staff_leave_requests', secretColumns: [], piiColumns: []);
        AuditTrigger::attach(table: 'staff_ccl_credits', secretColumns: [], piiColumns: []);
    }

    public function down(): void
    {
        AuditTrigger::detach('staff_ccl_credits');
        AuditTrigger::detach('staff_leave_requests');
        AuditTrigger::detach('student_leave_requests');

        Schema::dropIfExists('staff_ccl_credits');
        Schema::dropIfExists('staff_leave_requests');
        Schema::dropIfExists('student_leave_requests');
    }
};
