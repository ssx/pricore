<?php

use App\Domains\Mirror\Jobs\SyncMirrorVersionJob;
use App\Domains\Repository\Actions\PurgeDistArchiveFilesTask;
use App\Domains\Repository\Contracts\Data\DistArchiveData;
use App\Models\AccessToken;
use App\Models\DistArchive;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');

    $this->reference = str_repeat('a', 40);
    $this->upstreamDistUrl = 'https://satis.example.com/dists/vendor/pkg/1.0.0.zip';
    $this->sharedPath = DistArchiveData::sharedPathFor(hash('sha256', 'zip-contents'));

    $reference = $this->reference;
    $upstreamDistUrl = $this->upstreamDistUrl;

    Http::fake(function (Request $request) use ($reference, $upstreamDistUrl) {
        if (str_contains($request->url(), 'packages.json')) {
            return Http::response([
                'packages' => [
                    'vendor/pkg' => [
                        '1.0.0' => [
                            'name' => 'vendor/pkg',
                            'version' => '1.0.0',
                            'dist' => ['type' => 'zip', 'reference' => $reference, 'url' => $upstreamDistUrl],
                        ],
                    ],
                ],
            ]);
        }

        return Http::response('zip-contents');
    });

    $this->acme = Organization::factory()->create(['slug' => 'acme']);
    $this->beta = Organization::factory()->create(['slug' => 'beta']);
    $this->acmeMirror = Mirror::factory()->forOrganization($this->acme)->create(['url' => 'https://satis.example.com']);
    $this->betaMirror = Mirror::factory()->forOrganization($this->beta)->create(['url' => 'https://satis.example.com']);
});

function distDownloads(string $url): int
{
    return Http::recorded(fn (Request $request) => $request->url() === $url)->count();
}

function composerHeadersFor(Organization $organization): array
{
    $plainToken = Str::random(64);
    AccessToken::factory()->withPlainToken($plainToken)->neverExpires()->forOrganization($organization)->create();

    return ['Authorization' => "Bearer {$plainToken}"];
}

function versionOf(Organization $organization): PackageVersion
{
    return PackageVersion::query()
        ->whereIn('package_uuid', Package::query()->where('organization_uuid', $organization->uuid)->select('uuid'))
        ->sole();
}

it('stores one file for organizations mirroring the same package', function () {
    SyncMirrorVersionJob::dispatchSync($this->acmeMirror, 'vendor/pkg', '1.0.0');
    SyncMirrorVersionJob::dispatchSync($this->betaMirror, 'vendor/pkg', '1.0.0');

    expect(DistArchive::query()->pluck('path')->unique()->all())->toBe([$this->sharedPath])
        ->and(versionOf($this->acme)->dist_path)->toBe($this->sharedPath)
        ->and(versionOf($this->beta)->dist_path)->toBe($this->sharedPath)
        ->and(Storage::disk('local')->allFiles())->toBe([$this->sharedPath])
        // The second organization reused the archive instead of downloading it again
        ->and(distDownloads($this->upstreamDistUrl))->toBe(1);
});

it('downloads again for a mirror with credentials but keeps one file', function () {
    $this->betaMirror->update(['auth_type' => 'bearer', 'auth_credentials' => ['token' => 'secret']]);

    SyncMirrorVersionJob::dispatchSync($this->acmeMirror, 'vendor/pkg', '1.0.0');
    SyncMirrorVersionJob::dispatchSync($this->betaMirror, 'vendor/pkg', '1.0.0');

    expect(distDownloads($this->upstreamDistUrl))->toBe(2)
        ->and(Storage::disk('local')->allFiles())->toBe([$this->sharedPath])
        ->and(DistArchive::query()->whereNotNull('upstream_url')->count())->toBe(1);
});

it('does not hand a file downloaded with credentials to another organization', function () {
    $this->acmeMirror->update(['auth_type' => 'bearer', 'auth_credentials' => ['token' => 'secret']]);

    SyncMirrorVersionJob::dispatchSync($this->acmeMirror, 'vendor/pkg', '1.0.0');
    SyncMirrorVersionJob::dispatchSync($this->betaMirror, 'vendor/pkg', '1.0.0');

    expect(distDownloads($this->upstreamDistUrl))->toBe(2);
});

