<?php

namespace App\Domains\Mirror\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMirrorRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'priority' => ['required', 'integer', 'min:0', 'max:65535'],
        ];
    }
}
