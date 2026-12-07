<?php

namespace App\Domains\Mirror\Actions;

use App\Models\Mirror;
use App\Models\Package;
use App\Models\PackageVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

class RemoveVanishedMirrorPackagesAction
{
    /**
     * Remove the mirror's packages that the upstream registry no longer lists.
     *
     * Versions written at or after $listedAt are kept, along with their
     * package: they were added by a sync or import that read upstream later
     * than this list was read.
     *
     * @param  array<int, string>  $upstreamPackages
     * @return int Number of versions removed
     */
    public function handle(Mirror $mirror, array $upstreamPackages, CarbonInterface $listedAt): int
    {
        $vanished = array_diff(
            $mirror->packages()->pluck('name', 'uuid')->all(),
            $upstreamPackages,
        );

        $totalDeleted = 0;

        foreach (array_keys($vanished) as $packageUuid) {
            // One at a time so the deleting hook removes each version's archive
            // files; a bulk delete fires no events and strands them.
            PackageVersion::query()
                ->where('package_uuid', $packageUuid)
                ->where('updated_at', '<', $listedAt)
                ->lazyById(100, 'uuid')
                ->each(function (PackageVersion $version) use (&$totalDeleted) {
                    $version->delete();
                    $totalDeleted++;
                });

            Package::query()
                ->whereKey($packageUuid)
                ->whereDoesntHave('versions')
                ->first()
                ?->delete();
        }

        if (! empty($vanished)) {
            Log::info('Removed mirror packages no longer listed upstream', [
                'mirror' => $mirror->name,
                'packages' => array_values($vanished),
                'versions_removed' => $totalDeleted,
            ]);
        }

        return $totalDeleted;
    }
}
