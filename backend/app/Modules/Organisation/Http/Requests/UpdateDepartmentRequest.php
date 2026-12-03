<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $departmentId = (string) $this->route('id');

        return [
            'code' => ['sometimes', 'string', 'max:32', Rule::unique('tenant.departments', 'code')->ignore($departmentId)],
            'name' => ['sometimes', 'string', 'max:255'],
            'kind' => ['sometimes', 'string', 'in:academic,general,administrative'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
