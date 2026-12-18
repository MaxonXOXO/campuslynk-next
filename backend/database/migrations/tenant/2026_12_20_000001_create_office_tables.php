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

        if (! $conn->hasTable('office_requests')) {
            $conn->create('office_requests', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->char('student_id', 26)->nullable();
                $table->char('requested_by_user_id', 26);
                $table->string('request_type', 40);
                $table->text('purpose');
                $table->string('status', 24)->default('pending');
                $table->string('serial_number', 64)->nullable()->unique();
                $table->char('handled_by_user_id', 26)->nullable();
                $table->timestamp('handled_at')->nullable();
                $table->text('remarks')->nullable();
                $table->timestamps();

                $table->foreign('student_id')->references('id')->on('students')->nullOnDelete();
                $table->foreign('requested_by_user_id')->references('id')->on('users')->restrictOnDelete();
                $table->foreign('handled_by_user_id')->references('id')->on('users')->nullOnDelete();
            });

            $db->statement("ALTER TABLE office_requests ADD CONSTRAINT chk_office_request_type CHECK (request_type IN ('bonafide', 'transfer_certificate', 'conduct', 'course_completion', 'fee_clearance', 'other'))");
            $db->statement("ALTER TABLE office_requests ADD CONSTRAINT chk_office_request_status CHECK (status IN ('pending', 'under_review', 'approved', 'issued', 'rejected'))");

            AuditTrigger::attach(table: 'office_requests', secretColumns: [], piiColumns: []);
        }

        if (! $conn->hasTable('office_settings')) {
            $conn->create('office_settings', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->string('key', 80)->unique();
                $table->text('value')->nullable();
                $table->char('updated_by_user_id', 26)->nullable();
                $table->timestamps();

                $table->foreign('updated_by_user_id')->references('id')->on('users')->nullOnDelete();
            });

            AuditTrigger::attach(table: 'office_settings', secretColumns: [], piiColumns: []);

            $db->table('office_settings')->insertOrIgnore([
                [
                    'id' => (string) Str::ulid(),
                    'key' => 'sf_office_leave_year_start',
                    'value' => '2026-01-01',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'id' => (string) Str::ulid(),
                    'key' => 'sf_office_leave_year_end',
                    'value' => '2026-12-31',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'id' => (string) Str::ulid(),
                    'key' => 'sf_office_annual_cl_quota',
                    'value' => '12',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'id' => (string) Str::ulid(),
                    'key' => 'sf_office_ccl_validity_days',
                    'value' => '90',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);
        }

        if ($conn->hasTable('permissions') && $conn->hasTable('roles') && $conn->hasTable('role_permission')) {
            $definitions = [
                [
                    'key' => 'office.requests.view',
                    'name' => 'View Office Requests',
                    'module' => 'office',
                    'description' => 'View office requests.',
                    'roles' => ['principal', 'sf_office', 'academic_coordinator', 'hod', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'office.requests.create',
                    'name' => 'Create Office Requests',
                    'module' => 'office',
                    'description' => 'Create office requests.',
                    'roles' => ['principal', 'sf_office', 'academic_coordinator', 'hod', 'tutor', 'lecturer', 'student'],
                ],
                [
                    'key' => 'office.requests.manage',
                    'name' => 'Manage Office Requests',
                    'module' => 'office',
                    'description' => 'Review and manage office requests.',
                    'roles' => ['principal', 'sf_office', 'academic_coordinator', 'hod'],
                ],
                [
                    'key' => 'office.sf_settings.manage',
                    'name' => 'Manage Office Settings',
                    'module' => 'office',
                    'description' => 'Manage office settings.',
                    'roles' => ['principal', 'sf_office', 'academic_coordinator', 'hod'],
                ],
            ];

            $now = now();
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
        $conn->dropIfExists('office_settings');
        $conn->dropIfExists('office_requests');
    }
};
