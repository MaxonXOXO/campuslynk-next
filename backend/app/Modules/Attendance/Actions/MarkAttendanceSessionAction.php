<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Actions;

use App\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MarkAttendanceSessionAction
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, string $userId): AttendanceSession
    {
        /** @var AttendanceSession $result */
        $result = DB::connection('tenant')->transaction(function () use ($data, $userId): AttendanceSession {
            $sessionId = $data['session_id'] ?? null;

            if ($sessionId) {
                /** @var AttendanceSession $session */
                $session = AttendanceSession::on('tenant')->findOrFail($sessionId);
                if ($session->status === 'locked') {
                    throw ValidationException::withMessages([
                        'session' => ['Cannot modify locked attendance session.'],
                    ]);
                }

                $session->update([
                    'topics_covered' => $data['topics_covered'] ?? $session->topics_covered,
                ]);

                $session->records()->delete();
            } else {
                /** @var AttendanceSession $session */
                $session = AttendanceSession::on('tenant')->create([
                    'course_offering_id' => $data['course_offering_id'],
                    'batch_id' => $data['batch_id'],
                    'sub_batch_id' => $data['sub_batch_id'] ?? null,
                    'recorded_by_user_id' => $userId,
                    'session_date' => $data['session_date'],
                    'period_number' => $data['period_number'],
                    'topics_covered' => $data['topics_covered'] ?? null,
                    'status' => 'open',
                ]);
            }

            $recordsData = [];
            foreach ($data['records'] as $record) {
                $recordsData[] = [
                    'id' => (string) Str::ulid(),
                    'attendance_session_id' => $session->id,
                    'student_id' => $record['student_id'],
                    'status' => $record['status'],
                    'remarks' => $record['remarks'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (! empty($recordsData)) {
                DB::connection('tenant')->table('attendance_records')->insert($recordsData);
            }

            return $session->load('records');
        });

        return $result;
    }
}
