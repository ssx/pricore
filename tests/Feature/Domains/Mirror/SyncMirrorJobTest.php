<?php

use App\Domains\Mirror\Actions\CreateMirrorSyncLogAction;
use App\Domains\Mirror\Actions\RemoveVanishedMirrorPackagesAction;
use App\Domains\Mirror\Exceptions\MirrorSyncException;
use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Mirror\Jobs\SyncMirrorPackageJob;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Domains\Repository\Contracts\Enums\SyncStatus;
use App\Models\Mirror;
use App\Models\MirrorSyncLog;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use Composer\MetadataMinifier\MetadataMinifier;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\PendingBatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->mirror = Mirror::factory()->create([
        'organization_uuid' => $this->organization->uuid,
        'url' => 'https://satis.example.com',
        'sync_status' => RepositorySyncStatus::Pending,
        'mirror_dist' => false,
    ]);
});

it('completes with success status when registry has no packages', function () {
    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'includes' => [
                'include/all.json' => ['sha1' => 'abc'],
            ],
        ]),
        'satis.example.com/include/all.json' => Http::response([
            'packages' => [],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $this->mirror->refresh();
    expect($this->mirror->sync_status)->toBe(RepositorySyncStatus::Ok);
    expect($this->mirror->last_synced_at)->not->toBeNull();

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Success);
    expect($syncLog->completed_at)->not->toBeNull();
});

it('syncs the versions of available packages', function () {
    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']],
                    '2.0.0' => ['name' => 'vendor/pkg', 'version' => '2.0.0', 'dist' => ['reference' => 'def']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $package = Package::query()->where('name', 'vendor/pkg')->sole();
    expect($package->versions()->orderBy('version')->pluck('version')->all())->toBe(['1.0.0', '2.0.0']);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Success)
        ->and($syncLog->versions_added)->toBe(2)
        ->and($syncLog->details['packages_found'])->toBe(1)
        ->and($syncLog->details['versions_found'])->toBe(2);

    expect($this->mirror->refresh()->sync_status)->toBe(RepositorySyncStatus::Ok);
});

it('dispatches one batched job per package', function () {
    Bus::fake(SyncMirrorPackageJob::class);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => ['1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0']],
                'vendor/other' => ['1.0.0' => ['name' => 'vendor/other', 'version' => '1.0.0']],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    Bus::assertBatched(fn (PendingBatch $pendingBatch) => $pendingBatch->jobs
        ->map(fn (SyncMirrorPackageJob $syncMirrorPackageJob) => $syncMirrorPackageJob->packageName)
        ->all() === ['vendor/pkg', 'vendor/other']);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Pending)
        ->and($syncLog->batch_id)->not->toBeNull();
});

it('skips unchanged versions and only dispatches jobs for new ones', function () {
    $this->mirror->update(['mirror_dist' => false]);

    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
    ]);

    PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc',
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']],
                    '2.0.0' => ['name' => 'vendor/pkg', 'version' => '2.0.0', 'dist' => ['reference' => 'new-ref']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->versions_skipped)->toBe(1)
        ->and($syncLog->versions_added)->toBe(1)
        ->and($syncLog->details['versions_skipped_unchanged'])->toBe(1)
        ->and($syncLog->details['total_jobs'])->toBe(2);
});

it('marks mirror as failed when registry is unreachable', function () {
    Http::fake([
        'satis.example.com/packages.json' => Http::response('Not Found', 404),
    ]);

    try {
        SyncMirrorJob::dispatchSync($this->mirror);
    } catch (MirrorSyncException) {
        // Expected
    }

    $this->mirror->refresh();
    expect($this->mirror->sync_status)->toBe(RepositorySyncStatus::Failed);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Failed);
    expect($syncLog->error_message)->toContain('HTTP 404');
});

