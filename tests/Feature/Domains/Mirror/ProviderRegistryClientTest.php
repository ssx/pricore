<?php

use App\Domains\Mirror\Exceptions\MirrorPackageNotFoundException;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Services\RegistryClient\ProviderRegistryClient;
use App\Domains\Mirror\Services\RegistryClient\RegistryClientFactory;
use App\Models\Mirror;
use App\Models\Organization;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->mirror = Mirror::factory()->create([
        'organization_uuid' => $this->organization->uuid,
        'url' => 'https://registry.example.com',
    ]);

    $this->includeHash = str_repeat('a', 64);
    $this->packageHash = str_repeat('b', 64);
});

/**
 * A provider-format root as repo.magento.com serves it: an empty inline
 * "packages" list and the package names in a provider-includes file.
 *
 * @param  array<string, mixed>  $providers
 * @return array<string, mixed>
 */
function fakeProviderRegistry(string $includeHash, array $providers): array
{
    return [
        'registry.example.com/packages.json' => Http::response([
            'packages' => [],
            'providers-url' => '/p/%package%$%hash%.json',
            'provider-includes' => [
                'p/provider-ce$%hash%.json' => ['sha256' => $includeHash],
            ],
        ]),
        "registry.example.com/p/provider-ce\${$includeHash}.json" => Http::response([
            'providers' => $providers,
        ]),
    ];
}

it('detects the provider format and lists packages from provider includes', function () {
    Http::fake(fakeProviderRegistry($this->includeHash, [
        'vendor/pkg' => ['sha256' => $this->packageHash],
        'vendor/other' => ['sha256' => $this->packageHash],
    ]));

    $client = RegistryClientFactory::make($this->mirror);

    expect($client)->toBeInstanceOf(ProviderRegistryClient::class);
    expect($client->getAvailablePackages())->toBe(['vendor/pkg', 'vendor/other']);
});

it('reads providers listed directly in packages.json', function () {
    Http::fake([
        'registry.example.com/packages.json' => Http::response([
            'providers-url' => '/p/%package%$%hash%.json',
            'providers' => ['vendor/pkg' => ['sha256' => $this->packageHash]],
        ]),
    ]);

    expect(RegistryClientFactory::make($this->mirror)->getAvailablePackages())->toBe(['vendor/pkg']);
});

it('fetches package versions from the providers-url with the package hash', function () {
    Http::fake([
        ...fakeProviderRegistry($this->includeHash, ['vendor/pkg' => ['sha256' => $this->packageHash]]),
        "registry.example.com/p/vendor/pkg\${$this->packageHash}.json" => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => null, 'url' => 'https://registry.example.com/archives/1.zip']],
                    '2.0.0' => ['name' => 'vendor/pkg', 'version' => '2.0.0', 'dist' => ['reference' => 'ref-2']],
                ],
            ],
        ]),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg');

    expect(array_keys($versions))->toBe(['1.0.0', '2.0.0']);
    expect($versions['2.0.0']['dist']['reference'])->toBe('ref-2');
});

it('fetches versions of a package whose name contains dots', function () {
    Http::fake([
        ...fakeProviderRegistry($this->includeHash, ['vendor/pkg.name' => ['sha256' => $this->packageHash]]),
        "registry.example.com/p/vendor/pkg.name\${$this->packageHash}.json" => Http::response([
            'packages' => [
                'vendor/pkg.name' => [
                    ['name' => 'vendor/pkg.name', 'version' => '1.0.0'],
                ],
            ],
        ]),
    ]);

    $versions = RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg.name');

    expect(array_keys($versions))->toBe(['1.0.0']);
});

it('throws a not found exception for packages the registry does not list', function () {
    Http::fake(fakeProviderRegistry($this->includeHash, ['vendor/pkg' => ['sha256' => $this->packageHash]]));

    RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/missing');
})->throws(MirrorPackageNotFoundException::class);

it('throws when a package metadata file fails to load', function (int $status, string $exception) {
    Http::fake([
        ...fakeProviderRegistry($this->includeHash, ['vendor/pkg' => ['sha256' => $this->packageHash]]),
        "registry.example.com/p/vendor/pkg\${$this->packageHash}.json" => Http::response('', $status),
    ]);

    expect(fn () => RegistryClientFactory::make($this->mirror)->getPackageVersions('vendor/pkg'))
        ->toThrow($exception);
})->with([
    'not found' => [404, MirrorPackageNotFoundException::class],
    'server error' => [500, MirrorSyncException::class],
]);

it('throws when a provider include fails to load', function () {
    Http::fake([
        ...fakeProviderRegistry($this->includeHash, []),
        "registry.example.com/p/provider-ce\${$this->includeHash}.json" => Http::response('', 401),
    ]);

    RegistryClientFactory::make($this->mirror);
})->throws(MirrorSyncException::class, 'Failed to fetch provider include');

it('drops providers with unsafe package names or hashes', function () {
    Http::fake(fakeProviderRegistry($this->includeHash, [
        'vendor/pkg' => ['sha256' => $this->packageHash],
        '../../etc/passwd' => ['sha256' => $this->packageHash],
        'vendor/bad-hash' => ['sha256' => '../../secret'],
        'vendor/no-hash' => [],
    ]));

    expect(RegistryClientFactory::make($this->mirror)->getAvailablePackages())->toBe(['vendor/pkg']);
});
