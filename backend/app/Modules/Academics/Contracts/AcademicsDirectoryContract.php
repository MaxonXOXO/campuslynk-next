<?php

declare(strict_types=1);

namespace App\Modules\Academics\Contracts;

interface AcademicsDirectoryContract
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function listOfferingsForBatch(string $batchId, ?int $semester = null): array;

    /**
     * @return array<string, mixed>|null
     */
    public function findOffering(string $offeringId): ?array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTimetableForBatch(string $batchId): array;
}
