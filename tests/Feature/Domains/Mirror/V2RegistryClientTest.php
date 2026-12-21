<?php

use App\Domains\Mirror\Exceptions\MirrorPackageNotFoundException;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Services\RegistryClient\InlineRegistryClient;
use App\Domains\Mirror\Services\RegistryClient\RegistryClientFactory;
use App\Domains\Mirror\Services\RegistryClient\V2RegistryClient;
use App\Models\Mirror;
use App\Models\Organization;
use Composer\MetadataMinifier\MetadataMinifier;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->mirror = Mirror::factory()->create([
        'organization_uuid' => $this->organization->uuid,
        'url' => 'https://registry.example.com',
    ]);
});

/**
 * Build a minified p2 metadata body, exactly as Pricore itself serves it.
 *
 * @param  array<int, array<string, mixed>>  $versions
 */
function fakeMetadataResponse(string $packageName, array $versions): array
{
    return [
        'minified' => 'composer/2.0',
        'packages' => [
            $packageName => MetadataMinifier::minify($versions),
        ],
    ];
}

it('detects the Composer v2 format and prioritizes it over inline packages', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
            // A stray v1 "packages" key must not take precedence.
            'packages' => ['vendor/legacy' => []],
        ]),
    ]);

    $client = RegistryClientFactory::make($this->mirror);

    expect($client)->toBeInstanceOf(V2RegistryClient::class);
    expect($client->getAvailablePackages())->toBe(['vendor/pkg']);
});

it('identifies itself to the registry as a Composer client', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
    ]);

    RegistryClientFactory::make($this->mirror);

    Http::assertSent(fn ($request) => str_starts_with($request->header('User-Agent')[0] ?? '', 'Composer/'));
});

it('falls back to the inline v1 client when no metadata-url is present', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0'],
                ],
            ],
        ]),
    ]);

    expect(RegistryClientFactory::make($this->mirror))
        ->toBeInstanceOf(InlineRegistryClient::class);
});

it('fetches and expands both stable and dev versions', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '2.0.0', 'version_normalized' => '2.0.0.0', 'dist' => ['reference' => 'ref-2', 'url' => 'https://registry.example.com/d/2.zip']],
            ['name' => 'vendor/pkg', 'version' => '1.0.0', 'version_normalized' => '1.0.0.0', 'dist' => ['reference' => 'ref-1', 'url' => 'https://registry.example.com/d/1.zip']],
        ])),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => 'dev-main', 'version_normalized' => 'dev-main', 'dist' => ['reference' => 'ref-dev']],
        ])),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toEqualCanonicalizing(['1.0.0', '2.0.0', 'dev-main']);
    // Expansion must restore each version's own dist reference (not leak the diff).
    expect($versions['2.0.0']['dist']['reference'])->toBe('ref-2');
    expect($versions['1.0.0']['dist']['reference'])->toBe('ref-1');
    expect($versions['dev-main']['dist']['reference'])->toBe('ref-dev');
});

it('keeps versions made only of digits under their own label', function () {
    // PHP turns the keys "42", "41" and "40" into integers; merging the stable
    // and dev versions must not renumber them.
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '42', 'version_normalized' => '42.0.0.0', 'dist' => ['reference' => 'ref-42']],
            ['name' => 'vendor/pkg', 'version' => '41', 'version_normalized' => '41.0.0.0', 'dist' => ['reference' => 'ref-41']],
            ['name' => 'vendor/pkg', 'version' => '40', 'version_normalized' => '40.0.0.0', 'dist' => ['reference' => 'ref-40']],
        ])),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => 'dev-main', 'version_normalized' => 'dev-main', 'dist' => ['reference' => 'ref-dev']],
        ])),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_map('strval', array_keys($versions)))->toEqualCanonicalizing(['42', '41', '40', 'dev-main']);

    foreach ($versions as $version => $composerJson) {
        expect($composerJson['version'])->toBe((string) $version);
    }
});

it('ignores a missing dev metadata file', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '1.0.0', 'version_normalized' => '1.0.0.0', 'dist' => ['reference' => 'ref-1']],
        ])),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response('Not Found', 404),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toBe(['1.0.0']);
});

it('throws when the stable metadata file fails to load', function (int $status) {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response('Error', $status),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => 'dev-main', 'version_normalized' => 'dev-main', 'dist' => ['reference' => 'ref-dev']],
        ])),
    ]);

    $client = RegistryClientFactory::make($this->mirror);

    expect(fn () => $client->getPackageVersions('vendor/pkg'))
        ->toThrow(MirrorSyncException::class, "HTTP {$status}");
})->with([404, 401, 429, 500]);

it('throws when the dev metadata file fails with anything other than a 404', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '1.0.0', 'version_normalized' => '1.0.0.0', 'dist' => ['reference' => 'ref-1']],
        ])),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response('Error', 500),
    ]);

    $client = RegistryClientFactory::make($this->mirror);

    expect(fn () => $client->getPackageVersions('vendor/pkg'))
        ->toThrow(MirrorSyncException::class, 'HTTP 500');
});

it('throws when the stable metadata file is malformed', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response('<html>Maintenance</html>'),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response('Not Found', 404),
    ]);

    $client = RegistryClientFactory::make($this->mirror);

    expect(fn () => $client->getPackageVersions('vendor/pkg'))
        ->toThrow(MirrorSyncException::class, 'Invalid metadata response');
});

