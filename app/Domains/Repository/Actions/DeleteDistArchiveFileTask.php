<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Models\DistArchive;
use App\Models\PackageVersion;
use Illuminate\Support\Facades\Storage;

class DeleteDistArchiveFileTask
{
    /**
     * Delete an archive file unless another row still points at it.
     *
     * Archives of mirrored packages are stored once and shared between
     * organizations, so removing one organization's version must leave the
     * file for the others. Rows the caller is removing are passed as
     * exceptions, as they may still exist when the file is deleted.
     *
     * @param  array<int, string>  $exceptVersionUuids
     * @param  array<int, string>  $exceptPackageUuids
     */
    public function handle(string $path, array $exceptVersionUuids = [], array $exceptPackageUuids = []): void
    {
        if (DistArchiveData::isSharedPath($path) && $this->isReferenced($path, $exceptVersionUuids, $exceptPackageUuids)) {
            return;
        }

        Storage::disk(config('pricore.dist.disk'))->delete($path);
    }

    /**
     * @param  array<int, string>  $exceptVersionUuids
     * @param  array<int, string>  $exceptPackageUuids
     */
    protected function isReferenced(string $path, array $exceptVersionUuids, array $exceptPackageUuids): bool
    {
        return DistArchive::query()
            ->where('path', $path)
            ->whereNotIn('package_version_uuid', $exceptVersionUuids)
            ->whereNotIn('package_uuid', $exceptPackageUuids)
            ->exists()
            || PackageVersion::query()
                ->where('dist_path', $path)
                ->whereNotIn('uuid', $exceptVersionUuids)
                ->whereNotIn('package_uuid', $exceptPackageUuids)
                ->exists();
    }
}
