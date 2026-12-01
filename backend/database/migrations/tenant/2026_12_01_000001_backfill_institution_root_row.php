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
        if (! $conn->hasTable('institution')) {
            return;
        }

        $db = DB::connection('tenant');
        if ($db->table('institution')->exists()) {
            return;
        }

        // Only backfill already-bootstrapped tenants (those with an institution role assignment
        // or a saved institution_profile setting), leaving fresh unseeded test databases untouched.
        $instRole = $conn->hasTable('role_assignments')
            ? $db->table('role_assignments')->where('scope_type', 'institution')->orderBy('id')->first(['scope_label'])
            : null;

        $profileRow = $conn->hasTable('tenant_settings')
            ? $db->table('tenant_settings')->where('key', 'institution_profile')->first(['value'])
            : null;

        if ($instRole === null && $profileRow === null) {
            return;
        }

        $profile = [];
        if ($profileRow !== null && is_string($profileRow->value ?? null)) {
            $decoded = json_decode($profileRow->value, true);
            if (is_array($decoded)) {
                $profile = $decoded;
            }
        }

        $rawScopeLabel = ($instRole !== null && is_string($instRole->scope_label ?? null) && trim($instRole->scope_label) !== '')
            ? trim($instRole->scope_label)
            : 'i_institution';
        $scopeLabel = substr(strtolower((string) preg_replace('/[^a-zA-Z0-9_]/', '_', $rawScopeLabel)), 0, 32);

        $slugSuffix = preg_replace('/^i_/', '', $scopeLabel) ?: 'institution';
        $name = (isset($profile['name']) && is_string($profile['name']) && trim($profile['name']) !== '')
            ? mb_substr(trim($profile['name']), 0, 255)
            : ucfirst($slugSuffix);
        $code = (isset($profile['short_code']) && is_string($profile['short_code']) && trim($profile['short_code']) !== '')
            ? substr(strtoupper(trim($profile['short_code'])), 0, 50)
            : substr(strtoupper($slugSuffix), 0, 50);

        $now = now();
        $db->table('institution')->insert([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'code' => $code,
            'scope_label' => $scopeLabel,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // Non-destructive backfill migration.
    }
};

