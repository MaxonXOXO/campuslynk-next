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
        $conn = DB::connection('tenant');

        Schema::connection('tenant')->create('impersonation_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('admin_user_id')->index();
            $table->ulid('target_user_id')->index();
            $table->string('ticket', 64)->nullable();
            $table->text('reason');
            $table->timestampTz('started_at')->useCurrent();
            $table->timestampTz('expires_at');
            $table->timestampTz('ended_at')->nullable();
            $table->string('ended_by', 20)->nullable();
            $table->timestampsTz();

            $table->index(['expires_at', 'ended_at'], 'idx_impersonation_sessions_active_expiry');
        });

        $conn->statement(
            "ALTER TABLE impersonation_sessions ADD CONSTRAINT chk_impersonation_sessions_ended_by CHECK (ended_by IS NULL OR ended_by IN ('expired', 'manual', 'revoked'))"
        );

        AuditTrigger::attach(
            table: 'impersonation_sessions',
            secretColumns: [],
            piiColumns: [],
        );

        Schema::connection('tenant')->table('personal_access_tokens', function (Blueprint $table): void {
            $table->ulid('impersonator_user_id')->nullable()->after('tokenable_id')->index();
            $table->ulid('impersonation_session_id')->nullable()->after('impersonator_user_id')->index();
        });

        // Revoke all legacy name-encoded impersonation tokens (no backfill, no name parsing).
        $conn->table('personal_access_tokens')
            ->where('name', 'like', 'impersonation:%')
            ->delete();
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropIndex(['impersonator_user_id']);
            $table->dropIndex(['impersonation_session_id']);
            $table->dropColumn(['impersonator_user_id', 'impersonation_session_id']);
        });

        AuditTrigger::detach('impersonation_sessions');
        Schema::connection('tenant')->dropIfExists('impersonation_sessions');
    }
};
