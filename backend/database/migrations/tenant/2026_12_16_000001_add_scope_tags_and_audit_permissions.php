<?php

declare(strict_types=1);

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

        // Expand-only migration: add nullable scope-tag columns and composite indexes
        // without altering or locking existing columns/rows.
        $conn->table('activity_log', function (Blueprint $table): void {
            $table->string('department_scope_label', 64)->nullable();
            $table->string('batch_scope_label', 64)->nullable();
            $table->string('subject_user_id', 36)->nullable();

            $table->index(['department_scope_label', 'created_at'], 'activity_log_dept_scope_created_at_index');
            $table->index(['batch_scope_label', 'created_at'], 'activity_log_batch_scope_created_at_index');
            $table->index(['subject_user_id', 'created_at'], 'activity_log_subject_user_created_at_index');
        });

        $db = DB::connection('tenant');
        if (! $conn->hasTable('permissions') || ! $conn->hasTable('roles') || ! $conn->hasTable('role_permission')) {
            return;
        }

        $now = now();

        // Grant identity.audit.view to hod, gen_dept_coordinator, and tutor.
        // academic_coordinator, lecturer, and student are intentionally excluded in W1a-1.
        $auditPerm = $db->table('permissions')->where('key', 'identity.audit.view')->first();
        if ($auditPerm !== null) {
            foreach (['hod', 'gen_dept_coordinator', 'tutor'] as $roleKey) {
                $role = $db->table('roles')->where('key', $roleKey)->first();
                if ($role !== null) {
                    $db->table('role_permission')->insertOrIgnore([
                        'role_id' => $role->id,
                        'permission_id' => $auditPerm->id,
                    ]);
                }
            }
        }

        // Separate forensic DB change-tracking permission (db_audit_events).
        // Not bound to any standard workspace role by default (ADR-0017 §6).
        $forensicPerm = $db->table('permissions')->where('key', 'audit.forensic.view')->first();
        if ($forensicPerm === null) {
            $db->table('permissions')->insert([
                'id' => (string) Str::ulid(),
                'key' => 'audit.forensic.view',
                'name' => 'Forensic DB Audit View',
                'module' => 'identity',
                'description' => 'Narrowly granted permission to read forensic db_audit_events change-tracking records.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');

        if ($conn->hasTable('activity_log')) {
            $conn->table('activity_log', function (Blueprint $table): void {
                $table->dropIndex('activity_log_dept_scope_created_at_index');
                $table->dropIndex('activity_log_batch_scope_created_at_index');
                $table->dropIndex('activity_log_subject_user_created_at_index');
                $table->dropColumn([
                    'department_scope_label',
                    'batch_scope_label',
                    'subject_user_id',
                ]);
            });
        }

        if ($conn->hasTable('permissions')) {
            DB::connection('tenant')->table('permissions')->where('key', 'audit.forensic.view')->delete();
        }
    }
};
