<?php

namespace App\Domains\Mirror\Services\RegistryClient;

use App\Domains\Mirror\Contracts\Interfaces\RegistryClientInterface;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Services\Http\SecureMirrorHttpClient;
use App\Models\Mirror;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RegistryClientFactory
{
    /**
     * Seconds allowed for the root packages.json. Registries that inline
     * their whole catalogue (e.g. Wyomind) serve several megabytes slowly.
     */
    protected const ROOT_METADATA_TIMEOUT = 120;

    /**
     * @param  bool  $refresh  Fetch the root document again even if it is cached.
     */
    public static function make(Mirror $mirror, bool $refresh = false): RegistryClientInterface
    {
        $httpClient = static::createHttpClient($mirror);
        $cacheKey = "mirror-root-metadata:{$mirror->uuid}";
        $fetch = fn (): array => static::fetchRootMetadata($httpClient, $mirror);

        // On-demand mirrors build a client for every package Composer asks
        // for, so the root document is reused for a while instead. A full sync
        // builds one in every package and version job, so it reuses the root
        // document the sync job fetched rather than downloading it again.
        $rootMetadata = match (true) {
            $mirror->isOnDemand() => Cache::remember($cacheKey, now()->addMinutes(10), $fetch),
            $refresh => tap($fetch(), fn (array $metadata) => Cache::put($cacheKey, $metadata, now()->addHours(6))),
            default => Cache::remember($cacheKey, now()->addHours(6), $fetch),
        };

        return static::createClient($httpClient, $rootMetadata, $mirror);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function fetchRootMetadata(SecureMirrorHttpClient $httpClient, Mirror $mirror): array
    {
        $packagesUrl = Str::finish($mirror->url, '/').'packages.json';

        $response = $httpClient->get($packagesUrl, ['timeout' => static::ROOT_METADATA_TIMEOUT]);

        if (! $response->successful()) {
            throw new MirrorSyncException(
                "Failed to fetch packages.json from {$mirror->url}: HTTP {$response->status()}"
            );
        }

        $rootMetadata = $response->json();

        if (! is_array($rootMetadata)) {
            throw new MirrorSyncException(
                "Invalid packages.json response from {$mirror->url}: expected JSON object"
            );
        }

        return $rootMetadata;
    }

    public static function validateConnection(Mirror $mirror): bool
    {
        try {
            $httpClient = static::createHttpClient($mirror);

            $packagesUrl = Str::finish($mirror->url, '/').'packages.json';

            $response = $httpClient->get($packagesUrl);

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function createHttpClient(Mirror $mirror): SecureMirrorHttpClient
    {
        return app()->makeWith(SecureMirrorHttpClient::class, ['mirror' => $mirror]);
    }

    /**
     * @param  array<string, mixed>  $rootMetadata
     */
    protected static function createClient(
        SecureMirrorHttpClient $httpClient,
        array $rootMetadata,
        Mirror $mirror,
    ): RegistryClientInterface {
        // Composer v2 format: a metadata-url template points to per-package
        // metadata files. Prioritized over the v1 formats below.
        $metadataUrl = $rootMetadata['metadata-url'] ?? null;

        if (is_string($metadataUrl) && $metadataUrl !== '') {
            return new V2RegistryClient(
                httpClient: $httpClient,
                baseUrl: $mirror->url,
                metadataUrlTemplate: $metadataUrl,
                // On-demand mirrors never enumerate upstream: they only hold the
                // packages Composer has asked for.
                availablePackages: $mirror->isOnDemand() ? [] : static::resolveAvailablePackages($rootMetadata, $mirror->url),
            );
        }

        // Provider format: a providers-url template points to per-package
        // files listed under "providers" or in "provider-includes" files.
        // Checked before inline packages, which such roots leave empty.
        $providersUrl = $rootMetadata['providers-url'] ?? null;

        if (is_string($providersUrl) && $providersUrl !== ''
            && (! empty($rootMetadata['provider-includes']) || ! empty($rootMetadata['providers']))) {
            // A sync builds a client in every package and version job, and the
            // includes of large registries take seconds to fetch. Their entries
            // carry sha256 hashes, so the map is reused until upstream changes.
            $providersKey = hash('sha256', (string) json_encode([
                $rootMetadata['providers'] ?? [],
                $rootMetadata['provider-includes'] ?? [],
            ]));

            return new ProviderRegistryClient(
                httpClient: $httpClient,
                baseUrl: $mirror->url,
                providersUrlTemplate: $providersUrl,
                providers: Cache::remember(
                    "mirror-providers:{$mirror->uuid}:{$providersKey}",
                    now()->addHour(),
                    fn (): array => ProviderRegistryClient::resolveProviders($httpClient, $rootMetadata, $mirror->url),
                ),
            );
        }

        // Inline format: packages key contains all package data directly
        $packages = $rootMetadata['packages'] ?? null;

        if (is_array($packages) && ! empty($packages)) {
            return new InlineRegistryClient($httpClient, $packages);
        }

        // Includes format: packages are in separate files referenced by "includes"
        $includes = $rootMetadata['includes'] ?? null;

        if (is_array($includes) && ! empty($includes)) {
            $packages = static::fetchIncludes($httpClient, $includes, $mirror->url);

            return new InlineRegistryClient($httpClient, $packages);
        }

        throw new MirrorSyncException(
            "Unsupported registry format at {$mirror->url}: no packages or includes found in packages.json"
        );
    }

    /**
     * Resolve the list of mirrorable package names from a Composer v2 root.
     *
     * Only registries that advertise their packages via "available-packages"
     * (optionally narrowed by "available-package-patterns") can be enumerated.
     * Registries that expose packages solely through a "list" endpoint — such
     * as Packagist — can only be mirrored on demand.
     *
     * @param  array<string, mixed>  $rootMetadata
     * @return array<int, string>
     */
    protected static function resolveAvailablePackages(array $rootMetadata, string $baseUrl): array
    {
        $availablePackages = $rootMetadata['available-packages'] ?? null;

        if (is_array($availablePackages)) {
            return UpstreamMetadataFilter::packageNames($availablePackages);
        }

        throw new MirrorSyncException(
            "Unsupported Composer v2 registry at {$baseUrl}: it does not advertise an ".
            '"available-packages" list. Registries that only expose a "list" endpoint '.
            '(such as Packagist) can only be mirrored on demand.'
        );
    }

    /**
     * Fetch package data from include files referenced in packages.json.
     *
     * @param  array<string, array<string, string>>  $includes
     * @return array<string, array<string, array<string, mixed>>>
     */
    protected static function fetchIncludes(
        SecureMirrorHttpClient $httpClient,
        array $includes,
        string $baseUrl,
    ): array {
        $packages = [];
        $baseUrl = Str::finish($baseUrl, '/');

        foreach (array_keys($includes) as $includePath) {
            $includeUrl = $baseUrl.$includePath;

            $response = $httpClient->get($includeUrl);

            if (! $response->successful()) {
                throw new MirrorSyncException(
                    "Failed to fetch include file {$includePath}: HTTP {$response->status()}"
                );
            }

            $includeData = $response->json();

            if (is_array($includeData) && isset($includeData['packages']) && is_array($includeData['packages'])) {
                $packages = array_merge($packages, $includeData['packages']);
            }
        }

        return $packages;
    }
}