it('keeps a shared file until the last organization lets go of it', function () {
    SyncMirrorVersionJob::dispatchSync($this->acmeMirror, 'vendor/pkg', '1.0.0');
    SyncMirrorVersionJob::dispatchSync($this->betaMirror, 'vendor/pkg', '1.0.0');

    versionOf($this->acme)->delete();

    Storage::disk('local')->assertExists($this->sharedPath);

    versionOf($this->beta)->delete();

    Storage::disk('local')->assertMissing($this->sharedPath);
});

it('keeps a shared file when another organization purges its packages', function () {
    SyncMirrorVersionJob::dispatchSync($this->acmeMirror, 'vendor/pkg', '1.0.0');
    SyncMirrorVersionJob::dispatchSync($this->betaMirror, 'vendor/pkg', '1.0.0');

    app(PurgeDistArchiveFilesTask::class)->handle(Package::query()->where('organization_uuid', $this->acme->uuid)->pluck('uuid'));

    Storage::disk('local')->assertExists($this->sharedPath);
});

it('serves a shared file only to organizations holding the package', function () {
    SyncMirrorVersionJob::dispatchSync($this->acmeMirror, 'vendor/pkg', '1.0.0');

    $gamma = Organization::factory()->create(['slug' => 'gamma']);

    $this->withHeaders(composerHeadersFor($this->acme))
        ->get("/acme/dists/vendor/pkg/1.0.0/{$this->reference}.zip")
        ->assertOk()
        ->assertStreamedContent('zip-contents');

    $this->withHeaders(composerHeadersFor($gamma))
        ->get("/gamma/dists/vendor/pkg/1.0.0/{$this->reference}.zip")
        ->assertNotFound();
});

it('keeps repository archives in their organization', function () {
    $package = Package::factory()->forOrganization($this->acme)->create(['name' => 'acme/private']);
    $version = PackageVersion::factory()->forPackage($package)->create(['version' => '1.0.0', 'source_reference' => $this->reference]);
    $path = DistArchiveData::pathFor('acme', 'acme/private', '1.0.0', $this->reference);
    Storage::disk('local')->put($path, 'private-zip');
    DistArchive::factory()->forPackageVersion($version)->create(['path' => $path]);

    $this->withHeaders(composerHeadersFor($this->beta))
        ->get("/beta/dists/acme/private/1.0.0/{$this->reference}.zip")
        ->assertNotFound();
});

it('moves existing mirror archives into shared storage once', function () {
    foreach ([$this->acme, $this->beta] as $organization) {
        $mirror = Mirror::query()->where('organization_uuid', $organization->uuid)->sole();
        $package = Package::factory()->forOrganization($organization)->create(['name' => 'vendor/pkg', 'mirror_uuid' => $mirror->uuid]);
        $path = DistArchiveData::pathFor($organization->slug, 'vendor/pkg', '1.0.0', $this->reference);
        $version = PackageVersion::factory()->forPackage($package)->create([
            'version' => '1.0.0',
            'source_reference' => $this->reference,
            'dist_path' => $path,
            'composer_json' => ['name' => 'vendor/pkg', 'dist' => ['url' => $this->upstreamDistUrl]],
        ]);
        DistArchive::factory()->forPackageVersion($version)->create(['path' => $path]);
        Storage::disk('local')->put($path, 'zip-contents');
    }

    $this->artisan('dist:share-mirror-archives')
        ->expectsOutputToContain('Moved 1 archives into shared storage and deduplicated 1.')
        ->assertSuccessful();

    expect(Storage::disk('local')->allFiles())->toBe([$this->sharedPath])
        ->and(DistArchive::query()->pluck('path')->unique()->all())->toBe([$this->sharedPath])
        ->and(versionOf($this->acme)->dist_path)->toBe($this->sharedPath)
        ->and(versionOf($this->beta)->dist_path)->toBe($this->sharedPath)
        ->and(DistArchive::query()->whereNull('upstream_url')->count())->toBe(0);

    $this->artisan('dist:share-mirror-archives')
        ->expectsOutputToContain('Moved 0 archives into shared storage and deduplicated 0.')
        ->assertSuccessful();

    expect(Storage::disk('local')->allFiles())->toBe([$this->sharedPath]);
});
