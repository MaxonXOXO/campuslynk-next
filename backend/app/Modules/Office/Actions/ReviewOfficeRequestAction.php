<?php

declare(strict_types=1);

namespace App\Modules\Office\Actions;

use App\Modules\Office\Models\OfficeRequest;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

final class ReviewOfficeRequestAction
{
    /**
     * @param array{
     *     status: string,
     *     remarks?: string|null
     * } $data
     */
    public function execute(OfficeRequest $officeRequest, array $data, string $userId): OfficeRequest
    {
        $newStatus = $data['status'];
        $allowedStatuses = ['under_review', 'approved', 'issued', 'rejected'];

        if (! in_array($newStatus, $allowedStatuses, true)) {
            throw ValidationException::withMessages(['status' => ['Invalid review status.']]);
        }

        $now = Carbon::now();
        $serialNumber = $officeRequest->serial_number;

        if ($newStatus === 'issued' && $serialNumber === null) {
            $serialNumber = 'CERT-'.$now->format('Y').'-'.strtoupper(substr($officeRequest->id, -6));
        }

        $officeRequest->update([
            'status' => $newStatus,
            'serial_number' => $serialNumber,
            'handled_by_user_id' => $userId,
            'handled_at' => $now,
            'remarks' => $data['remarks'] ?? $officeRequest->remarks,
        ]);

        return $officeRequest->fresh() ?? $officeRequest;
    }
}
