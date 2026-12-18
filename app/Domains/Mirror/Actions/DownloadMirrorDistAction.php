<?php

namespace App\Domains\Mirror\Actions;

use App\Domains\Mirror\Contracts\Enums\MirrorAuthType;
use App\Domains\Mirror\Exceptions\MirrorDistDownloadException;
use App\Domains\Mirror\Exceptions\UnsafeMirrorUrlException;
use App\Domains\Mirror\Services\RegistryClient\RegistryClientFactory;
use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Models\DistArchive;
use App\Models\Mirror;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DownloadMirrorDistAction
{
    /**
     * Archives are stored once by content under the shared directory, so every
     * organization mirroring the same package points at the same file.
     */
    public function handle(
        Mirror $mirror,
        PackageVersion $packageVersion,
        Package $package,
    ): ?DistArchiveData {
        $distUrl = $packageVersion->composer_json['dist']['url'] ?? null;

        if (! $distUrl) {
            return null;
        }

        // Only a mirror without credentials may reuse a file, and only one another
        // mirror fetched without credentials: anyone could download it from there.
        $isAnonymous = $mirror->auth_type === MirrorAuthType::None;

        if ($isAnonymous && ($reused = $this->findAnonymousArchive($distUrl, $packageVersion->source_reference))) {
            return $reused;
        }

        $tempPath = sys_get_temp_dir().'/pricore-mirror-dist-'.Str::random(16).'.zip';

        try {
            $httpClient = RegistryClientFactory::createHttpClient($mirror);

            try {
                $response = $httpClient->get($distUrl, ['sink' => $tempPath]);
            } catch (UnsafeMirrorUrlException $exception) {
                throw new MirrorDistDownloadException(
                    "Dist download rejected for {$package->name} {$packageVersion->version}: unsafe URL",
                    previous: $exception,
                );
            } catch (ConnectionException $exception) {
                throw new MirrorDistDownloadException(
                    "Dist download failed for {$package->name} {$packageVersion->version}: could not connect to the upstream registry",
                    previous: $exception,
                );
            }

            if (! $response->successful()) {
                $status = $response->status();
                $message = match (true) {
                    $status === 401 => 'Authentication failed — check your credentials.',
                    $status === 403 => 'Access denied — the provided credentials may not have permission to download dist archives.',
                    default => "HTTP {$status}",
                };

                Log::warning('Failed to download mirror dist archive', [
                    'mirror' => $mirror->name,
                    'package' => $package->name,
                    'version' => $packageVersion->version,
                    'dist_url' => $distUrl,
                    'status' => $status,
                    'message' => $message,
                ]);

                throw new MirrorDistDownloadException(
                    "Dist download failed for {$package->name} {$packageVersion->version}: {$message}"
                );
            }

            $shasum = hash_file('sha1', $tempPath);
            $contentHash = hash_file('sha256', $tempPath);
            $size = filesize($tempPath);

            if ($shasum === false || $contentHash === false || $size === false) {
                return null;
            }

            $storagePath = DistArchiveData::sharedPathFor($contentHash);
            $disk = Storage::disk(config('pricore.dist.disk'));

            // Another organization already stored these exact bytes
            if (! $disk->exists($storagePath)) {
                $stream = fopen($tempPath, 'r');

                if ($stream === false) {
                    return null;
                }

                try {
                    $disk->put($storagePath, $stream);
                } finally {
                    fclose($stream);
                }
            }

            return new DistArchiveData(
                path: $storagePath,
                shasum: $shasum,
                size: $size,
                upstreamUrl: $isAnonymous ? $distUrl : null,
            );
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    protected function findAnonymousArchive(string $distUrl, ?string $reference): ?DistArchiveData
    {
        if (! $reference) {
            return null;
        }

        $archive = DistArchive::query()
            ->where('source_reference', $reference)
            ->where('upstream_url', $distUrl)
            ->whereNotNull('shasum')
            ->whereNotNull('size')
            ->latest()
            ->first();

        if (! $archive
            || ! DistArchiveData::isSharedPath($archive->path)
            || ! Storage::disk(config('pricore.dist.disk'))->exists($archive->path)) {
            return null;
        }

        return new DistArchiveData(
            path: $archive->path,
            shasum: (string) $archive->shasum,
            size: (int) $archive->size,
            upstreamUrl: $distUrl,
        );
    }
}
