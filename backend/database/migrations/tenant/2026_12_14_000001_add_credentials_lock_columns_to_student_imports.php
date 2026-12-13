<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conn = Schema::connection('tenant');

        $conn->table('student_import_batches', function (Blueprint $table): void {
            $table->timestamp('credentials_issuing_at')->nullable()->after('completed_at');
            $table->timestamp('credentials_issued_at')->nullable()->after('credentials_issuing_at');
            $table->foreignUlid('credentials_issued_by_user_id')
                ->nullable()
                ->after('credentials_issued_at')
                ->constrained('users')
                ->nullOnDelete();
        });

        $conn->table('student_import_rows', function (Blueprint $table): void {
            $table->timestamp('credentials_issued_at')->nullable()->after('created_student_id');
        });
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');

        $conn->table('student_import_rows', function (Blueprint $table): void {
            $table->dropColumn('credentials_issued_at');
        });

        $conn->table('student_import_batches', function (Blueprint $table): void {
            $table->dropForeign(['credentials_issued_by_user_id']);
            $table->dropColumn([
                'credentials_issuing_at',
                'credentials_issued_at',
                'credentials_issued_by_user_id',
            ]);
        });
    }
};
