<?php

declare(strict_types=1);

use App\Core\Audit\AuditTrigger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conn = Schema::connection('tenant');

        $conn->create('etl_id_mappings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('etl_run_id')->nullable()->constrained('etl_runs')->nullOnDelete();
            $table->string('entity_type', 40);
            $table->string('legacy_key', 160);
            $table->char('target_ulid', 26);
            $table->timestamps();

            $table->unique(['entity_type', 'legacy_key']);
            $table->index(['entity_type', 'target_ulid']);
        });

        AuditTrigger::attach(
            table: 'etl_id_mappings',
            secretColumns: [],
            piiColumns: [],
        );
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        $db->statement('DROP TRIGGER IF EXISTS trg_audit_etl_id_mappings ON etl_id_mappings');
        $conn->dropIfExists('etl_id_mappings');
    }
};