it('rejects an existing mirror that resolves to a private address at runtime', function () {
    $this->mirror->update(['url' => 'http://127.0.0.1:8080']);
    Http::fake();

    try {
        SyncMirrorJob::dispatchSync($this->mirror);
    } catch (MirrorSyncException) {
        // Expected
    }

    $this->mirror->refresh();
    expect($this->mirror->sync_status)->toBe(RepositorySyncStatus::Failed);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Failed)
        ->and($syncLog->error_message)->toContain('private or reserved');

    Http::assertNothingSent();
});

it('syncs an allowlisted private mirror origin', function () {
    config()->set('pricore.mirrors.allowed_private_hosts', ['satis.internal']);
    $this->hostResolver->set('satis.internal', ['10.0.0.10']);
    $this->mirror->update(['url' => 'https://satis.internal']);

    Http::fake([
        'satis.internal/packages.json' => Http::response([
            'includes' => ['include/all.json' => ['sha1' => 'abc']],
        ]),
        'satis.internal/include/all.json' => Http::response(['packages' => []]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect($this->mirror->refresh()->sync_status)->toBe(RepositorySyncStatus::Ok);
    Http::assertSentCount(2);
});

it('removes stale versions during sync', function () {
    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
    ]);

    $staleVersion = PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '0.1.0',
        'source_reference' => 'old',
    ]);

    PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'keep',
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'keep']],
                ],
            ],
        ]),
    ]);

    // Versions written in the same second as the sync starts are kept.
    $this->travel(1)->second();

    SyncMirrorJob::dispatchSync($this->mirror);

    $this->assertDatabaseMissing('package_versions', ['uuid' => $staleVersion->uuid]);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->versions_removed)->toBe(1);
});

it('completes with empty sync when all versions are unchanged', function () {
    $this->mirror->update(['mirror_dist' => false]);

    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
    ]);

    PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc',
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $this->mirror->refresh();
    expect($this->mirror->sync_status)->toBe(RepositorySyncStatus::Ok);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Success);
    expect($syncLog->versions_skipped)->toBe(1);
});

it('supports the Composer v2 metadata format', function () {
    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg'],
        ]),
        'satis.example.com/p2/vendor/pkg.json' => Http::response([
            'minified' => 'composer/2.0',
            'packages' => [
                'vendor/pkg' => MetadataMinifier::minify([
                    ['name' => 'vendor/pkg', 'version' => '2.0.0', 'version_normalized' => '2.0.0.0', 'dist' => ['reference' => 'def']],
                    ['name' => 'vendor/pkg', 'version' => '1.0.0', 'version_normalized' => '1.0.0.0', 'dist' => ['reference' => 'abc']],
                ]),
            ],
        ]),
        'satis.example.com/p2/vendor/pkg~dev.json' => Http::response('Not Found', 404),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->details['packages_found'])->toBe(1);
    expect($syncLog->details['versions_found'])->toBe(2);
});

it('supports includes format in packages.json', function () {
    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'includes' => [
                'include/all$abc123.json' => ['sha1' => 'abc123'],
            ],
        ]),
        'satis.example.com/include/all$abc123.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->details['packages_found'])->toBe(1);
    expect($syncLog->details['versions_found'])->toBe(1);
});

it('supports the provider format in packages.json', function () {
    $includeHash = str_repeat('a', 64);
    $packageHash = str_repeat('b', 64);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [],
            'providers-url' => '/p/%package%$%hash%.json',
            'provider-includes' => [
                'p/provider-ce$%hash%.json' => ['sha256' => $includeHash],
            ],
        ]),
        "satis.example.com/p/provider-ce\${$includeHash}.json" => Http::response([
            'providers' => ['vendor/pkg' => ['sha256' => $packageHash]],
        ]),
        "satis.example.com/p/vendor/pkg\${$packageHash}.json" => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->details['packages_found'])->toBe(1);
    expect($syncLog->details['versions_found'])->toBe(1);
});

