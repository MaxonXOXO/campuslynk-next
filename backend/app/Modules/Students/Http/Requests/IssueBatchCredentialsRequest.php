<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IssueBatchCredentialsRequest extends FormRequest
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
            'reissue' => ['sometimes', 'boolean'],
            'ttl_hours' => ['sometimes', 'nullable', 'integer', 'min:24', 'max:336'],
        ];
    }
}
