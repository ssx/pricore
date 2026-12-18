<?php

use App\Domains\Mirror\Jobs\RefreshMirrorPackageJob;
use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Mirror\Jobs\SyncMirrorPackageJob;
use App\Domains\Mirror\Jobs\SyncMirrorVersionJob;
use App\Domains\Repository\Contracts\Data\RefData;
use App\Domains\Repository\Jobs\SyncRefJob;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Domains\Security\Actions\ScanOrganizationPackagesAction;
use App\Domains\Security\Jobs\ScanPackageVersionsJob;
use App\Domains\Security\Jobs\SyncAdvisoriesJob;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Repository;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
});

it('puts repository syncs on their own queue', function () {
    Queue::fake();

    $repository = Repository::factory()->create(['organization_uuid' => $this->organization->uuid]);

    SyncRepositoryJob::dispatch($repository);
    SyncRefJob::dispatch($repository, new RefData('v1.0.0', 'abc123', isTag: true));

    Queue::assertPushedOn('repositories', SyncRepositoryJob::class);
    Queue::assertPushedOn('repositories', SyncRefJob::class);
});

it('puts mirror syncs on the mirrors queue', function () {
    Queue::fake();

    $mirror = Mirror::factory()->create(['organization_uuid' => $this->organization->uuid]);
    $package = Package::factory()->create(['organization_uuid' => $this->organization->uuid]);

    SyncMirrorJob::dispatch($mirror);
    SyncMirrorPackageJob::dispatch($mirror, 'vendor/pkg', now());
    SyncMirrorVersionJob::dispatch($mirror, 'vendor/pkg', '1.0.0');
    RefreshMirrorPackageJob::dispatch($package);

    Queue::assertPushedOn('mirrors', SyncMirrorJob::class);
    Queue::assertPushedOn('mirrors', SyncMirrorPackageJob::class);
    Queue::assertPushedOn('mirrors', SyncMirrorVersionJob::class);
    Queue::assertPushedOn('mirrors', RefreshMirrorPackageJob::class);
});

it('puts security scans on the scans queue', function () {
    Queue::fake();

    $package = Package::factory()->create(['organization_uuid' => $this->organization->uuid]);

    ScanPackageVersionsJob::dispatch($package);
    SyncAdvisoriesJob::dispatch();

    Queue::assertPushedOn('scans', ScanPackageVersionsJob::class);
    Queue::assertPushedOn('scans', SyncAdvisoriesJob::class);
});

it('dispatches an organization scan batch on the scans queue', function () {
    Bus::fake();

    Package::factory()->create(['organization_uuid' => $this->organization->uuid]);

    app(ScanOrganizationPackagesAction::class)->handle($this->organization->fresh());

    Bus::assertBatched(fn (PendingBatch $batch) => $batch->queue() === 'scans');
});

it('runs repository syncs on a supervisor of their own', function () {
    $supervisors = config('horizon.defaults');

    expect($supervisors['supervisor-repositories']['queue'])->toBe(['repositories'])
        ->and($supervisors['supervisor-1']['queue'])->toBe(['default', 'mirrors', 'scans']);
});
