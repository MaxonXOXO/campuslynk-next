<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Contracts;

interface AttendanceSummaryContract
{
    /**
     * @return array<string, mixed>
     */
    public function getBatchSummary(string $batchId, ?int $semester = null, string $regulationCode = 'REV2026'): array;
}
