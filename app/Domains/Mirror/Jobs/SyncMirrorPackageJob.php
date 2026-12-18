<?php

namespace App\Domains\Mirror\Jobs;

use App\Domains\Mirror\Actions\RemoveStaleMirrorVersionsAction;
use App\Domains\Mirror\Actions\UpdateMirrorPackageDescriptionAction;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Services\RegistryClient\RegistryClientFactory;
use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Models\Mirror;
use App\Models\Package;
use App\Models\PackageVersion;
use Carbon\CarbonInterface;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Syncs one package of a mirror sync batch: loads its upstream metadata,
 * removes its stale versions and adds a version job to the batch for each
 * new or changed version.
 */
class SyncMirrorPackageJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 30, 60];

    public function __construct(
        public Mirror $mirror,
        public string $packageName,
        public CarbonInterface $listedAt,
    ) {
        $this->onQueue('mirrors');
    }

    public function handle(
        RemoveStaleMirrorVersionsAction $removeStaleMirrorVersionsAction,
        UpdateMirrorPackageDescriptionAction $updateMirrorPackageDescriptionAction,
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        // A package whose metadata fails to load keeps its existing versions,
        // and the other packages in the batch still sync.
        try {
            $versions = array_filter(
                RegistryClientFactory::make($this->mirror)->getPackageVersions($this->packageName),
                fn (int|string $version): bool => DistArchiveData::isPathSafeVersion((string) $version),
                ARRAY_FILTER_USE_KEY,
            );
        } catch (MirrorSyncException $e) {
            Log::warning('Mirror package metadata failed to load', [
                'mirror' => $this->mirror->name,
                'package' => $this->packageName,
                'error' => $e->getMessage(),
            ]);

            $this->recordFailedPackage($e->getMessage());

            return;
        }

        $versionsRemoved = $removeStaleMirrorVersionsAction->handle(
            $this->mirror,
            [$this->packageName => $versions],
            $this->listedAt,
        );

        // Only new or changed versions, or versions missing dist archives, get a job.
        $mirrorDist = $this->mirror->downloadsDistsDuringSync();
        $package = $this->findPackage();
        $existingVersions = $package ? $this->getExistingVersions($package) : [];

        // A package the version jobs have yet to create gets its description there.
        if ($package?->mirror_uuid === $this->mirror->uuid) {
            $updateMirrorPackageDescriptionAction->handle($package, $versions);
        }
        $jobs = [];
        $skippedCount = 0;

        foreach ($versions as $version => $composerJson) {
            $version = (string) $version;
            $existing = $existingVersions[$version] ?? null;

            if ($existing && $existing['reference'] === $this->extractReference($composerJson) && (! $mirrorDist || $existing['has_dist'])) {
                $skippedCount++;

                continue;
            }

            $jobs[] = new SyncMirrorVersionJob($this->mirror, $this->packageName, $version);
        }

        $this->incrementCounter('versions_found', count($versions));
        $this->incrementCounter('versions_removed', $versionsRemoved);
        $this->incrementCounter('versions_skipped_unchanged', $skippedCount);

        if (! empty($jobs)) {
            $this->batch()?->add($jobs);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('SyncMirrorPackageJob failed permanently', [
            'mirror' => $this->mirror->name ?? 'unknown',
            'mirror_uuid' => $this->mirror->uuid ?? 'unknown',
            'package' => $this->packageName,
            'error' => $exception?->getMessage() ?? 'No exception provided',
        ]);

        $this->recordFailedPackage($exception?->getMessage() ?? "Failed to sync {$this->packageName}");
    }

    protected function incrementCounter(string $counter, int $amount): void
    {
        $batch = $this->batch();

        if (! $batch || $amount === 0) {
            return;
        }

        $key = "sync-batch:{$batch->id}:{$counter}";

        Cache::add($key, 0, now()->addHours(2));
        Cache::increment($key, $amount);
    }

    /**
     * Add this package to the batch's list of failed packages, and keep the
     * first error for a sync in which every package fails.
     */
    protected function recordFailedPackage(string $error): void
    {
        $batch = $this->batch();

        if (! $batch) {
            return;
        }

        $key = "sync-batch:{$batch->id}:packages_failed";
        $ttl = now()->addHours(2);

        Cache::add("sync-batch:{$batch->id}:package_error", $error, $ttl);

        Cache::lock("{$key}:lock", 10)->block(5, function () use ($key, $ttl) {
            Cache::put($key, [...Cache::get($key, []), $this->packageName], $ttl);
        });
    }

    protected function findPackage(): ?Package
    {
        return Package::query()
            ->where('organization_uuid', $this->mirror->organization_uuid)
            ->where('name', $this->packageName)
            ->first();
    }

    /**
     * Get existing version references for the package to filter unchanged versions.
     *
     * @return array<string, array{reference: string|null, has_dist: bool}>
     */
    protected function getExistingVersions(Package $package): array
    {
        return PackageVersion::query()
            ->where('package_uuid', $package->uuid)
            ->get(['version', 'source_reference', 'dist_path'])
            ->keyBy('version')
            ->map(fn (PackageVersion $v) => [
                'reference' => $v->source_reference,
                'has_dist' => $v->dist_path !== null,
            ])
            ->all();
    }

    /**
     * Extract a reference from upstream composer.json metadata.
     *
     * @param  array<string, mixed>  $composerJson
     */
    protected function extractReference(array $composerJson): string
    {
        if (isset($composerJson['dist']['reference'])) {
            return (string) $composerJson['dist']['reference'];
        }

        if (isset($composerJson['source']['reference'])) {
            return (string) $composerJson['source']['reference'];
        }

        return hash('sha256', (string) json_encode($composerJson));
    }
}
