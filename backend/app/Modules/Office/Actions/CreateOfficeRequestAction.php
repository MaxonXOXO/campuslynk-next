<?php

declare(strict_types=1);

namespace App\Modules\Office\Actions;

use App\Modules\Office\Models\OfficeRequest;
use Illuminate\Support\Facades\DB;

final class CreateOfficeRequestAction
{
    /**
     * @param array{
     *     student_id?: string|null,
     *     request_type: string,
     *     purpose: string
     * } $data
     */
    public function execute(array $data, string $userId): OfficeRequest
    {
        $studentId = $data['student_id'] ?? null;

        if (! $studentId) {
            $studentId = DB::connection('tenant')
                ->table('students')
                ->where('user_id', $userId)
                ->value('id');
        }

        return OfficeRequest::create([
            'student_id' => $studentId,
            'requested_by_user_id' => $userId,
            'request_type' => $data['request_type'],
            'purpose' => $data['purpose'],
            'status' => 'pending',
        ]);
    }
}
