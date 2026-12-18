<?php

namespace App\Domains\Repository\Rules;

use App\Domains\Repository\Services\BranchFilters\BranchFilter;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidBranchPattern implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! BranchFilter::isValidPattern($value)) {
            $fail('Each branch pattern must be a branch name, optionally with * or ? wildcards, such as "main" or "release/*".');
        }
    }
}
