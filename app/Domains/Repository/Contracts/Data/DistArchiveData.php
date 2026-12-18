<?php

namespace App\Domains\Repository\Contracts\Data;

use InvalidArgumentException;
use Spatie\LaravelData\Data;

class DistArchiveData extends Data
{
    /**
     * Directory for archives of mirrored packages, which are stored once by
     * content and shared between organizations. Organization slugs cannot
     * start with an underscore, so it never collides with one.
     */
    public const SHARED_DIRECTORY = '_shared';

    /**
     * @param  string|null  $upstreamUrl  Set when downloaded without credentials, so other organizations may reuse the file
     */
    public function __construct(
        public string $path,
        public string $shasum,
        public int $size,
        public ?string $upstreamUrl = null,
    ) {}

    /**
     * Storage path for a mirrored archive, addressed by the SHA-256 of its
     * contents. An organization only points at it after downloading the same
     * bytes itself, or after finding them under the same anonymous URL.
     *
     * @throws InvalidArgumentException
     */
    public static function sharedPathFor(string $sha256): string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            throw new InvalidArgumentException('Refusing an unsafe shared dist archive path.');
        }

        return self::SHARED_DIRECTORY.'/'.substr($sha256, 0, 2)."/{$sha256}.zip";
    }

    public static function isSharedPath(string $path): bool
    {
        return str_starts_with($path, self::SHARED_DIRECTORY.'/');
    }

    /**
     * Storage path for an archive. Deterministic on purpose: downloads resolve
     * archives for a commit the version row no longer points at by rebuilding
     * this path, so every writer must derive it here.
     *
     * Every part can come from outside (an upstream mirror, a Git ref), so a
     * part that could leave the organization's directory is refused here.
     *
     * @throws InvalidArgumentException
     */
    public static function pathFor(
        string $organizationSlug,
        string $packageName,
        string $version,
        string $reference,
    ): string {
        if (! self::isPathSafeSegment($organizationSlug)
            || ! ComposerMetadataData::isPathSafeName($packageName)
            || ! self::isPathSafeVersion($version)
            || ! self::isPathSafeReference($reference)) {
            throw new InvalidArgumentException(
                "Refusing an unsafe dist archive path for {$packageName} {$version}."
            );
        }

        $referenceShort = substr($reference, 0, 12);

        return "{$organizationSlug}/{$packageName}/{$version}_{$referenceShort}.zip";
    }

    /**
     * Versions come from Git refs and mirrored registries and become part of
     * the storage path. Branch names may hold slashes, but no segment may step
     * out of the package's own directory on the dist disk.
     */
    public static function isPathSafeVersion(string $version): bool
    {
        if ($version === '' || preg_match('/[\\\\[:cntrl:]]/', $version) === 1) {
            return false;
        }

        return array_intersect(explode('/', $version), ['', '.', '..']) === [];
    }

    /**
     * Public download URL for an archive, as advertised in Composer metadata.
     * Unlike the storage path this carries the full reference.
     */
    public static function urlFor(
        string $organizationSlug,
        string $packageName,
        string $version,
        string $reference,
        string $type = 'zip',
    ): string {
        // Composer names the downloaded file after the URL, so the extension
        // must match the archive's format
        return url("/{$organizationSlug}/dists/{$packageName}/{$version}/{$reference}.{$type}");
    }

    /**
     * The reference ends up inside the archive's file name, so it may not
     * contain a path separator.
     */
    public static function isPathSafeReference(string $reference): bool
    {
        return preg_match('{[/\\\\\x00-\x1F\x7F]}', $reference) !== 1;
    }

    /**
     * Whether a stored path is free of traversal. Paths recorded before
     * upstream metadata was validated may not be. The organization prefix is
     * not checked, because renaming an organization leaves its archives under
     * the old slug.
     */
    public static function isSafeStoredPath(string $path): bool
    {
        if (str_starts_with($path, '/') || str_contains($path, '\\')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                return false;
            }
        }

        return true;
    }

    protected static function isPathSafeSegment(string $segment): bool
    {
        return preg_match('/^[A-Za-z0-9_.-]+$/', $segment) === 1
            && ! in_array($segment, ['.', '..'], true);
    }
}
