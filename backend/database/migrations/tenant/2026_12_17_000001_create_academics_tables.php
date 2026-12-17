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

        // 1. courses
        $conn->create('courses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('regulation_id')->constrained('regulations')->restrictOnDelete();
            $table->foreignUlid('department_id')->constrained('departments')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name', 180);
            $table->string('short_name', 40)->nullable();
            $table->string('course_type', 24)->default('theory');
            $table->smallInteger('semester');
            $table->decimal('credits', 4, 1)->default(3.0);
            $table->smallInteger('hours_per_week')->default(3);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['regulation_id', 'code']);
            $table->index(['department_id', 'semester']);
        });

        $db->statement(
            "ALTER TABLE courses ADD CONSTRAINT courses_course_type_check CHECK (course_type IN ('theory', 'practical', 'workshop', 'drawing', 'seminar', 'project', 'audit'))"
        );
        $db->statement(
            'ALTER TABLE courses ADD CONSTRAINT courses_semester_check CHECK (semester BETWEEN 1 AND 6)'
        );

        AuditTrigger::attach(
            table: 'courses',
            secretColumns: [],
            piiColumns: [],
        );

        // 2. course_offerings
        $conn->create('course_offerings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $table->foreignUlid('batch_id')->constrained('batches')->cascadeOnDelete();
            $table->foreignUlid('course_id')->constrained('courses')->restrictOnDelete();
            $table->smallInteger('semester');
            $table->string('status', 24)->default('active');
            $table->timestamps();

            $table->unique(['batch_id', 'course_id', 'semester']);
            $table->index(['academic_year_id', 'batch_id']);
        });

        $db->statement(
            'ALTER TABLE course_offerings ADD CONSTRAINT course_offerings_semester_check CHECK (semester BETWEEN 1 AND 6)'
        );
        $db->statement(
            "ALTER TABLE course_offerings ADD CONSTRAINT course_offerings_status_check CHECK (status IN ('planned', 'active', 'completed', 'archived'))"
        );

        AuditTrigger::attach(
            table: 'course_offerings',
            secretColumns: [],
            piiColumns: [],
        );

        // 3. course_assignments
        $conn->create('course_assignments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('course_offering_id')->constrained('course_offerings')->cascadeOnDelete();
            $table->foreignUlid('staff_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('sub_batch_id')->nullable()->constrained('sub_batches')->cascadeOnDelete();
            $table->string('role', 24)->default('primary');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['course_offering_id', 'is_active']);
            $table->index(['staff_user_id', 'is_active']);
        });

        $db->statement(
            "ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_role_check CHECK (role IN ('primary', 'co_teacher', 'lab_instructor'))"
        );

        AuditTrigger::attach(
            table: 'course_assignments',
            secretColumns: [],
            piiColumns: [],
        );

        // 4. timetable_slots
        $conn->create('timetable_slots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $table->foreignUlid('batch_id')->constrained('batches')->cascadeOnDelete();
            $table->foreignUlid('sub_batch_id')->nullable()->constrained('sub_batches')->cascadeOnDelete();
            $table->foreignUlid('course_offering_id')->constrained('course_offerings')->cascadeOnDelete();
            $table->foreignUlid('staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->smallInteger('day_of_week'); // 1=Mon..6=Sat
            $table->smallInteger('period_number');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('room', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['batch_id', 'day_of_week', 'period_number']);
            $table->index(['staff_user_id', 'day_of_week', 'period_number']);
        });

        $db->statement(
            'ALTER TABLE timetable_slots ADD CONSTRAINT timetable_slots_day_of_week_check CHECK (day_of_week BETWEEN 1 AND 6)'
        );
        $db->statement(
            'ALTER TABLE timetable_slots ADD CONSTRAINT timetable_slots_period_number_check CHECK (period_number BETWEEN 1 AND 10)'
        );

        AuditTrigger::attach(
            table: 'timetable_slots',
            secretColumns: [],
            piiColumns: [],
        );

        // 5. academic_calendar_events
        $conn->create('academic_calendar_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('academic_year_id')->constrained('academic_years')->cascadeOnDelete();
            $table->foreignUlid('department_id')->nullable()->constrained('departments')->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('event_type', 32)->default('academic');
            $table->date('start_date');
            $table->date('end_date');
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index(['academic_year_id', 'start_date']);
        });

        $db->statement(
            "ALTER TABLE academic_calendar_events ADD CONSTRAINT academic_calendar_events_type_check CHECK (event_type IN ('academic', 'holiday', 'exam', 'internal', 'other'))"
        );

        AuditTrigger::attach(
            table: 'academic_calendar_events',
            secretColumns: [],
            piiColumns: [],
        );

        // 6. Insert permissions & map to roles
        if ($conn->hasTable('permissions') && $conn->hasTable('roles') && $conn->hasTable('role_permission')) {
            $now = now();
            $definitions = [
                [
                    'key' => 'academics.courses.view',
                    'name' => 'View Courses',
                    'description' => 'View curriculum courses and details.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'academics.courses.manage',
                    'name' => 'Manage Courses',
                    'description' => 'Create, update, and manage courses and regulations.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator'],
                ],
                [
                    'key' => 'academics.offerings.view',
                    'name' => 'View Course Offerings',
                    'description' => 'View course offerings per batch and semester.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'academics.offerings.manage',
                    'name' => 'Manage Course Offerings',
                    'description' => 'Create and configure course offerings.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator'],
                ],
                [
                    'key' => 'academics.assignments.manage',
                    'name' => 'Manage Course Assignments',
                    'description' => 'Assign staff teachers to course offerings.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator'],
                ],
                [
                    'key' => 'academics.timetable.view',
                    'name' => 'View Timetable',
                    'description' => 'View class and personal timetables.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'academics.timetable.manage',
                    'name' => 'Manage Timetable',
                    'description' => 'Create and update timetable periods and slots.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator'],
                ],
                [
                    'key' => 'academics.calendar.view',
                    'name' => 'View Academic Calendar',
                    'description' => 'View academic calendar events and holidays.',
                    'roles' => ['super_admin', 'principal', 'hod', 'academic_coordinator', 'gen_dept_coordinator', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'academics.calendar.manage',
                    'name' => 'Manage Academic Calendar',
                    'description' => 'Create and manage academic calendar events.',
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
                        'module' => 'academics',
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
        $db = DB::connection('tenant');

        if ($conn->hasTable('permissions')) {
            $db->table('permissions')->where('module', 'academics')->delete();
        }

        $conn->dropIfExists('academic_calendar_events');
        $conn->dropIfExists('timetable_slots');
        $conn->dropIfExists('course_assignments');
        $conn->dropIfExists('course_offerings');
        $conn->dropIfExists('courses');
    }
};
