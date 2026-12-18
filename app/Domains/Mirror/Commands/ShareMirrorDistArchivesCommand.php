<?php

namespace App\Domains\Mirror\Commands;

use App\Domains\Mirror\Actions\ShareMirrorDistArchivesAction;
use Illuminate\Console\Command;

class ShareMirrorDistArchivesCommand extends Command
{
    protected $signature = 'dist:share-mirror-archives';

    protected $description = 'Move mirrored dist archives into shared storage so organizations keep one copy of each file';

    public function handle(ShareMirrorDistArchivesAction $action): int
    {
        $result = $action->handle();

        $this->components->info(
            "Moved {$result['moved']} archives into shared storage and deduplicated {$result['deduplicated']}."
        );

        if ($result['missing'] > 0) {
            $this->components->warn("Skipped {$result['missing']} archives whose file is missing.");
        }

        return self::SUCCESS;
    }
}
