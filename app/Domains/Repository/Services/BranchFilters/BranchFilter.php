<?php

namespace App\Domains\Repository\Services\BranchFilters;

class BranchFilter
{
    /**
     * Whether a branch is synced. No filter syncs every branch, an empty one
     * syncs none (tags only), and otherwise a branch must match a pattern,
     * where * and ? also match across a slash, as in "release/*".
     *
     * @param  array<int, string>|null  $patterns
     */
    public static function allows(?array $patterns, string $branch): bool
    {
        if ($patterns === null) {
            return true;
        }

        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Patterns are branch names with optional * and ? wildcards. Anything git
     * would refuse in a branch name, such as spaces or control characters, is
     * rejected so a typo fails loudly instead of silently matching nothing.
     */
    public static function isValidPattern(string $pattern): bool
    {
        return preg_match('#^[A-Za-z0-9._/*?+@-]+$#', $pattern) === 1
            && ! str_contains($pattern, '..')
            && ! str_starts_with($pattern, '-');
    }
}
