<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\RefsCollectionData;
use App\Domains\Repository\Services\BranchFilters\BranchFilter;
use App\Models\Repository;
use Spatie\LaravelData\DataCollection;

class FilterBranchesAction
{
    /**
     * Drop the branches the repository's branch filter leaves out. Tags are
     * always kept. A dropped branch counts as gone, so the sync removes the
     * versions and archives it created earlier.
     */
    public function handle(Repository $repository, RefsCollectionData $refs): RefsCollectionData
    {
        $patterns = $repository->branch_filter;

        if ($patterns === null) {
            return $refs;
        }

        $keep = fn (RefData $ref): bool => $ref->isTag || BranchFilter::allows($patterns, $ref->name);

        return new RefsCollectionData(
            tags: $refs->tags,
            branches: new DataCollection(RefData::class, collect($refs->branches->toCollection())->filter($keep)->values()->all()),
            all: new DataCollection(RefData::class, collect($refs->all->toCollection())->filter($keep)->values()->all()),
        );
    }
}
