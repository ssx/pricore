<?php

namespace App\Domains\Mirror\Actions;

use App\Models\Package;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Throwable;

class UpdateMirrorPackageDescriptionAction
{
    /**
     * Take the package description from its newest stable upstream version,
     * or from its newest version when none is stable.
     *
     * @param  array<string, array<string, mixed>>  $versions  version => composer.json data
     */
    public function handle(Package $package, array $versions): void
    {
        $newestVersion = $this->newestVersion(array_map('strval', array_keys($versions)));
        $description = $newestVersion === null ? null : ($versions[$newestVersion]['description'] ?? null);

        if (! is_string($description) || trim($description) === '') {
            return;
        }

        $package->update(['description' => trim($description)]);
    }

    /**
     * @param  array<int, string>  $versions
     */
    protected function newestVersion(array $versions): ?string
    {
        $stable = array_values(array_filter(
            $versions,
            fn (string $version): bool => VersionParser::parseStability($version) === 'stable',
        ));

        $candidates = $stable === [] ? $versions : $stable;

        try {
            return Semver::rsort($candidates)[0] ?? null;
        } catch (Throwable) {
            // Upstream may advertise versions Composer cannot parse.
            return $candidates[0] ?? null;
        }
    }
}
