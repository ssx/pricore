<?php

namespace App\Domains\Mirror\Services\RegistryClient;

use App\Domains\Mirror\Contracts\Interfaces\RegistryClientInterface;
use App\Domains\Mirror\Exceptions\MirrorPackageNotFoundException;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Services\Http\SecureMirrorHttpClient;
use Illuminate\Support\Str;

/**
 * Composer v1 provider format, as served by repo.magento.com: packages.json
 * lists package names with a hash (directly under "providers" or in
 * "provider-includes" files), and each package's metadata lives at the
 * "providers-url" template with %package% and %hash% filled in.
 */
class ProviderRegistryClient implements RegistryClientInterface
{
    /**
     * @param  array<string, string>  $providers  package name => sha256 hash
     */
    public function __construct(
        protected SecureMirrorHttpClient $httpClient,
        protected string $baseUrl,
        protected string $providersUrlTemplate,
        protected array $providers,
    ) {}

    public function getAvailablePackages(): array
    {
        return array_keys($this->providers);
    }

    public function getPackageVersions(string $packageName): array
    {
        $hash = $this->providers[$packageName] ?? null;

        if ($hash === null) {
            throw new MirrorPackageNotFoundException("Package {$packageName} does not exist upstream");
        }

        $url = static::resolveUrl($this->baseUrl, str_replace(
            ['%package%', '%hash%'],
            [$packageName, $hash],
            $this->providersUrlTemplate,
        ));

        $response = $this->httpClient->get($url);

        if ($response->notFound()) {
            throw new MirrorPackageNotFoundException("Package {$packageName} does not exist upstream: HTTP 404");
        }

        if (! $response->successful()) {
            throw new MirrorSyncException(
                "Failed to fetch metadata for {$packageName}: HTTP {$response->status()}"
            );
        }

        // Not json('packages.'.$packageName): package names may contain dots.
        $versions = $response->json('packages')[$packageName] ?? null;

        if (! is_array($versions)) {
            throw new MirrorSyncException(
                "Invalid metadata response for {$packageName}: expected a packages object"
            );
        }

        // Versions may come as a JSON array instead of an object keyed by version.
        $keyedVersions = [];

        foreach ($versions as $key => $composerJson) {
            if (is_array($composerJson)) {
                $keyedVersions[(string) ($composerJson['version'] ?? $key)] = $composerJson;
            }
        }

        return UpstreamMetadataFilter::versions($packageName, $keyedVersions);
    }

    public function validateConnection(): bool
    {
        return true;
    }

    public function downloadDist(string $url, string $outputPath): bool
    {
        $response = $this->httpClient->get($url, ['sink' => $outputPath]);

        return $response->successful();
    }

    /**
     * Collect the package name => hash map from a provider-format root,
     * fetching every provider-includes file it references.
     *
     * Names and hashes become part of metadata URLs, so entries that are not
     * a safe package name and a sha256 hex digest are left out.
     *
     * @param  array<string, mixed>  $rootMetadata
     * @return array<string, string>
     */
    public static function resolveProviders(
        SecureMirrorHttpClient $httpClient,
        array $rootMetadata,
        string $baseUrl,
    ): array {
        $providers = static::safeProviders($rootMetadata['providers'] ?? []);

        foreach ($rootMetadata['provider-includes'] ?? [] as $includePath => $includeMeta) {
            $hash = $includeMeta['sha256'] ?? null;

            if (! is_string($includePath) || ! static::isSafeHash($hash)) {
                throw new MirrorSyncException("Invalid provider include {$includePath} in packages.json");
            }

            $includeUrl = static::resolveUrl($baseUrl, str_replace('%hash%', $hash, $includePath));

            $response = $httpClient->get($includeUrl);

            if (! $response->successful()) {
                throw new MirrorSyncException(
                    "Failed to fetch provider include {$includePath}: HTTP {$response->status()}"
                );
            }

            $providers = array_merge($providers, static::safeProviders($response->json('providers') ?? []));
        }

        return $providers;
    }

    /**
     * @return array<string, string>
     */
    protected static function safeProviders(mixed $providers): array
    {
        if (! is_array($providers)) {
            return [];
        }

        $safe = [];

        foreach ($providers as $packageName => $meta) {
            $hash = is_array($meta) ? ($meta['sha256'] ?? null) : null;

            if (UpstreamMetadataFilter::isSafePackageName($packageName) && static::isSafeHash($hash)) {
                $safe[$packageName] = $hash;
            }
        }

        return $safe;
    }

    /**
     * @phpstan-assert-if-true string $hash
     */
    protected static function isSafeHash(mixed $hash): bool
    {
        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/', $hash) === 1;
    }

    protected static function resolveUrl(string $baseUrl, string $path): string
    {
        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        return Str::finish($baseUrl, '/').ltrim($path, '/');
    }
}
