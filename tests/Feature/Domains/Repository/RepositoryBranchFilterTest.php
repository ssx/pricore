<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Repository\Actions\FilterBranchesAction;
use App\Domains\Repository\Actions\RemoveStaleVersionsAction;
use App\Domains\Repository\Contracts\Data\ComposerMetadataData;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Contracts\Data\RefsCollectionData;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\DistArchive;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelData\DataCollection;

use function Pest\Laravel\actingAs;

uses()->group('repositories');

/**
 * @param  array<int, string>  $tags
 * @param  array<int, string>  $branches
 */
function branchFilterRefs(array $tags = [], array $branches = []): RefsCollectionData
{
    $tagData = array_map(fn (string $name) => new RefData($name, "commit-{$name}", isTag: true), $tags);
    $branchData = array_map(fn (string $name) => new RefData($name, "commit-{$name}"), $branches);

    return new RefsCollectionData(
        tags: new DataCollection(RefData::class, $tagData),
        branches: new DataCollection(RefData::class, $branchData),
        all: new DataCollection(RefData::class, [...$tagData, ...$branchData]),
    );
}

/**
 * @param  array<int, string>|null  $filter
 * @return array{tags: array<int, string>, branches: array<int, string>, all: array<int, string>}
 */
function filteredRefNames(?array $filter): array
{
    $repository = Repository::factory()->create(['branch_filter' => $filter]);
    $refs = app(FilterBranchesAction::class)->handle(
        $repository,
        branchFilterRefs(['v1.0.0'], ['main', 'develop', 'release/2.0', 'release/2.1', 'feature/login']),
    );

    $names = fn (DataCollection $refs): array => collect($refs->toCollection())->pluck('name')->all();

    return ['tags' => $names($refs->tags), 'branches' => $names($refs->branches), 'all' => $names($refs->all)];
}

beforeEach(function () {
    Queue::fake();

    $this->admin = User::factory()->create();
    $this->organization = Organization::factory()->create(['owner_uuid' => $this->admin->uuid, 'slug' => 'acme']);
    joinOrganization($this->organization, $this->admin, OrganizationRole::Admin);
});

it('syncs every branch without a filter', function () {
    expect(filteredRefNames(null)['branches'])
        ->toBe(['main', 'develop', 'release/2.0', 'release/2.1', 'feature/login']);
});

it('syncs tags only with an empty filter', function () {
    expect(filteredRefNames([]))->toBe([
        'tags' => ['v1.0.0'],
        'branches' => [],
        'all' => ['v1.0.0'],
    ]);
});

it('syncs the branches that match a name or a wildcard', function () {
    expect(filteredRefNames(['main', 'release/*']))->toBe([
        'tags' => ['v1.0.0'],
        'branches' => ['main', 'release/2.0', 'release/2.1'],
        'all' => ['v1.0.0', 'main', 'release/2.0', 'release/2.1'],
    ]);
});

it('removes the versions and archives of branches the filter leaves out', function () {
    Storage::fake('local');

    $repository = Repository::factory()->forOrganization($this->organization)->create(['branch_filter' => ['main']]);
    $package = Package::factory()->forOrganization($this->organization)->forRepository($repository)->create(['name' => 'acme/site']);

    $versionFor = function (RefData $ref) use ($package): PackageVersion {
        $version = ComposerMetadataData::extractVersion($ref);
        $path = "acme/acme/site/{$version}.zip";
        Storage::disk('local')->put($path, 'zip');

        $packageVersion = PackageVersion::factory()->for($package)->create([
            'version' => $version,
            'source_reference' => $ref->commit,
            'dist_path' => $path,
        ]);
        DistArchive::factory()->forPackageVersion($packageVersion)->create(['path' => $path, 'source_reference' => $ref->commit]);

        return $packageVersion;
    };

    $tag = $versionFor(new RefData('v1.0.0', 'commit-v1.0.0', isTag: true));
    $main = $versionFor(new RefData('main', 'commit-main'));
    $feature = $versionFor(new RefData('feature/login', 'commit-feature/login'));

    $refs = app(FilterBranchesAction::class)->handle($repository, branchFilterRefs(['v1.0.0'], ['main', 'feature/login']));
    $removed = app(RemoveStaleVersionsAction::class)->handle($repository, $refs);

    expect($removed)->toBe(1)
        ->and($tag->fresh())->not->toBeNull()
        ->and($main->fresh())->not->toBeNull()
        ->and($feature->fresh())->toBeNull();
    Storage::disk('local')->assertExists([$tag->dist_path, $main->dist_path]);
    Storage::disk('local')->assertMissing($feature->dist_path);
});

it('lets an admin set the branch filter and starts a forced sync', function () {
    $repository = Repository::factory()->forOrganization($this->organization)->create();

    actingAs($this->admin)
        ->patch(route('organizations.repositories.update', [$this->organization->slug, $repository->uuid]), [
            'branch_filter' => ['main', 'release/*'],
        ])
        ->assertRedirect()
        ->assertSessionHas('status', 'Branch filter updated and a sync has been started.');

    expect($repository->fresh()->branch_filter)->toBe(['main', 'release/*'])
        ->and($repository->fresh()->full_sync_requested_at)->not->toBeNull();
    Queue::assertPushed(SyncRepositoryJob::class);
});

it('sets tags only and clears the filter through the API', function () {
    $repository = Repository::factory()->forOrganization($this->organization)->create();
    $token = personalAccessToken($this->admin, [TokenScope::WriteRepositories]);

    $this->withToken($token)
        ->patchJson("/api/v1/organizations/acme/repositories/{$repository->uuid}", ['branch_filter' => []])
        ->assertOk()
        ->assertJsonPath('branchFilter', []);

    expect($repository->fresh()->branch_filter)->toBe([]);

    $this->withToken($token)
        ->patchJson("/api/v1/organizations/acme/repositories/{$repository->uuid}", ['branch_filter' => null])
        ->assertOk()
        ->assertJsonPath('branchFilter', null);

    expect($repository->fresh()->branch_filter)->toBeNull();
    Queue::assertPushed(SyncRepositoryJob::class);
});

it('leaves the branch filter alone when it is not sent', function () {
    $repository = Repository::factory()->forOrganization($this->organization)->create(['branch_filter' => ['main']]);

    actingAs($this->admin)
        ->patch(route('organizations.repositories.update', [$this->organization->slug, $repository->uuid]), [
            'tag_format' => '{package}@{version}',
        ])
        ->assertRedirect();

    expect($repository->fresh()->branch_filter)->toBe(['main']);
});

it('rejects an invalid branch filter', function (mixed $filter) {
    $repository = Repository::factory()->forOrganization($this->organization)->create();

    actingAs($this->admin)
        ->patch(route('organizations.repositories.update', [$this->organization->slug, $repository->uuid]), [
            'branch_filter' => $filter,
        ])
        ->assertSessionHasErrors();

    expect($repository->fresh()->branch_filter)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'not a list' => ['main'],
    'empty pattern' => [['main', '']],
    'whitespace' => [['main branch']],
    'control character' => [["ma\x1Bin"]],
    'option-like' => [['--upload-pack=x']],
    'parent path' => [['release/..']],
    'overlong pattern' => [[str_repeat('a', 256)]],
    'too many patterns' => [array_map(fn (int $i) => "branch-{$i}", range(1, 51))],
]);
