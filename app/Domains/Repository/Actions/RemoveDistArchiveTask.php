<?php

namespace App\Domains\Repository\Actions;

use App\Models\PackageVersion;

class RemoveDistArchiveTask
{
    public function __construct(
        protected DeleteDistArchiveFileTask $deleteDistArchiveFile,
    ) {}

    /**
     * Drop every archive a version owns, files and rows alike, and clear the
     * pointer columns.
     */
    public function handle(PackageVersion $version): void
    {
        foreach ($version->archives()->get() as $archive) {
            $archive->delete();
            $this->deleteDistArchiveFile->handle($archive->path, exceptVersionUuids: [$version->uuid]);
        }

        if ($version->dist_path) {
            $this->deleteDistArchiveFile->handle($version->dist_path, exceptVersionUuids: [$version->uuid]);
        }

        $version->update([
            'dist_url' => null,
            'dist_path' => null,
            'dist_shasum' => null,
            'dist_size' => null,
        ]);
    }
}