it('keeps versions of a package whose metadata fails to load and syncs the others', function () {
    $failingPackage = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
    ]);

    $failingPackageVersion = PackageVersion::factory()->create([
        'package_uuid' => $failingPackage->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc',
    ]);

    $otherPackage = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/other',
    ]);

    $staleVersion = PackageVersion::factory()->create([
        'package_uuid' => $otherPackage->uuid,
        'version' => '0.1.0',
        'source_reference' => 'old',
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/other', 'vendor/pkg'],
        ]),
        'satis.example.com/p2/vendor/other.json' => Http::response([
            'minified' => 'composer/2.0',
            'packages' => [
                'vendor/other' => MetadataMinifier::minify([
                    ['name' => 'vendor/other', 'version' => '1.0.0', 'version_normalized' => '1.0.0.0', 'dist' => ['reference' => 'new']],
                ]),
            ],
        ]),
        'satis.example.com/p2/vendor/other~dev.json' => Http::response('Not Found', 404),
        'satis.example.com/p2/vendor/pkg.json' => Http::response('Server Error', 500),
        'satis.example.com/p2/vendor/pkg~dev.json' => Http::response([
            'minified' => 'composer/2.0',
            'packages' => [
                'vendor/pkg' => MetadataMinifier::minify([
                    ['name' => 'vendor/pkg', 'version' => 'dev-main', 'version_normalized' => 'dev-main', 'dist' => ['reference' => 'dev']],
                ]),
            ],
        ]),
    ]);

    // Versions written in the same second as the sync starts are kept.
    $this->travel(1)->second();

    SyncMirrorJob::dispatchSync($this->mirror);

    $this->assertDatabaseHas('package_versions', ['uuid' => $failingPackageVersion->uuid]);
    $this->assertDatabaseMissing('package_versions', ['uuid' => $staleVersion->uuid]);

    expect($otherPackage->versions()->pluck('version')->all())->toBe(['1.0.0'])
        ->and($failingPackage->versions()->pluck('version')->all())->toBe(['1.0.0']);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Success)
        ->and($syncLog->versions_removed)->toBe(1)
        ->and($syncLog->details['packages_found'])->toBe(2)
        ->and($syncLog->details['packages_failed'])->toBe(['vendor/pkg']);
});

it('marks the sync as failed when every package fails to load', function () {
    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
    ]);

    $packageVersion = PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc',
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'metadata-url' => '/p2/%package%.json',
            'available-packages' => ['vendor/pkg', 'vendor/other'],
        ]),
        'satis.example.com/p2/*' => Http::response('Unauthorized', 401),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect(PackageVersion::query()->pluck('uuid')->all())->toBe([$packageVersion->uuid]);

    $this->mirror->refresh();
    expect($this->mirror->sync_status)->toBe(RepositorySyncStatus::Failed);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->status)->toBe(SyncStatus::Failed)
        ->and($syncLog->error_message)->toContain('vendor/pkg')
        ->and($syncLog->error_message)->toContain('HTTP 401')
        ->and($syncLog->details['packages_failed'])->toBe(['vendor/pkg', 'vendor/other']);
});

it('skips package names and versions that would escape the package directory on the dist disk', function () {
    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']],
                    '2.0.0/../../../../victim/vendor/pkg/2.0.0' => ['name' => 'vendor/pkg', 'dist' => ['reference' => 'def']],
                ],
                '../../victim/pkg' => [
                    '1.0.0' => ['name' => '../../victim/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect(Package::query()->pluck('name')->all())->toBe(['vendor/pkg'])
        ->and(PackageVersion::query()->pluck('version')->all())->toBe(['1.0.0']);
});

it('removes packages that are no longer listed upstream', function () {
    $vanishedPackage = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/gone',
    ]);

    PackageVersion::factory()->count(2)->sequence(['version' => '1.0.0'], ['version' => '2.0.0'])->create([
        'package_uuid' => $vanishedPackage->uuid,
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => ['1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']]],
            ],
        ]),
    ]);

    // Versions written in the same second as the sync starts are kept.
    $this->travel(1)->second();

    SyncMirrorJob::dispatchSync($this->mirror);

    $this->assertModelMissing($vanishedPackage);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->versions_removed)->toBe(2)
        ->and($syncLog->details['stale_versions_removed'])->toBe(2);
});

