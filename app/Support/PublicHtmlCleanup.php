<?php

namespace App\Support;

/**
 * Browses the cPanel public_html folder and permanently deletes the files and
 * folders an admin selects (admin > Security scan > Clean up public_html).
 *
 * Items can also be put on a "delete again if it comes back" list; the scheduled
 * command security:purge-blocked deletes them whenever they reappear.
 *
 * Safety rules:
 *  - Only inside public_html. Folders are given as a path relative to it; every
 *    part must be a plain name (no "..", no slashes) and no part may be a link.
 *  - Never this website (or a folder holding it), a domain's document root (or a
 *    folder holding one), or cPanel's own top-level items.
 *  - Links are removed, never followed.
 */
class PublicHtmlCleanup
{
    /** cPanel items directly in public_html that must stay. */
    private const KEEP = ['.well-known', 'cgi-bin', '.htaccess', '.ftpquota'];

    private const COUNT_LIMIT = 3000;

    /** cPanel home (/home/fuedusd) or SECURITY_SCAN_ROOT, else the site. */
    public static function accountRoot(): string
    {
        $cfg = (string) config('app.security_scan_root');
        if ($cfg !== '' && is_dir($cfg)) {
            return self::norm((string) realpath($cfg));
        }
        $site = self::norm(base_path());
        if (preg_match('~^(/home\d*/[^/]+)/~', $site . '/', $m) && @is_readable($m[1])) {
            return $m[1];
        }
        return $site;
    }

    public static function root(): ?string
    {
        $dir = realpath(self::accountRoot() . '/public_html');
        return $dir === false ? null : self::norm($dir);
    }

