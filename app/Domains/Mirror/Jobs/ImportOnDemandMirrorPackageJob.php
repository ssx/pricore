<?php

namespace App\Domains\Mirror\Jobs;

use App\Domains\Mirror\Actions\ResolveOnDemandMirrorPackageAction;
use App\Models\Organization;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Imports a package Composer asked for that has too many versions to import
 * before PHP-FPM ends the request.
 */
class ImportOnDemandMirrorPackageJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(
        public Organization $organization,
        public string $packageName,
    ) {
        $this->onQueue('imports');
    }

    public function uniqueId(): string
    {
        return "import-mirror-package-{$this->organization->uuid}-{$this->packageName}";
    }

    public function handle(ResolveOnDemandMirrorPackageAction $resolveOnDemandMirrorPackageAction): void
    {
        try {
            $resolveOnDemandMirrorPackageAction->handle($this->organization, $this->packageName);
        } finally {
            // Also after a failure, so the next request queues the import again.
            $resolveOnDemandMirrorPackageAction->forgetImporting($this->organization, $this->packageName);
        }
    }
}