it('keeps a vanished package that gained a version after upstream was listed', function () {
    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/gone',
    ]);

    $version = PackageVersion::factory()->create(['package_uuid' => $package->uuid, 'version' => '1.0.0']);

    $removed = app(RemoveVanishedMirrorPackagesAction::class)->handle($this->mirror, ['vendor/pkg'], now()->subMinute());

    expect($removed)->toBe(0);
    $this->assertModelExists($package);
    $this->assertModelExists($version);
});

it('fetches provider includes once for all package jobs of a sync', function () {
    $includeHash = str_repeat('a', 64);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [],
            'providers-url' => '/p/%package%$%hash%.json',
            'provider-includes' => [
                'p/provider-ce$%hash%.json' => ['sha256' => $includeHash],
            ],
        ]),
        "satis.example.com/p/provider-ce\${$includeHash}.json" => Http::response([
            'providers' => [
                'vendor/pkg' => ['sha256' => str_repeat('b', 64)],
                'vendor/other' => ['sha256' => str_repeat('c', 64)],
            ],
        ]),
        'satis.example.com/p/vendor/pkg$*' => Http::response([
            'packages' => ['vendor/pkg' => ['1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['reference' => 'abc']]]],
        ]),
        'satis.example.com/p/vendor/other$*' => Http::response([
            'packages' => ['vendor/other' => ['1.0.0' => ['name' => 'vendor/other', 'version' => '1.0.0', 'dist' => ['reference' => 'def']]]],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect(PackageVersion::query()->count())->toBe(2);

    expect(Http::recorded(fn (Request $request) => str_contains($request->url(), 'provider-ce'))->count())->toBe(1);
});

it('fails a sync log left pending when the worker kills the job', function () {
    $syncLog = app(CreateMirrorSyncLogAction::class)->handle($this->mirror);

    (new SyncMirrorJob($this->mirror))->failed(new RuntimeException('App\\Domains\\Mirror\\Jobs\\SyncMirrorJob has timed out.'));

    expect($syncLog->refresh()->status)->toBe(SyncStatus::Failed)
        ->and($syncLog->completed_at)->not->toBeNull()
        ->and($syncLog->error_message)->toContain('has timed out')
        ->and($this->mirror->refresh()->sync_status)->toBe(RepositorySyncStatus::Failed);
});

it('takes the package description from the newest stable version', function () {
    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'description' => 'Old', 'dist' => ['reference' => 'a']],
                    '2.0.0' => ['name' => 'vendor/pkg', 'version' => '2.0.0', 'description' => ' Current ', 'dist' => ['reference' => 'b']],
                    '3.0.0-beta1' => ['name' => 'vendor/pkg', 'version' => '3.0.0-beta1', 'description' => 'Beta', 'dist' => ['reference' => 'c']],
                    'dev-main' => ['name' => 'vendor/pkg', 'version' => 'dev-main', 'description' => 'Dev', 'dist' => ['reference' => 'd']],
                ],
                'vendor/beta' => [
                    '1.0.0-RC1' => ['name' => 'vendor/beta', 'version' => '1.0.0-RC1', 'description' => 'Release candidate', 'dist' => ['reference' => 'e']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect(Package::query()->where('name', 'vendor/pkg')->sole()->description)->toBe('Current')
        ->and(Package::query()->where('name', 'vendor/beta')->sole()->description)->toBe('Release candidate');
});

it('updates the description of an existing mirrored package', function () {
    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
        'description' => 'Outdated',
    ]);

    PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '1.0.0',
        'source_reference' => 'abc',
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response([
            'packages' => [
                'vendor/pkg' => [
                    '1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0', 'description' => 'Fresh', 'dist' => ['reference' => 'abc']],
                ],
            ],
        ]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect($package->refresh()->description)->toBe('Fresh');
});

