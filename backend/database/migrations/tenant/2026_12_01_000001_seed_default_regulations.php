<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('tenant');
        $now = now();

        $regulations = [
            [
                'code' => 'REV2021',
                'name' => 'Revision 2021',
                'effective_from_year' => 2021,
                'config_json' => json_encode([
                    'active' => true,
                    'max_theory_ese' => 75,
                    'min_theory_cia' => 20,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'code' => 'REV2026',
                'name' => 'Revision 2026',
                'effective_from_year' => 2026,
                'config_json' => json_encode([
                    'active' => true,
                    'max_theory_ese' => 60,
                    'min_theory_cia' => 16,
                ], JSON_THROW_ON_ERROR),
            ],
        ];

        foreach ($regulations as $reg) {
            $exists = $db->table('regulations')->where('code', $reg['code'])->exists();
            if (! $exists) {
                $db->table('regulations')->insert([
                    'id' => (string) Str::ulid(),
                    'code' => $reg['code'],
                    'name' => $reg['name'],
                    'effective_from_year' => $reg['effective_from_year'],
                    'config_json' => $reg['config_json'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Non-destructive seed migration: keep existing regulations on rollback.
    }
};

