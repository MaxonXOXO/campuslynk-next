<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImpersonateRequest extends FormRequest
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
        return [
            'user_id' => ['required', 'string'],
            'ticket' => ['required', 'string', 'min:3', 'max:64'],
            'reason' => ['required', 'string', 'min:10', 'max:255'],
            'duration_minutes' => ['sometimes', 'integer', Rule::in([15, 30, 60])],
        ];
    }
}
