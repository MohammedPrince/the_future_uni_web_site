<?php

namespace App\Console\Commands;

use App\Support\PublicHtmlCleanup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Deletes again the public_html items an admin marked "delete if it comes back". */
class PurgeBlockedFiles extends Command
{
    protected $signature = 'security:purge-blocked';

    protected $description = 'Delete blocked public_html items (admin > Security scan) that have come back';

    public function handle(): int
    {
        $done = (new PublicHtmlCleanup)->purgeBlocked();
        foreach ($done as $name => $status) {
            $this->line("$name: $status");
        }
        if ($done) {
            Log::build(['driver' => 'single', 'path' => storage_path('logs/security-scan.log')])
                ->warning('purge blocked (schedule)', $done);
        }
        return self::SUCCESS;
    }
}