/**
 * A sync log whose batch still has jobs waiting, as a sync in progress leaves it.
 */
function startUnfinishedMirrorSync(Mirror $mirror): MirrorSyncLog
{
    $batchRepository = app(BatchRepository::class);
    $batch = $batchRepository->store(Bus::batch([])->name("sync-mirror:{$mirror->uuid}"));
    $batchRepository->incrementTotalJobs($batch->id, 5);

    $syncLog = app(CreateMirrorSyncLogAction::class)->handle($mirror);
    $syncLog->update(['batch_id' => $batch->id]);

    return $syncLog;
}

it('skips a sync while the previous sync batch is still running', function () {
    Http::fake();

    startUnfinishedMirrorSync($this->mirror);

    SyncMirrorJob::dispatchSync($this->mirror);

    Http::assertNothingSent();
    expect(MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->count())->toBe(1);
});

it('syncs again once the previous sync batch is cancelled', function () {
    Bus::fake(SyncMirrorPackageJob::class);

    Http::fake([
        'satis.example.com/packages.json' => Http::response(['packages' => ['vendor/pkg' => ['1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0']]]]),
    ]);

    $syncLog = startUnfinishedMirrorSync($this->mirror);
    app(BatchRepository::class)->cancel($syncLog->batch_id);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect(MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->count())->toBe(2);
});

it('syncs again when the previous sync batch has run for over a day', function () {
    Bus::fake(SyncMirrorPackageJob::class);

    Http::fake([
        'satis.example.com/packages.json' => Http::response(['packages' => ['vendor/pkg' => ['1.0.0' => ['name' => 'vendor/pkg', 'version' => '1.0.0']]]]),
    ]);

    $syncLog = startUnfinishedMirrorSync($this->mirror);
    DB::table('job_batches')->where('id', $syncLog->batch_id)->update(['created_at' => now()->subDays(2)->getTimestamp()]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect(MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->count())->toBe(2);
});

it('skips versions without an upstream reference whose derived reference is unchanged', function () {
    $this->mirror->update(['mirror_dist' => false]);

    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
    ]);

    $composerJson = ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['url' => 'https://satis.example.com/1.0.0.zip', 'type' => 'zip']];

    PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '1.0.0',
        'source_reference' => hash('sha256', '1.0.0'.json_encode($composerJson)),
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response(['packages' => ['vendor/pkg' => ['1.0.0' => $composerJson]]]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    $syncLog = MirrorSyncLog::where('mirror_uuid', $this->mirror->uuid)->latest()->first();
    expect($syncLog->details['versions_skipped_unchanged'])->toBe(1)
        ->and($syncLog->details['total_jobs'])->toBe(1);
});

it('syncs again a version stored with the empty reference its registry sends', function () {
    $this->mirror->update(['mirror_dist' => false]);

    $package = Package::factory()->withoutRepository()->create([
        'organization_uuid' => $this->organization->uuid,
        'mirror_uuid' => $this->mirror->uuid,
        'name' => 'vendor/pkg',
    ]);

    $composerJson = ['name' => 'vendor/pkg', 'version' => '1.0.0', 'dist' => ['url' => 'https://satis.example.com/1.0.0.zip', 'type' => 'zip', 'reference' => '']];

    PackageVersion::factory()->create([
        'package_uuid' => $package->uuid,
        'version' => '1.0.0',
        'source_reference' => '',
    ]);

    Http::fake([
        'satis.example.com/packages.json' => Http::response(['packages' => ['vendor/pkg' => ['1.0.0' => $composerJson]]]),
    ]);

    SyncMirrorJob::dispatchSync($this->mirror);

    expect(PackageVersion::query()->where('package_uuid', $package->uuid)->sole()->source_reference)
        ->toBe(hash('sha256', '1.0.0'.json_encode($composerJson)));
});
