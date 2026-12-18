<?php

namespace App\Domains\Repository\Http\Requests;

use App\Domains\Repository\Http\Requests\Concerns\HasPackagePaths;
use App\Domains\Repository\Rules\ValidBranchPattern;
use App\Domains\Repository\Rules\ValidTagFormat;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRepositoryRequest extends FormRequest
{
    use HasPackagePaths;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->packagePathRules(),
            'tag_format' => ['nullable', 'string', 'max:255', new ValidTagFormat],
            // null syncs every branch and an empty list syncs tags only
            'branch_filter' => ['nullable', 'array', 'max:50'],
            'branch_filter.*' => ['string', 'max:255', new ValidBranchPattern],
        ];
    }
}
