<?php

namespace App\Support;

/**
 * Incremental backups of the cPanel mail folder with GNU tar
 * (Admin > Database Backups > Email backups, and `php artisan backup:email`).
 *
 *   tar --listed-incremental=<dir>/mail.snar --exclude='*\/.Trash' --exclude='*\/.Junk'
 *       --exclude='*\/.Spam' -czf <dir>/email_backup-<date>.tar.gz <home>/mail
 *
 * mail.snar remembers what is already saved, so after the first (full) backup
 * each archive holds only new and changed mail. Restoring needs the full one
 * and every later one, in order.
 *
 * Safety: the folder may be inside public_html, so web access to it is blocked
 * (.htaccess "Require all denied") before anything is written, and archives are
 * readable only by the account (chmod 600). Only fixed paths from the config
 * reach the command line; nothing from the browser does.
 */
class EmailBackup
{
    public const SNAR = 'mail.snar';
    private const RUNNING = '.email-backup.running';
    private const EXIT = '.email-backup.exit';
    private const ERRORS = '.email-backup.errors';
    private const LAST = '.email-backup.last.json';

    public static function dir(): string
    {
        return rtrim((string) config('site.email_backups_path'), '/\\');
    }

    public static function source(): string
    {
        return rtrim((string) config('site.email_source_path'), '/\\');
    }

    /** Why a backup cannot start, or null when it can. */
    public function problem(): ?string
    {
        if (!is_dir(self::source()) || !is_readable(self::source())) {
            return 'The mail folder ' . self::source() . ' was not found (set EMAIL_SOURCE_PATH in .env).';
        }
        if (!self::canRunCommands()) {
            return 'The server does not allow the website to run commands (exec is disabled in PHP). Run "php artisan backup:email" from a cPanel cron job instead.';
        }
        if ($this->running()) {
            return 'A backup is already running.';
        }
        return null;
    }

    public static function canRunCommands(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        return function_exists('exec') && !in_array('exec', $disabled, true) && DIRECTORY_SEPARATOR === '/';
    }

    /** The tar arguments for one archive (no shell). */
    public function command(string $archive): array
    {
        $dir = self::dir();
        return [
            (string) config('site.tar_binary', 'tar'),
            '--listed-incremental=' . $dir . '/' . self::SNAR,
            '--exclude=*/.Trash',
            '--exclude=*/.Junk',
            '--exclude=*/.Spam',
            '-czf', $dir . '/' . $archive,
            self::source(),
        ];
    }

    /** Next archive name: email_backup-YYYY-MM-DD.tar.gz, with the time when that is taken. */
    public function archiveName(bool $full): string
    {
        $base = 'email_backup-' . date('Y-m-d') . ($full ? '-full' : '');
        $name = "$base.tar.gz";
        if (file_exists(self::dir() . '/' . $name)) {
            $name = $base . '-' . date('His') . '.tar.gz';
        }
        return $name;
    }

    /** Make the folder (private) and block web access before anything is written. */
    public function prepareFolder(): bool
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return false;
        }
        $ht = $dir . '/.htaccess';
        $body = is_file($ht) ? (string) file_get_contents($ht) : '';
        if (!preg_match('/Require\s+all\s+denied|Deny\s+from\s+all/i', $body)) {
            $rules = "# Added by the admin panel (Email backups): no web access to backup files.\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
                . "Options -Indexes\n";
            if (@file_put_contents($ht, ltrim(rtrim($body) . "\n\n" . $rules)) === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Start a backup in the background (from the admin page). $full: forget mail.snar
     * first, so this archive holds all mail again.
     */
    public function start(bool $full): array
    {
        if ($problem = $this->problem()) {
            return [false, $problem];
        }
        if (!$this->prepareFolder()) {
            return [false, 'Could not create or protect the folder ' . self::dir() . ' (no permission).'];
        }
        if ($full) {
            @unlink(self::dir() . '/' . self::SNAR);
        }

        $dir = self::dir();
        $archive = $this->archiveName($full || !is_file($dir . '/' . self::SNAR));
        $q = fn (string $s) => escapeshellarg($s);
        $tar = implode(' ', array_map($q, $this->command($archive)));
        $script = "umask 077; $tar 2> " . $q("$dir/" . self::ERRORS) . '; echo $? > ' . $q("$dir/" . self::EXIT);

        file_put_contents("$dir/" . self::RUNNING, json_encode(['archive' => $archive, 'started' => time(), 'full' => $full]));
        @unlink("$dir/" . self::EXIT);
        exec('nohup sh -c ' . $q($script) . ' > /dev/null 2>&1 &');

        return [true, "Email backup started: $archive. It runs in the background; reload this page to see when it is done."];
    }

    /** Run a backup now and wait (artisan command). Returns [exit code, archive, errors]. */
    public function runNow(bool $full): array
    {
        if ($problem = $this->problem()) {
            return [1, null, $problem];
        }
        if (!$this->prepareFolder()) {
            return [1, null, 'Could not create or protect the folder ' . self::dir()];
        }
        if ($full) {
            @unlink(self::dir() . '/' . self::SNAR);
        }
        $archive = $this->archiveName($full || !is_file(self::dir() . '/' . self::SNAR));
        $old = umask(077);
        $proc = proc_open($this->command($archive), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $errors = '';
        if (is_resource($proc)) {
            stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            $code = proc_close($proc);
        } else {
            $code = 2;
        }
        umask($old);
        $this->saveLast(['archive' => $archive, 'started' => time(), 'finished' => time(), 'code' => $code, 'errors' => trim($errors), 'full' => $full]);
        return [$code, $archive, trim($errors)];
    }

    /** Is a background backup still running? Also files the result of a finished one. */
    public function running(): bool
    {
        $dir = self::dir();
        $runFile = "$dir/" . self::RUNNING;
        if (!is_file($runFile)) {
            return false;
        }
        if (!is_file("$dir/" . self::EXIT)) {
            return true;
        }
        $run = json_decode((string) file_get_contents($runFile), true) ?: [];
        $this->saveLast($run + [
            'finished' => filemtime("$dir/" . self::EXIT),
            'code'     => (int) trim((string) file_get_contents("$dir/" . self::EXIT)),
            'errors'   => trim((string) @file_get_contents("$dir/" . self::ERRORS, false, null, 0, 4000)),
        ]);
        @unlink($runFile);
        @unlink("$dir/" . self::EXIT);
        @unlink("$dir/" . self::ERRORS);
        return false;
    }

    /** For the admin page. */
    public function status(): array
    {
        $dir = self::dir();
        $running = $this->running();
        return [
            'running'  => $running ? (json_decode((string) @file_get_contents("$dir/" . self::RUNNING), true) ?: []) : null,
            'last'     => json_decode((string) @file_get_contents("$dir/" . self::LAST), true) ?: null,
            'hasSnar'  => is_file("$dir/" . self::SNAR),
            'source'   => self::source(),
            'problem'  => $running ? null : $this->problem(),
            'freeDisk' => is_dir($dir) ? @disk_free_space($dir) : @disk_free_space(dirname($dir)),
        ];
    }

    private function saveLast(array $info): void
    {
        $file = self::dir() . '/' . self::LAST;
        $path = self::dir() . '/' . ($info['archive'] ?? '');
        if (($info['archive'] ?? '') !== '' && is_file($path)) {
            @chmod($path, 0600);
            $info['size'] = filesize($path);
        }
        file_put_contents($file, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
