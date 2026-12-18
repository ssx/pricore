<?php

use App\Domains\Composer\Contracts\Data\VersionMetadataData;
use App\Domains\Repository\Actions\FilterChangedRefsAction;
use App\Domains\Repository\Actions\SyncRefAction;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\RefsCollectionData;
use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Repository\Contracts\Interfaces\GitProviderInterface;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelData\DataCollection;

uses()->group('repositories');

const ANNOTATED_TAG_OBJECT = '3f59fc6d3363220ae45e27aabe18da5c1e8f93b5';
const ANNOTATED_TAG_COMMIT = '0e1c0804935b67896b3c1d303735d16f407b9357';
const LIGHTWEIGHT_TAG_COMMIT = '1111111111111111111111111111111111111111';

beforeEach(function () {
    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->repository = Repository::factory()->forOrganization($this->organization)->create([
        'provider' => GitProvider::Git,
        'repo_identifier' => 'https://git.example.com/acme/widgets.git',
    ]);
});

it('records an annotated tag at the commit it points to', function () {
    Process::fake(['*' => Process::result(output: implode("\n", [
        LIGHTWEIGHT_TAG_COMMIT."\trefs/tags/1.0.0",
        ANNOTATED_TAG_OBJECT."\trefs/tags/101.0.45",
        ANNOTATED_TAG_COMMIT."\trefs/tags/101.0.45^{}",
    ])."\n")]);

    $tags = GitProviderFactory::make($this->repository)->getTags();

    expect($tags)->toBe([
        ['name' => '1.0.0', 'commit' => LIGHTWEIGHT_TAG_COMMIT],
        ['name' => '101.0.45', 'commit' => ANNOTATED_TAG_COMMIT],
    ]);
    Process::assertRan(fn (PendingProcess $process) => in_array('ls-remote', (array) $process->command, true)
        && in_array('--tags', (array) $process->command, true)
        && ! in_array('--refs', (array) $process->command, true));
});

it('never lists a peeled line as a tag of its own', function () {
    Process::fake(['*' => Process::result(output: ANNOTATED_TAG_COMMIT."\trefs/tags/v2.0.0^{}\n")]);

    expect(GitProviderFactory::make($this->repository)->getTags())->toBe([]);
});

it('syncs again a version stored at the tag object instead of its commit', function () {
    $package = Package::factory()->forOrganization($this->organization)->forRepository($this->repository)->create();
    PackageVersion::factory()->for($package)->create([
        'version' => '101.0.45',
        'source_reference' => ANNOTATED_TAG_OBJECT,
    ]);

    $tag = new RefData('101.0.45', ANNOTATED_TAG_COMMIT, isTag: true);
    $refs = app(FilterChangedRefsAction::class)->handle(new RefsCollectionData(
        tags: new DataCollection(RefData::class, [$tag]),
        branches: new DataCollection(RefData::class, []),
        all: new DataCollection(RefData::class, [$tag]),
    ), $this->repository);

    expect(collect($refs->all->toCollection())->pluck('name')->all())->toBe(['101.0.45']);
});

it('moves an existing version to the commit of its annotated tag on a resync', function () {
    Storage::fake('local');

    $package = Package::factory()->forOrganization($this->organization)->forRepository($this->repository)->create(['name' => 'acme/widgets']);
    $version = PackageVersion::factory()->for($package)->create([
        'version' => '101.0.45',
        'source_url' => 'https://git.example.com/acme/widgets.git',
        'source_reference' => ANNOTATED_TAG_OBJECT,
        'source_path' => null,
    ]);

    $provider = Mockery::mock(GitProviderInterface::class);
    $provider->shouldReceive('listDirectory')->andReturn([]);
    $provider->shouldReceive('getFileContent')
        ->andReturnUsing(fn (string $ref, string $path) => $path === 'composer.json'
            ? json_encode(['name' => 'acme/widgets', 'type' => 'library'])
            : null);
    $provider->shouldReceive('getRepositoryUrl')->andReturn('https://git.example.com/acme/widgets.git');
    $provider->shouldReceive('getRepositoryIdentifier')->andReturn('https://git.example.com/acme/widgets.git');
    $provider->shouldReceive('downloadArchive')->andReturnUsing(function (string $ref, string $outputPath) {
        file_put_contents($outputPath, "zip-for-{$ref}");

        return true;
    });

    $result = app(SyncRefAction::class)->handle(
        $provider,
        $this->repository,
        new RefData('101.0.45', ANNOTATED_TAG_COMMIT, isTag: true),
    );

    $metadata = VersionMetadataData::fromPackageVersion($version->fresh())->toArray();

    expect($result->updated)->toBe(1)
        ->and($metadata['source']['reference'])->toBe(ANNOTATED_TAG_COMMIT)
        ->and($metadata['dist']['reference'])->toBe(ANNOTATED_TAG_COMMIT);
});
