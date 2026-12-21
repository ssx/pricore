<?php

namespace App\Domains\Mirror\Jobs;

use App\Domains\Mirror\Actions\CreateMirrorSyncLogAction;
use App\Domains\Mirror\Actions\RemoveVanishedMirrorPackagesAction;
use App\Domains\Mirror\Events\MirrorSyncStatusUpdated;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Services\RegistryClient\RegistryClientFactory;
use App\Domains\Repository\Contracts\Data\ComposerMetadataData;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Contracts\Enums\SyncStatus;
use App\Models\Mirror;
use App\Models\MirrorSyncLog;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncMirrorJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(
        public Mirror $mirror
    ) {
        $this->onQueue('mirrors');
    }

    public function uniqueId(): string
    {
        return "sync-mirror-{$this->mirror->uuid}";
    }

    public function handle(
        CreateMirrorSyncLogAction $createMirrorSyncLogAction,
        RemoveVanishedMirrorPackagesAction $removeVanishedMirrorPackagesAction,
    ): void {
        if ($this->previousSyncIsRunning()) {
            Log::info('Mirror sync skipped while the previous sync is running', [
                'mirror' => $this->mirror->name,
            ]);

            return;
        }

        $syncLog = $createMirrorSyncLogAction->handle($this->mirror);

        event(new MirrorSyncStatusUpdated(
            organizationUuid: $this->mirror->organization_uuid,
            mirrorUuid: $this->mirror->uuid,
            syncStatus: RepositorySyncStatus::Pending,
            lastSyncedAt: $this->mirror->last_synced_at?->toISOString(),
        ));

        try {
            // Taken before upstream is read, so stale-version removal cannot
            // delete a release an on-demand refresh writes during this sync.
            $listedAt = now();

            // An on-demand mirror keeps the packages Composer asked for up to date.
            $availablePackages = $this->mirror->isOnDemand()
                ? $this->mirror->packages()->orderBy('name')->pluck('name')->all()
                : RegistryClientFactory::make($this->mirror, refresh: true)->getAvailablePackages();

            if (empty($availablePackages)) {
                $this->completeSyncLogEmpty($syncLog);

                return;
            }

            // Names become directories on the dist disk, and the registry is
            // free to advertise anything.
            $packageNames = array_values(array_filter($availablePackages, function (string $packageName): bool {
                if (ComposerMetadataData::isPathSafeName($packageName)) {
                    return true;
                }

                Log::warning('Skipping mirrored package with an unsafe name', [
                    'mirror' => $this->mirror->name,
                    'package' => $packageName,
                ]);

                return false;
            }));

            $versionsRemoved = $removeVanishedMirrorPackagesAction->handle($this->mirror, $availablePackages, $listedAt);

            $syncLog->update([
                'versions_removed' => $versionsRemoved,
                'details' => [
                    'packages_found' => count($availablePackages),
                ],
            ]);

            if (empty($packageNames)) {
                $this->completeSyncLogEmpty($syncLog);

                return;
            }

            // Reading every package's metadata takes longer than a worker may
            // run one job on large registries, so each package gets its own job.
            $jobs = array_map(
                fn (string $packageName) => new SyncMirrorPackageJob($this->mirror, $packageName, $listedAt),
                $packageNames,
            );

            $syncLogUuid = $syncLog->uuid;
            $mirrorUuid = $this->mirror->uuid;

            $batch = Bus::batch($jobs)
                ->name("sync-mirror:{$this->mirror->uuid}")
                ->onQueue('mirrors')
                ->allowFailures()
                ->finally(function (Batch $batch) use ($syncLogUuid, $mirrorUuid) {
                    CompleteMirrorSyncBatchJob::dispatchSync(
                        $syncLogUuid,
                        $mirrorUuid,
                        $batch->id,
                    );
                })
                ->dispatch();

            $syncLog->update(['batch_id' => $batch->id]);

            Log::info('Mirror sync batch dispatched', [
                'mirror' => $this->mirror->name,
                'batch_id' => $batch->id,
                'total_jobs' => count($jobs),
            ]);
        } catch (Throwable $e) {
            $this->handleSyncFailure($syncLog, $e);

            throw $e;
        }
    }

    /**
     * The unique lock only covers this job, which returns as soon as it has
     * dispatched the package batch. A large registry's batch outlasts the
     * schedule, so without this check every run stacked another batch on the
     * queue. A batch older than a day is treated as lost (a cleared queue
     * never finishes it), so the mirror cannot stay blocked forever.
     */
    protected function previousSyncIsRunning(): bool
    {
        $batchIds = MirrorSyncLog::query()
            ->where('mirror_uuid', $this->mirror->uuid)
            ->where('status', SyncStatus::Pending)
            ->whereNotNull('batch_id')
            ->pluck('batch_id');

        $batchRepository = app(BatchRepository::class);

        foreach ($batchIds as $batchId) {
            $batch = $batchRepository->find($batchId);

            if ($batch && ! $batch->finished() && ! $batch->cancelled() && $batch->createdAt->isAfter(now()->subDay())) {
                return true;
            }
        }

        return false;
    }

    /**
     * A worker that kills this job for running too long skips the catch in
     * handle(), so the sync log it started would stay pending.
     */
    public function failed(?Throwable $exception): void
    {
        $syncLog = MirrorSyncLog::query()
            ->where('mirror_uuid', $this->mirror->uuid)
            ->where('status', SyncStatus::Pending)
            ->whereNull('batch_id')
            ->latest('started_at')
            ->first();

        if ($syncLog) {
            $this->handleSyncFailure($syncLog, $exception ?? new MirrorSyncException('The mirror sync job failed'));
        }
    }

    protected function completeSyncLogEmpty(MirrorSyncLog $syncLog): void
    {
        $syncLog->update([
            'status' => SyncStatus::Success,
            'completed_at' => now(),
        ]);

        $this->mirror->update([
            'sync_status' => RepositorySyncStatus::Ok,
            'last_synced_at' => now(),
        ]);

        $this->mirror->refresh();

        event(new MirrorSyncStatusUpdated(
            organizationUuid: $this->mirror->organization_uuid,
            mirrorUuid: $this->mirror->uuid,
            syncStatus: RepositorySyncStatus::Ok,
            lastSyncedAt: $this->mirror->last_synced_at?->toISOString(),
        ));

        Log::info('Mirror sync completed (no packages)', [
            'mirror' => $this->mirror->name,
        ]);
    }

    protected function handleSyncFailure(MirrorSyncLog $syncLog, Throwable $e): void
    {
        $syncLog->update([
            'status' => SyncStatus::Failed,
            'completed_at' => now(),
            'error_message' => $e->getMessage(),
        ]);

        $this->mirror->update([
            'sync_status' => RepositorySyncStatus::Failed,
        ]);

        event(new MirrorSyncStatusUpdated(
            organizationUuid: $this->mirror->organization_uuid,
            mirrorUuid: $this->mirror->uuid,
            syncStatus: RepositorySyncStatus::Failed,
            lastSyncedAt: $this->mirror->last_synced_at?->toISOString(),
        ));

        Log::error('Mirror sync failed', [
            'mirror' => $this->mirror->name,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
    }
}
