<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        if ($conn->hasTable('courses')) {
            $db->statement('ALTER TABLE courses DROP CONSTRAINT IF EXISTS courses_course_type_check');
            $db->statement(
                "ALTER TABLE courses ADD CONSTRAINT courses_course_type_check CHECK (course_type IN ('theory', 'practical', 'practicum', 'workshop', 'drawing', 'seminar', 'project', 'language', 'activity', 'audit'))"
            );
        }
    }

    public function down(): void
    {
        $conn = Schema::connection('tenant');
        $db = DB::connection('tenant');

        if ($conn->hasTable('courses')) {
            $db->statement('ALTER TABLE courses DROP CONSTRAINT IF EXISTS courses_course_type_check');
            $db->statement(
                "ALTER TABLE courses ADD CONSTRAINT courses_course_type_check CHECK (course_type IN ('theory', 'practical', 'workshop', 'drawing', 'seminar', 'project', 'audit'))"
            );
        }
    }
};