    /** "a/b/c" -> "a/b/c" when it is a real folder inside public_html (no links), else null. */
    public static function cleanRel(string $rel): ?string
    {
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '') {
            return '';
        }
        foreach (explode('/', $rel) as $part) {
            if (!self::validName($part)) {
                return null;
            }
        }
        return $rel;
    }

    /** Absolute path of a folder inside public_html, or null when it is not a real folder there. */
    public function resolve(string $rel): ?string
    {
        $root = self::root();
        $rel = self::cleanRel($rel);
        if ($root === null || $rel === null) {
            return null;
        }
        if ($rel === '') {
            return $root;
        }
        $path = "$root/$rel";
        $real = realpath($path);
        // realpath differs when any part is a link: refuse to go through links.
        return ($real !== false && is_dir($path) && self::norm($real) === $path) ? $path : null;
    }

    /** Items of one folder with size, date, owner and why they are kept (if they are). */
    public function entries(string $rel = ''): array
    {
        $dir = $this->resolve($rel);
        if ($dir === null) {
            return [];
        }
        $rel = (string) self::cleanRel($rel);
        $blocked = $this->blocklist();
        $docroots = $this->domainRoots();
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = "$dir/$name";
            $key = self::key($rel, $name);
            $isLink = is_link($path);
            $isDir = !$isLink && is_dir($path);
            [$files, $bytes] = $isDir ? $this->measure($path) : [1, (int) @filesize($path)];
            $owner = @fileowner($path);
            $out[] = [
                'name'    => $name,
                'rel'     => $key,
                'kind'    => $isLink ? 'link' : ($isDir ? 'folder' : 'file'),
                'files'   => $files,
                'bytes'   => $bytes,
                'mtime'   => @filemtime($path) ?: null,
                'owner'   => $owner === false ? '?' : (function_exists('posix_getpwuid') ? (posix_getpwuid($owner)['name'] ?? $owner) : $owner),
                'keep'    => $this->keepReason($path, $rel === '', $docroots),
                'warning' => $isDir ? $this->appWarning($path) : null,
                'blocked' => isset($blocked[$key]),
            ];
        }
        usort($out, fn ($a, $b) => [$a['kind'] === 'file', strtolower($a['name'])] <=> [$b['kind'] === 'file', strtolower($b['name'])]);
        return $out;
    }

    /**
     * Permanently delete the named items of one folder.
     * Returns ['deleted' => [...], 'refused' => [...], 'failed' => [...]].
     * $block: also delete them again whenever they come back.
     */
    public function delete(array $names, string $rel, bool $block, string $by): array
    {
        $result = ['deleted' => [], 'refused' => [], 'failed' => []];
        $dir = $this->resolve($rel);
        if ($dir === null) {
            $result['refused'] = array_map('strval', $names);
            return $result;
        }
        $rel = (string) self::cleanRel($rel);
        $docroots = $this->domainRoots();
        $list = $this->blocklist();

        foreach (array_unique(array_map('strval', $names)) as $name) {
            $path = "$dir/$name";
            if (!self::validName($name) || $this->keepReason($path, $rel === '', $docroots) !== null) {
                $result['refused'][] = $name;
                continue;
            }
            if (file_exists($path) || is_link($path)) {
                $failed = [];
                $this->remove($path, $failed);
                if ($failed) {
                    $result['failed'][$name] = array_slice($failed, 0, 5);
                } else {
                    $result['deleted'][] = $name;
                }
            }
            if ($block) {
                $list[self::key($rel, $name)] ??= ['added' => date('Y-m-d H:i'), 'by' => $by, 'returned' => 0, 'last_returned' => null];
            }
        }
        if ($block) {
            $this->saveBlocklist($list);
        }
        return $result;
    }

    /** Delete every blocklisted item that has come back. Returns path => 'deleted' | 'failed'. */
    public function purgeBlocked(): array
    {
        $list = $this->blocklist();
        if (!$list) {
            return [];
        }
        $docroots = $this->domainRoots();
        $done = [];
        foreach ($list as $key => $info) {
            $parentRel = str_contains($key, '/') ? substr($key, 0, strrpos($key, '/')) : '';
            $dir = $this->resolve($parentRel);
            $path = $dir === null ? null : $dir . '/' . basename($key);
            if ($path === null || (!file_exists($path) && !is_link($path))
                || $this->keepReason($path, $parentRel === '', $docroots) !== null) {
                continue;
            }
            $failed = [];
            $this->remove($path, $failed);
            $done[$key] = $failed ? 'failed' : 'deleted';
            $list[$key]['returned'] = (int) ($info['returned'] ?? 0) + 1;
            $list[$key]['last_returned'] = date('Y-m-d H:i');
        }
        if ($done) {
            $this->saveBlocklist($list);
        }
        return $done;
    }

    public function unblock(string $key): void
    {
        $list = $this->blocklist();
        unset($list[$key]);
        $this->saveBlocklist($list);
    }

    /** relative path => info */
    public function blocklist(): array
    {
        $file = self::blocklistFile();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data)
            ? array_filter($data, fn ($v, $k) => is_array($v) && !in_array(self::cleanRel((string) $k), [null, ''], true), ARRAY_FILTER_USE_BOTH)
            : [];
    }

    public static function blocklistFile(): string
    {
        return storage_path('app/security-blocklist.json');
    }

    // ------------------------------------------------------------------

    private static function key(string $rel, string $name): string
    {
        return $rel === '' ? $name : "$rel/$name";
    }

    private function saveBlocklist(array $list): void
    {
        ksort($list);
        @mkdir(dirname(self::blocklistFile()), 0755, true);
        file_put_contents(self::blocklistFile(), json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private static function validName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && strlen($name) <= 255
            && !preg_match('~[/\\\\\x00]~', $name);
    }

    private static function norm(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /** Why an item must stay, or null when it may be deleted. */
    private function keepReason(string $path, bool $topLevel, array $docroots): ?string
    {
        if ($topLevel && in_array(basename($path), self::KEEP, true)) {
            return 'Used by cPanel';
        }
        if (is_link($path)) {
            return null;                        // removing a link never touches its target
        }
        $real = self::norm((string) realpath($path));
        if ($real === '') {
            return null;
        }
        $site = self::norm(base_path());
        if (str_starts_with($site . '/', $real . '/')) {
            return 'Holds this website';
        }
        if (str_starts_with($real . '/', $site . '/')) {
            return 'Part of this website';
        }
        foreach ($docroots as $domain => $docroot) {
            if (str_starts_with($docroot . '/', $real . '/')) {
                return "Website of $domain";
            }
        }
        return null;
    }

    /** domain => document root, from cPanel's settings when PHP may read them. */
    private function domainRoots(): array
    {
        $user = basename(self::accountRoot());
        $out = [];
        foreach (@glob("/var/cpanel/userdata/$user/*") ?: [] as $file) {
            if (str_contains(basename($file), '.') && !preg_match('~\.(?:cache|json|yaml|db|stor)$|_SSL$~', $file)) {
                $text = (string) @file_get_contents($file, false, null, 0, 20000);
                if (preg_match('~^documentroot:\s*(\S+)~m', $text, $m)) {
                    $out[basename($file)] = self::norm((string) (realpath($m[1]) ?: $m[1]));
                }
            }
        }
        return $out;
    }

    /** A hint that a folder may still be used by another site or app. */
    private function appWarning(string $dir): ?string
    {
        $checks = [
            'wp-config.php'  => 'WordPress site',
            'wp-includes'    => 'WordPress files',
            'filedir'        => 'Moodle data folder',
            'config.php'     => 'Has config.php (an app?)',
            'artisan'        => 'Laravel app',
            'index.php'      => 'Has index.php (a website?)',
            'index.html'     => 'Has index.html (a website?)',
        ];
        foreach ($checks as $file => $label) {
            if (file_exists("$dir/$file")) {
                return $label;
            }
        }
        return null;
    }

    /** [file count, bytes], stopping after COUNT_LIMIT files. */
    private function measure(string $dir): array
    {
        $files = 0;
        $bytes = 0;
        $stack = [$dir];
        while ($stack && $files < self::COUNT_LIMIT) {
            $d = array_pop($stack);
            foreach (@scandir($d) ?: [] as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $p = "$d/$e";
                if (!is_link($p) && is_dir($p)) {
                    $stack[] = $p;
                } else {
                    $files++;
                    $bytes += (int) @filesize($p);
                }
            }
        }
        return [$files >= self::COUNT_LIMIT ? self::COUNT_LIMIT . '+' : $files, $bytes];
    }

    /** Delete a file, link or folder tree without following links. */
    private function remove(string $path, array &$failed): void
    {
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path)) {
                @chmod(dirname($path), 0755);
                if (!@unlink($path)) {
                    $failed[] = $path;
                }
            }
            return;
        }
        @chmod($path, 0755);
        foreach (@scandir($path) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                $this->remove("$path/$e", $failed);
            }
        }
        if (!@rmdir($path)) {
            $failed[] = $path;
        }
    }
}
