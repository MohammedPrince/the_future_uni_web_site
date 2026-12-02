<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ConfirmsPassword;
use App\Support\EmailBackup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Admin > Database Backups: list, download and delete the database backup files
 * in one folder on the server (config site.db_backups_path, env DB_BACKUPS_PATH),
 * and make, list, download and delete email backups in another
 * (config site.email_backups_path, env EMAIL_BACKUPS_PATH; see App\Support\EmailBackup).
 *
 * Safety rules:
 *  - Admin login plus the admin's own password again; locks after 15 minutes.
 *  - Only plain files directly inside those folders. A file name from the browser
 *    is used only if it matches a file in the current listing (no paths, no ../).
 *  - Hidden files (.htaccess) and sub folders are never listed, downloaded or deleted.
 *  - Downloads, deletes and unlocks are written to storage/logs/db-backups.log.
 */
class DatabaseBackupsController extends Controller
{
    use ConfirmsPassword;

    private const UNLOCK_SESSION_KEY = 'db_backups_unlocked';
    private const AUDIT_LOG = 'db-backups.log';

    public function index(Request $request)
    {
        $dir = $this->dir('db');
        $unlocked = $this->isUnlocked($request);
        $files = $unlocked && $dir ? $this->files($dir) : [];
        $emailDir = $this->dir('email');
        $emailFiles = $unlocked && $emailDir ? $this->files($emailDir) : [];

        return view('admin.db_backups', [
            'locked' => !$unlocked,
            'path' => (string) config('site.db_backups_path'),
            'dirOk' => $dir !== null,
            'files' => $files,
            'totalSize' => array_sum(array_column($files, 'size')),
            'webProtected' => $dir ? $this->webProtected($dir) : true,
            'publicFolder' => $dir ? $this->insidePublicHtml($dir) : false,
            'emailPath' => EmailBackup::dir(),
            'emailFiles' => $emailFiles,
            'emailTotal' => array_sum(array_column($emailFiles, 'size')),
            'emailProtected' => $emailDir ? $this->webProtected($emailDir) : true,
            'email' => $unlocked ? (new EmailBackup)->status() : null,
        ]);
    }

    public function unlock(Request $request)
    {
        if (!$this->tryUnlock($request)) {
            return redirect()->route('backups.index')->with('failure', 'Wrong password.');
        }

        return redirect()->route('backups.index');
    }

    public function lock(Request $request)
    {
        $this->lockPage($request);

        return redirect()->route('backups.index');
    }

