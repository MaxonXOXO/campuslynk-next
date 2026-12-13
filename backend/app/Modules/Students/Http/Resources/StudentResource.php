<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Resources;

use App\Modules\Students\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Student
 */
class StudentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $enrollment = $this->activeEnrollment;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'home_department_id' => $this->home_department_id,
            'batch_id' => $enrollment?->batch_id,
            'roll_number' => $enrollment?->roll_number,
            'admission_number' => $this->admission_number,
            'registration_number' => $this->registration_number,
            'sbte_number' => $this->sbte_number,
            'admission_year' => $this->admission_year,
            'admission_type' => $this->admission_type,
            'quota' => $this->quota,
            'phone' => $this->phone,
            'date_of_joining' => $this->date_of_joining?->format('Y-m-d'),
            'date_of_birth' => $this->date_of_birth?->format('Y-m-d'),
            'gender' => $this->gender,
            'guardian_name' => $this->guardian_name,
            'guardian_relationship' => $this->guardian_relationship,
            'guardian_mobile' => $this->guardian_mobile,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
