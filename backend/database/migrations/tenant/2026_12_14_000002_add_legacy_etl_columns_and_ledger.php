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
        $db = DB::connection('tenant');

        $conn->create('etl_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('kind', 40);
            $table->string('source_tag', 100);
            $table->string('status', 30)->default('running');
            $table->unsignedInteger('total_source_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('skipped_existing_count')->default(0);
            $table->unsignedInteger('quarantined_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('cleared_fields_count')->default(0);
            $table->jsonb('summary')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();

            $table->index(['kind', 'status']);
        });

        $db->statement(
            "ALTER TABLE etl_runs ADD CONSTRAINT etl_runs_status_check CHECK (status IN ('running', 'completed', 'failed', 'rolled_back'))"
        );

        AuditTrigger::attach(
            table: 'etl_runs',
            secretColumns: [],
            piiColumns: [],
        );

        $conn->table('students', function (Blueprint $table): void {
            $table->foreignUlid('etl_run_id')->nullable()->constrained('etl_runs')->nullOnDelete();
            $table->index('etl_run_id');
        });

        $conn->table('student_import_batches', function (Blueprint $table): void {
            $table->ulid('uploaded_by_user_id')->nullable()->change();
            $table->string('source', 30)->default('upload');
            $table->string('source_key', 120)->nullable();
        });

        $db->statement(
            'CREATE UNIQUE INDEX student_import_batches_source_key_unique ON student_import_batches (source, source_key) WHERE source_key IS NOT NULL'
        );
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        $db->statement('DROP INDEX IF EXISTS student_import_batches_source_key_unique');

        $conn->table('student_import_batches', function (Blueprint $table): void {
            $table->dropColumn(['source', 'source_key']);
        });

        $conn->table('students', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('etl_run_id');
        });

        $db->statement('DROP TRIGGER IF EXISTS trg_audit_etl_runs ON etl_runs');
        $conn->dropIfExists('etl_runs');
    }
};
