<?php

declare(strict_types=1);

namespace App\Modules\Students\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PreviewStudentImportRequest extends FormRequest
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
            'batch_id' => ['required', 'string', 'size:26'],
            'file' => ['required', 'file', 'max:5120'],
        ];
    }
}
