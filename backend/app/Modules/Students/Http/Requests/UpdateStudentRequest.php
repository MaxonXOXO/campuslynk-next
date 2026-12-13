<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'admission_number' => ['sometimes', 'string', 'max:50'],
            'registration_number' => ['sometimes', 'string', 'max:50'],
            'roll_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'sbte_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'date_of_joining' => ['sometimes', 'nullable', 'date'],
            'date_of_birth' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:20'],
            'quota' => ['sometimes', 'nullable', 'string', 'max:20'],
            'guardian_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'guardian_relationship' => ['sometimes', 'nullable', 'string', 'max:50'],
            'guardian_mobile' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }
}
