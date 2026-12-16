<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $conn = Schema::connection('tenant');
        if (! $conn->hasTable('permissions') || ! $conn->hasTable('roles') || ! $conn->hasTable('role_permission')) {
            return;
        }

        $db = DB::connection('tenant');
        $now = now();

        $definitions = [
            [
                'key' => 'identity.settings.auth.manage',
                'name' => 'Manage Auth Tenant Settings',
                'description' => 'Manage authentication, registration, and token lifetime tenant settings.',
                'roles' => ['super_admin'],
            ],
            [
                'key' => 'identity.settings.appointments.manage',
                'name' => 'Manage Appointment Pool Settings',
                'description' => 'Manage appointments.staff_pool_scope tenant setting.',
                'roles' => ['super_admin', 'principal'],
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
                    'module' => 'identity',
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

    public function down(): void
    {
        $conn = Schema::connection('tenant');
        if ($conn->hasTable('permissions')) {
            DB::connection('tenant')->table('permissions')->whereIn('key', [
                'identity.settings.auth.manage',
                'identity.settings.appointments.manage',
            ])->delete();
        }
    }
};
