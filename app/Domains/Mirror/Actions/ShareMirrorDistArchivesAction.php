<?php

namespace App\Domains\Mirror\Actions;

use App\Domains\Mirror\Contracts\Enums\MirrorAuthType;
use App\Domains\Repository\Actions\DeleteDistArchiveFileTask;
use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Models\DistArchive;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ShareMirrorDistArchivesAction
{
    public function __construct(
        protected DeleteDistArchiveFileTask $deleteDistArchiveFile,
    ) {}

    /**
     * Move archives of mirrored packages stored under their organization into
     * the shared directory, so organizations holding the same bytes keep one
     * file. Archives already shared are skipped, which makes it safe to rerun.
     *
     * @return array{moved: int, deduplicated: int, missing: int}
     */
    public function handle(): array
    {
        $disk = Storage::disk(config('pricore.dist.disk'));
        $result = ['moved' => 0, 'deduplicated' => 0, 'missing' => 0];

        DistArchive::query()
            ->whereIn('package_uuid', Package::query()->whereNotNull('mirror_uuid')->select('uuid'))
            ->with(['package.mirror', 'packageVersion'])
            ->lazyById(500, 'uuid')
            ->each(function (DistArchive $archive) use ($disk, &$result) {
                if (DistArchiveData::isSharedPath($archive->path)
                    || ! DistArchiveData::isSafeStoredPath($archive->path)) {
                    return;
                }

                $contentHash = $disk->exists($archive->path) ? $this->contentHash($disk, $archive->path) : null;

                if ($contentHash === null) {
                    $result['missing']++;

                    return;
                }

                $sharedPath = DistArchiveData::sharedPathFor($contentHash);

                if ($disk->exists($sharedPath)) {
                    $result['deduplicated']++;
                } else {
                    $disk->copy($archive->path, $sharedPath);
                    $result['moved']++;
                }

                $oldPath = $archive->path;

                DB::transaction(function () use ($archive, $oldPath, $sharedPath) {
                    $archive->update([
                        'path' => $sharedPath,
                        'upstream_url' => $this->anonymousUpstreamUrl($archive),
                    ]);

                    PackageVersion::query()
                        ->where('package_uuid', $archive->package_uuid)
                        ->where('dist_path', $oldPath)
                        ->update(['dist_path' => $sharedPath]);
                });

                $this->deleteDistArchiveFile->handle($oldPath);
            });

        return $result;
    }

    protected function contentHash(Filesystem $disk, string $path): ?string
    {
        $stream = $disk->readStream($path);

        if ($stream === null) {
            return null;
        }

        $context = hash_init('sha256');

        try {
            hash_update_stream($context, $stream);
        } finally {
            fclose($stream);
        }

        return hash_final($context);
    }

    /**
     * Only the current archive still matches the dist URL in the version's
     * metadata, and only a mirror without credentials makes it reusable.
     */
    protected function anonymousUpstreamUrl(DistArchive $archive): ?string
    {
        $version = $archive->packageVersion;
        $distUrl = $version->composer_json['dist']['url'] ?? null;

        if ($archive->package->mirror?->auth_type !== MirrorAuthType::None
            || $archive->detached_at !== null
            || $version->source_reference !== $archive->source_reference
            || ! is_string($distUrl)) {
            return null;
        }

        return $distUrl;
    }
}
