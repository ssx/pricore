<?php

namespace App\Domains\Mirror\Actions;

use App\Domains\Mirror\Contracts\Enums\MirrorSyncMode;
use App\Domains\Mirror\Exceptions\MirrorPackageImportDeferredException;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Jobs\ImportOnDemandMirrorPackageJob;
use App\Domains\Mirror\Jobs\RefreshMirrorPackageJob;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class ResolveOnDemandMirrorPackageAction
{
    protected const int MISSING_TTL_MINUTES = 10;

    protected const int REFRESH_INTERVAL_MINUTES = 5;

    protected const int IMPORTING_TTL_MINUTES = 15;

    public function __construct(
        protected ImportMirrorPackageAction $importMirrorPackageAction,
    ) {}

    /**
     * Import a package Composer asked for from the organization's on-demand
     * mirrors, lowest priority number first and then in the order they were
     * added. The first mirror that has the name keeps it. Names no mirror has are
     * remembered for a while, since Composer asks for every dependency.
     *
     * Within a web request, a package with many versions is handed to a
     * queued import instead, since PHP-FPM would end the request first.
     *
     * @throws MirrorSyncException when a mirror fails to answer
     * @throws MirrorPackageImportDeferredException when the package is imported by a queued job
     * @throws LockTimeoutException
     */
    public function handle(Organization $organization, string $packageName, bool $withinRequest = false): ?Package
    {
        if (! MirrorSyncMode::onDemandEnabled()) {
            return null;
        }

        $mirrors = $organization->mirrors()
            ->where('sync_mode', MirrorSyncMode::OnDemand)
            ->orderBy('priority')
            ->oldest()
            ->get();

        if ($mirrors->isEmpty()) {
            return null;
        }

        // Keyed by the mirrors asked, so adding or removing one starts over.
        $mirrorSet = md5($mirrors->pluck('uuid')->join(','));
        $missingKey = "mirror-package-missing:{$organization->uuid}:{$mirrorSet}:{$packageName}";

        if (Cache::has($missingKey)) {
            return null;
        }

        // Composer retries while the queued import runs, which would otherwise
        // fetch the upstream list again on every attempt.
        if ($withinRequest && Cache::has($this->importingKey($organization, $packageName))) {
            throw new MirrorPackageImportDeferredException("{$packageName} is being imported");
        }

        $versionLimit = $withinRequest ? (int) config('pricore.mirrors.on_demand_request_version_limit') : null;

        try {
            return $this->import($organization, $mirrors, $packageName, $missingKey, $versionLimit);
        } catch (MirrorPackageImportDeferredException $exception) {
            Cache::put($this->importingKey($organization, $packageName), true, now()->addMinutes(self::IMPORTING_TTL_MINUTES));

            ImportOnDemandMirrorPackageJob::dispatch($organization, $packageName);

            throw $exception;
        }
    }

    public function forgetImporting(Organization $organization, string $packageName): void
    {
        Cache::forget($this->importingKey($organization, $packageName));
    }

    /**
     * @param  Collection<int, Mirror>  $mirrors
     *
     * @throws MirrorSyncException
     * @throws MirrorPackageImportDeferredException
     * @throws LockTimeoutException
     */
    protected function import(Organization $organization, Collection $mirrors, string $packageName, string $missingKey, ?int $versionLimit): ?Package
    {
        // Composer requests the stable and dev metadata of a package at once;
        // both wait for a single import.
        return Cache::lock("mirror-package-import:{$organization->uuid}:{$packageName}", 120)
            ->block(60, function () use ($organization, $mirrors, $packageName, $missingKey, $versionLimit): ?Package {
                $existingPackage = $organization->packages()->where('name', $packageName)->first();

                if ($existingPackage) {
                    return $existingPackage;
                }

                foreach ($mirrors as $mirror) {
                    $package = $this->importMirrorPackageAction->handle($mirror, $packageName, $versionLimit);

                    if ($package) {
                        $this->markFresh($package);

                        return $package;
                    }
                }

                Cache::put($missingKey, true, now()->addMinutes(self::MISSING_TTL_MINUTES));

                return null;
            });
    }

    /**
     * Refresh a package of an on-demand mirror in the background when it was
     * last checked against upstream a while ago. The current metadata is
     * served meanwhile.
     */
    public function refreshIfStale(Package $package): void
    {
        if (! MirrorSyncMode::onDemandEnabled() || ! $package->mirror?->isOnDemand()) {
            return;
        }

        if (Cache::add($this->freshKey($package), true, now()->addMinutes(self::REFRESH_INTERVAL_MINUTES))) {
            RefreshMirrorPackageJob::dispatch($package);
        }
    }

    protected function markFresh(Package $package): void
    {
        Cache::put($this->freshKey($package), true, now()->addMinutes(self::REFRESH_INTERVAL_MINUTES));
    }

    protected function importingKey(Organization $organization, string $packageName): string
    {
        return "mirror-package-importing:{$organization->uuid}:{$packageName}";
    }

    protected function freshKey(Package $package): string
    {
        return "mirror-package-fresh:{$package->uuid}";
    }
}