    /** One file, as it is. */
    public function download(Request $request, string $file)
    {
        $set = $this->set($request);
        if ($redirect = $this->guard($request, $set)) {
            return $redirect;
        }

        $path = $this->resolve($file, $set);
        abort_if($path === null, 404);

        $this->audit('download', [$set . ': ' . basename($path)], $request);

        return response()->download($path, basename($path), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Selected files (or all) in one ZIP file. */
    public function downloadZip(Request $request)
    {
        $set = $this->set($request);
        if ($redirect = $this->guard($request, $set)) {
            return $redirect;
        }

        $paths = $this->selected($request, $set);
        if ($paths === []) {
            return $this->back($set)->with('failure', 'Select at least one file.');
        }

        if (count($paths) === 1) {
            return $this->download($request, basename($paths[0]));
        }

        if (!class_exists(ZipArchive::class)) {
            return $this->back($set)->with('failure', 'The PHP zip extension is not installed. Download the files one by one.');
        }

        @set_time_limit(0);
        @ignore_user_abort(true);

        $tmpDir = storage_path('app/tmp');
        File::ensureDirectoryExists($tmpDir);
        $zipPath = $tmpDir . '/backups-' . Str::random(16) . '.zip';

        // The ZIP is written to disk first: it needs as much free space as the files.
        $needed = array_sum(array_map('filesize', $paths));
        $free = @disk_free_space($tmpDir);
        if ($free !== false && $free < $needed * 1.05 + 50 * 1024 * 1024) {
            return $this->back($set)->with('failure', sprintf(
                'Not enough free disk space for one ZIP (%s MB needed, %s MB free). Download the files one by one.',
                number_format($needed / 1048576), number_format($free / 1048576)
            ));
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return $this->back($set)->with('failure', 'Could not create the ZIP file. Download the files one by one.');
        }
        foreach ($paths as $path) {
            $name = basename($path);
            $zip->addFile($path, $name);
            // .gz/.zip backups are already compressed: store them as they are (much faster).
            if (preg_match('/\.(gz|tgz|zip|bz2|xz|7z|zst)$/i', $name)) {
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }
        if (!$zip->close()) {
            File::delete($zipPath);

            return $this->back($set)->with('failure', 'Could not create the ZIP file (disk full?). Download the files one by one.');
        }

        $this->audit('download zip', array_map(fn ($p) => $set . ': ' . basename($p), $paths), $request);

        $label = $set === 'email' ? 'email-backups-' : 'database-backups-';

        return response()->download($zipPath, $label . now()->format('Y-m-d-His') . '.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend(true);
    }

    /** Selected files (or all). */
    public function delete(Request $request)
    {
        $set = $this->set($request);
        if ($redirect = $this->guard($request, $set)) {
            return $redirect;
        }

        $paths = $this->selected($request, $set);
        if ($paths === []) {
            return $this->back($set)->with('failure', 'Select at least one file.');
        }

        $deleted = [];
        $failed = [];
        foreach ($paths as $path) {
            (@unlink($path) ? $deleted[] = basename($path) : $failed[] = basename($path));
        }

        $this->audit('delete', array_map(fn ($n) => "$set: $n", $deleted), $request);
        if ($failed) {
            $this->audit('delete FAILED', array_map(fn ($n) => "$set: $n", $failed), $request);
        }

        $message = count($deleted) . ' file(s) deleted.';

        return $failed
            ? $this->back($set)->with('failure', $message . ' Could not delete: ' . implode(', ', $failed) . ' (no permission?).')
            : $this->back($set)->with('success', $message);
    }

    /** Writes a .htaccess that stops browsers from opening the folder. */
    public function protect(Request $request)
    {
        if ($redirect = $this->guard($request, 'db')) {
            return $redirect;
        }

        $dir = $this->dir('db');
        abort_if($dir === null, 404);

        $rules = "# Added by the admin panel (Database Backups): no web access to backup files.\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
            . "Options -Indexes\n";

        $file = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_file($file) && !$this->webProtected($dir)) {
            $rules = rtrim((string) file_get_contents($file)) . "\n\n" . $rules;
        }

        if (@file_put_contents($file, $rules) === false) {
            return redirect()->route('backups.index')->with('failure', 'Could not write .htaccess in the folder (no permission). Ask the host to block web access to it.');
        }

        $this->audit('protect folder', [], $request);

        return redirect()->route('backups.index')->with('success', 'Web access to the folder is now blocked by .htaccess. Check it by opening a backup address in a private window: it must show "Forbidden".');
    }

    /** Start an email backup in the background. */
    public function emailBackup(Request $request)
    {
        if (!$this->isUnlocked($request)) {
            return redirect()->route('backups.index')->with('failure', 'Database backups are locked. Enter your password again.');
        }

        [$ok, $message] = (new EmailBackup)->start($request->boolean('full'));
        $this->audit($ok ? 'email backup started' : 'email backup NOT started', [$message], $request);

        return $this->back('email')->with($ok ? 'success' : 'failure', $message);
    }

    // ----- Helpers ----------------------------------------------------------

    /** Which folder a request is about: 'db' (default) or 'email'. */
    private function set(Request $request): string
    {
        return $request->input('set') === 'email' ? 'email' : 'db';
    }

    private function back(string $set)
    {
        return redirect()->to(route('backups.index') . ($set === 'email' ? '#email-backups' : ''));
    }

    private function guard(Request $request, string $set)
    {
        if (!$this->isUnlocked($request)) {
            return redirect()->route('backups.index')->with('failure', 'Database backups are locked. Enter your password again.');
        }
        if ($this->dir($set) === null) {
            return $this->back($set)->with('failure', 'The backup folder was not found.');
        }

        return null;
    }

    /** The real backup folder, or null if it is missing. */
    private function dir(string $set): ?string
    {
        $path = trim((string) ($set === 'email' ? EmailBackup::dir() : config('site.db_backups_path')));
        $real = $path === '' ? false : realpath($path);

        return $real !== false && is_dir($real) ? $real : null;
    }

    /** Plain, visible files directly in the folder, newest first. */
    private function files(string $dir): array
    {
        $files = [];
        foreach (new \DirectoryIterator($dir) as $item) {
            if ($item->isDot() || $item->isLink() || !$item->isFile() || str_starts_with($item->getFilename(), '.')
                || $item->getFilename() === EmailBackup::SNAR) {
                continue;
            }
            $files[] = [
                'name' => $item->getFilename(),
                'size' => $item->getSize(),
                'modified' => $item->getMTime(),
            ];
        }
        usort($files, fn ($a, $b) => [$b['modified'], $a['name']] <=> [$a['modified'], $b['name']]);

        return $files;
    }

    /** Full path of a listed file, or null. Never trusts the name for a path. */
    private function resolve(string $name, string $set): ?string
    {
        $dir = $this->dir($set);
        if ($dir === null || $name !== basename($name)) {
            return null;
        }
        foreach ($this->files($dir) as $file) {
            if (hash_equals($file['name'], $name)) {
                return $dir . DIRECTORY_SEPARATOR . $file['name'];
            }
        }

        return null;
    }

    /** Paths of the ticked files, or of all files with all=1. */
    private function selected(Request $request, string $set): array
    {
        $request->validate([
            'files' => ['nullable', 'array', 'max:1000'],
            'files.*' => ['string', 'max:255'],
            'all' => ['nullable', 'in:1'],
        ]);

        $names = $request->input('all') === '1'
            ? array_column($this->files($this->dir($set)), 'name')
            : (array) $request->input('files', []);

        return array_values(array_unique(array_filter(array_map(fn ($n) => $this->resolve((string) $n, $set), $names))));
    }

    private function webProtected(string $dir): bool
    {
        $file = $dir . DIRECTORY_SEPARATOR . '.htaccess';

        return is_file($file) && preg_match('/Require\s+all\s+denied|Deny\s+from\s+all/i', (string) @file_get_contents($file)) === 1;
    }

    private function insidePublicHtml(string $dir): bool
    {
        return preg_match('#[\\\\/](public_html|httpdocs|www|htdocs)([\\\\/]|$)#i', $dir) === 1;
    }
}
