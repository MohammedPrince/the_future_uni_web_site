<?php

namespace App\Console\Commands;

use App\Support\EmailBackup;
use Illuminate\Console\Command;

/** Incremental backup of the cPanel mail folder (same as Admin > Database Backups > Email backups). */
class BackupEmail extends Command
{
    protected $signature = 'backup:email {--full : Save all mail again, not only what is new}';

    protected $description = 'Back up the mail folder into EMAIL_BACKUPS_PATH with tar (incremental)';

    public function handle(): int
    {
        [$code, $archive, $errors] = (new EmailBackup)->runNow((bool) $this->option('full'));

        if ($archive === null) {
            $this->error($errors);
            return self::FAILURE;
        }
        // tar exit code 1 = some mail changed while it was being saved: the archive is fine.
        if ($code > 1) {
            $this->error("tar failed ($code): $errors");
            return self::FAILURE;
        }
        $this->info('Saved ' . EmailBackup::dir() . '/' . $archive);
        return self::SUCCESS;
    }
}
