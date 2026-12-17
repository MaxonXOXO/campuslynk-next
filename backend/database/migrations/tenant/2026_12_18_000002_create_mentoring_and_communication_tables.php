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

        // 1. mentoring_diaries
        $conn->create('mentoring_diaries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUlid('mentor_user_id')->constrained('users')->restrictOnDelete();
            $table->smallInteger('semester');
            $table->date('meeting_date');
            $table->string('meeting_mode', 24);
            $table->string('discussion_category', 80);
            $table->text('summary_notes');
            $table->text('action_plan')->nullable();
            $table->boolean('is_confidential')->default(false);
            $table->string('entry_source', 20)->default('staff');
            $table->string('approval_status', 20)->default('approved');
            $table->timestamps();

            $table->index(['student_id', 'semester']);
            $table->index(['mentor_user_id', 'meeting_date']);
        });

        $db->statement(
            'ALTER TABLE mentoring_diaries ADD CONSTRAINT mentoring_diaries_semester_check CHECK (semester BETWEEN 1 AND 6)'
        );
        $db->statement(
            "ALTER TABLE mentoring_diaries ADD CONSTRAINT mentoring_diaries_meeting_mode_check CHECK (meeting_mode IN ('in_person', 'phone', 'online'))"
        );
        $db->statement(
            "ALTER TABLE mentoring_diaries ADD CONSTRAINT mentoring_diaries_entry_source_check CHECK (entry_source IN ('staff', 'student'))"
        );
        $db->statement(
            "ALTER TABLE mentoring_diaries ADD CONSTRAINT mentoring_diaries_approval_status_check CHECK (approval_status IN ('pending', 'approved', 'rejected'))"
        );

        AuditTrigger::attach(
            table: 'mentoring_diaries',
            secretColumns: [],
            piiColumns: [],
        );

        // 2. mentoring_interventions
        $conn->create('mentoring_interventions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignUlid('initiated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->smallInteger('semester');
            $table->string('risk_category', 80);
            $table->string('severity', 20);
            $table->text('description');
            $table->text('action_taken')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['student_id', 'status']);
        });

        $db->statement(
            'ALTER TABLE mentoring_interventions ADD CONSTRAINT mentoring_interventions_semester_check CHECK (semester BETWEEN 1 AND 6)'
        );
        $db->statement(
            "ALTER TABLE mentoring_interventions ADD CONSTRAINT mentoring_interventions_severity_check CHECK (severity IN ('low', 'medium', 'high', 'critical'))"
        );
        $db->statement(
            "ALTER TABLE mentoring_interventions ADD CONSTRAINT mentoring_interventions_status_check CHECK (status IN ('open', 'in_progress', 'resolved', 'closed'))"
        );

        AuditTrigger::attach(
            table: 'mentoring_interventions',
            secretColumns: [],
            piiColumns: [],
        );

        // 3. notices
        $conn->create('notices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('published_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('department_id')->nullable()->constrained('departments')->cascadeOnDelete();
            $table->foreignUlid('batch_id')->nullable()->constrained('batches')->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('body');
            $table->string('category', 24)->default('general');
            $table->string('audience', 24)->default('all');
            $table->boolean('is_pinned')->default(false);
            $table->timestamp('published_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['audience', 'published_at']);
        });

        $db->statement(
            "ALTER TABLE notices ADD CONSTRAINT notices_category_check CHECK (category IN ('general', 'academic', 'exam', 'event', 'urgent'))"
        );
        $db->statement(
            "ALTER TABLE notices ADD CONSTRAINT notices_audience_check CHECK (audience IN ('all', 'staff', 'students', 'parents'))"
        );

        AuditTrigger::attach(
            table: 'notices',
            secretColumns: [],
            piiColumns: [],
        );

        // 4. Seed Permissions
        if ($conn->hasTable('permissions') && $conn->hasTable('roles') && $conn->hasTable('role_permission')) {
            $now = now();
            $definitions = [
                [
                    'key' => 'mentoring.diaries.view',
                    'name' => 'View Mentoring Diaries',
                    'module' => 'mentoring',
                    'description' => 'View mentoring diaries and interventions.',
                    'roles' => ['super_admin', 'principal', 'hod', 'tutor', 'mentor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'mentoring.diaries.manage',
                    'name' => 'Manage Mentoring Diaries',
                    'module' => 'mentoring',
                    'description' => 'Create, approve, and manage mentoring diaries.',
                    'roles' => ['super_admin', 'principal', 'hod', 'tutor', 'mentor'],
                ],
                [
                    'key' => 'mentoring.interventions.manage',
                    'name' => 'Manage Mentoring Interventions',
                    'module' => 'mentoring',
                    'description' => 'Create and resolve mentoring interventions.',
                    'roles' => ['super_admin', 'principal', 'hod', 'tutor', 'mentor'],
                ],
                [
                    'key' => 'communication.notices.view',
                    'name' => 'View Notices',
                    'module' => 'communication',
                    'description' => 'View published notices and circulars.',
                    'roles' => ['super_admin', 'principal', 'hod', 'tutor', 'mentor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'communication.notices.manage',
                    'name' => 'Manage Notices',
                    'module' => 'communication',
                    'description' => 'Publish, update, pin, and delete notices.',
                    'roles' => ['super_admin', 'principal', 'hod'],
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
                        'module' => $def['module'],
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
        $conn->dropIfExists('notices');
        $conn->dropIfExists('mentoring_interventions');
        $conn->dropIfExists('mentoring_diaries');
    }
};
