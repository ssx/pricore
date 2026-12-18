<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Models\Repository;

class UpdateBranchFilterAction
{
    /**
     * Store a new branch filter and resync every ref. Versions of branches the
     * new filter leaves out are removed by that sync, along with their archives.
     *
     * @param  array<int, string>|null  $patterns
     */
    public function handle(Repository $repository, ?array $patterns): bool
    {
        $patterns = $patterns === null ? null : array_values(array_unique($patterns));

        if ($patterns === $repository->branch_filter) {
            return false;
        }

        // The forced sync must happen even when this dispatch is dropped because
        // a sync is already running; the next sync honours this.
        $repository->update([
            'branch_filter' => $patterns,
            'full_sync_requested_at' => now(),
            'sync_status' => RepositorySyncStatus::Pending,
        ]);

        SyncRepositoryJob::dispatch($repository, true);

        return true;
    }
}