it('throws when a v2 registry does not advertise available-packages', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'list' => '/packages/list.json',
        ]),
    ]);

    RegistryClientFactory::make($this->mirror);
})->throws(MirrorSyncException::class, 'available-packages');

it('rejects a private absolute metadata URL before requesting it', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => 'http://127.0.0.1/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
    ]);

    $client = RegistryClientFactory::make($this->mirror);

    expect(fn () => $client->getPackageVersions('vendor/pkg'))
        ->toThrow(MirrorSyncException::class, 'private or reserved');

    Http::assertSentCount(1);
});

it('drops upstream package names that could escape the archive directory', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg', '../victim-org', 'vendor/..', 'a/b/c'],
        ]),
    ]);

    $client = RegistryClientFactory::make($this->mirror);

    expect($client->getAvailablePackages())->toBe(['vendor/pkg']);
    expect(fn () => $client->getPackageVersions('../victim-org'))
        ->toThrow(MirrorPackageNotFoundException::class);
});

it('drops upstream versions and references that could escape the archive directory', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc123']],
            ['name' => 'vendor/pkg', 'version' => '../../victim-org/pkg/1.0.0', 'dist' => ['reference' => 'abc123']],
            ['name' => 'vendor/pkg', 'version' => '2.0.0', 'dist' => ['reference' => '../../x']],
        ])),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => 'dev-feature/foo', 'source' => ['reference' => 'def456']],
        ])),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toEqualCanonicalizing(['1.0.0', 'dev-feature/foo']);
});

it('drops unsafe package names and versions from an inline registry', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0'],
                    '../1.0.0' => ['name' => 'vendor/pkg', 'version' => '../1.0.0'],
                ],
                '../victim-org' => [
                    '1.0.0' => ['name' => '../victim-org', 'version' => '1.0.0'],
                ],
            ],
        ]),
    ]);

    $client = RegistryClientFactory::make($this->mirror);

    expect($client->getAvailablePackages())->toBe(['vendor/pkg']);
    expect(array_keys($client->getPackageVersions('vendor/pkg')))->toBe(['1.0.0']);
});

it('only checks the reference that sync stores', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc123'], 'source' => ['reference' => 'feature/foo']],
        ])),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response([], 404),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toBe(['1.0.0']);
});

it('reuses the root packages.json across clients of a full mirror', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0'],
                ],
            ],
        ]),
    ]);

    RegistryClientFactory::make($this->mirror);
    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toBe(['1.0.0']);
    Http::assertSentCount(1);
});

it('fetches the root packages.json again when a refresh is asked for', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::sequence()
            ->push(['packages' => ['vendor/pkg' => ['1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0']]]])
            ->push(['packages' => ['vendor/pkg' => ['2.0.0' => ['name' => 'vendor/pkg', 'version' => '2.0.0']]]]),
    ]);

    RegistryClientFactory::make($this->mirror);
    RegistryClientFactory::make($this->mirror, refresh: true);
    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toBe(['2.0.0']);
    Http::assertSentCount(2);
});

it('resolves a metadata-url starting with a slash against the host, as Composer does', function () {
    // Private Packagist subrepositories serve "/<subrepo>/p2/%package%.json".
    $this->mirror->update(['url' => 'https://registry.example.com/subrepo/']);

    Http::fake([
        'registry.example.com/subrepo/packages.json' => Http::response([
            'metadata-url' => '/subrepo/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/subrepo/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '1.0.0', 'version_normalized' => '1.0.0.0'],
        ])),
        'registry.example.com/subrepo/p2/vendor/pkg~dev.json' => Http::response([], 404),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toBe(['1.0.0']);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/subrepo/subrepo/'));
});

it('resolves a metadata-url without a leading slash against the base URL path', function () {
    $this->mirror->update(['url' => 'https://registry.example.com/subrepo']);

    Http::fake([
        'registry.example.com/subrepo/packages.json' => Http::response([
            'metadata-url' => 'p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/subrepo/p2/vendor/pkg.json' => Http::response(fakeMetadataResponse('vendor/pkg', [
            ['name' => 'vendor/pkg', 'version' => '1.0.0', 'version_normalized' => '1.0.0.0'],
        ])),
        'registry.example.com/subrepo/p2/vendor/pkg~dev.json' => Http::response([], 404),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toBe(['1.0.0']);
});

it('reads metadata that is not minified as complete versions', function () {
    // Satis and other registries serve every version in full. Expanding that
    // as a minified list would copy fields a version dropped from the one
    // listed before it.
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'registry.example.com/p2/vendor/pkg.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    ['name' => 'vendor/pkg', 'version' => '2.0.0', 'require' => ['php' => '~7.4.0'], 'autoload' => ['files' => ['src/registration.php']]],
                    ['name' => 'vendor/pkg', 'version' => '1.0.0'],
                ],
            ],
        ]),
        'registry.example.com/p2/vendor/pkg~dev.json' => Http::response([], 404),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect($versions['2.0.0']['require'])->toBe(['php' => '~7.4.0'])
        ->and($versions['1.0.0'])->not->toHaveKey('require')
        ->and($versions['1.0.0'])->not->toHaveKey('autoload');
});
