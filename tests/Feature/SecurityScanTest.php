<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PublicHtmlCleanup;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The file scanner (admin > Security scan): real threats high, known false alarms quiet. */
class SecurityScanTest extends TestCase
{
    public function test_scan_flags_real_threats_and_not_normal_library_files()
    {
        $root = storage_path('framework/testing/scan-' . uniqid());
        $files = [
            // Real threats
            'thj/public/site/images/p2x.php.png' => '<?php @eval($_POST["x"]); ?>',
            'public_html/wp-admin.php' => '<?php move_uploaded_file($_FILES["f"]["tmp_name"], "x.php");',
            'shell/index.php' => '<?php $default_action = \'FilesMan\';',
            // Normal files that used to be flagged
            'elearning/lang/en/moodle.php' => '<?php $string[\'privatefilesmanage\'] = \'Manage private files\'; $x = "filesmanager";',
            'elearning/lib/htmlpurifier/Template.php.in' => '<?php // template',
            'repositories/site/app/Http/Controllers/SecurityScanController.php' => file_get_contents(app_path('Http/Controllers/SecurityScanController.php')),
            // A real WordPress keeps its wp-admin.php
            'blog/wp-login.php' => '<?php // WordPress',
            'blog/wp-includes/version.php' => '<?php $wp_version = "6.6";',
        ];
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname("$root/$path"));
            file_put_contents("$root/$path", $content);
        }

        $user = User::create([
            'username' => 'scan' . random_int(1000, 9999), 'user_fullname' => 'Scan Test', 'user_phone' => '0912345678',
            'user_email' => 'scan' . uniqid() . '@example.test', 'isAdmin' => '1', 'user_faculty' => '07',
            'password' => Hash::make('ScanPassword123'),
        ]);
        config(['app.security_scanner_key' => str_repeat('k', 32), 'app.security_scan_root' => $root]);

        try {
            $this->actingAs($user)->withSession(['security_scan_unlocked_at' => time()])
                ->post('/security_scan/scan', ['scope' => 'account', 'days' => 30])
                ->assertRedirect(route('security.index'));

            $found = [];
            foreach (session('security_scan_result')['findings'] as $f) {
                $found[substr($f['path'], strlen($root) + 1)][] = $f['severity'] . ': ' . $f['type'];
            }

            $this->assertContains('high: Double extension', $found['thj/public/site/images/p2x.php.png'] ?? []);
            $this->assertContains('high: WordPress name without WordPress', $found['public_html/wp-admin.php'] ?? []);
            $this->assertContains('high: Webshell / backdoor pattern', $found['shell/index.php'] ?? []);

            $this->assertArrayNotHasKey('elearning/lang/en/moodle.php', $found);
            $this->assertSame(['info: Template file'], $found['elearning/lib/htmlpurifier/Template.php.in'] ?? null);
            $this->assertSame(['info: Copy of this scanner'], $found['repositories/site/app/Http/Controllers/SecurityScanController.php'] ?? null);
            $this->assertArrayNotHasKey('blog/wp-login.php', $found);
        } finally {
            File::deleteDirectory($root);
            User::whereKey($user->id)->delete();
        }
    }

    public function test_cleanup_deletes_public_html_items_for_good_and_again_when_they_return()
    {
        // Outside the website: files inside it can never be deleted here.
        $root = sys_get_temp_dir() . '/fu-cleanup-' . uniqid();
        $pub = "$root/public_html";
        foreach (['wp-admin.php' => '<?php // fake', 'x/a/b.php' => '<?php', '.well-known/acme' => 'ok', 'keep.txt' => 'keep'] as $path => $content) {
            File::ensureDirectoryExists(dirname("$pub/$path"));
            file_put_contents("$pub/$path", $content);
        }
        file_put_contents("$root/outside.txt", 'must stay');

        $listFile = PublicHtmlCleanup::blocklistFile();
        $savedList = is_file($listFile) ? file_get_contents($listFile) : null;
        @unlink($listFile);

        $user = User::create([
            'username' => 'clean' . random_int(1000, 9999), 'user_fullname' => 'Cleanup Test', 'user_phone' => '0912345678',
            'user_email' => 'clean' . uniqid() . '@example.test', 'isAdmin' => '1', 'user_faculty' => '07',
            'password' => Hash::make('CleanPassword123'),
        ]);
        config(['app.security_scanner_key' => str_repeat('k', 32), 'app.security_scan_root' => $root]);

        try {
            $as = fn () => $this->actingAs($user)->withSession(['security_scan_unlocked_at' => time()]);

            $as()->get('/security_scan')->assertOk()->assertSee('wp-admin.php')->assertSee('Used by cPanel');

            // Without typing DELETE nothing happens.
            $as()->post('/security_scan/cleanup', ['names' => ['wp-admin.php'], 'confirm' => 'yes'])->assertSessionHasErrors('confirm');
            $this->assertFileExists("$pub/wp-admin.php");

            $as()->post('/security_scan/cleanup', [
                'names' => ['wp-admin.php', 'x', '.well-known', '../outside.txt'], 'confirm' => 'DELETE', 'block' => '1',
            ])->assertRedirect(route('security.index') . '#cleanup');

            $this->assertFileDoesNotExist("$pub/wp-admin.php");
            $this->assertDirectoryDoesNotExist("$pub/x");
            $this->assertFileExists("$pub/.well-known/acme");
            $this->assertFileExists("$pub/keep.txt");
            $this->assertFileExists("$root/outside.txt");
            $this->assertSame(['wp-admin.php', 'x'], array_keys((new PublicHtmlCleanup)->blocklist()));

            // The attacker puts it back: the scheduled command deletes it again.
            file_put_contents("$pub/wp-admin.php", '<?php // back');
            $this->artisan('security:purge-blocked')->assertSuccessful();
            $this->assertFileDoesNotExist("$pub/wp-admin.php");
            $this->assertSame(1, (new PublicHtmlCleanup)->blocklist()['wp-admin.php']['returned']);

            $as()->post('/security_scan/unblock', ['name' => 'x']);
            $this->assertSame(['wp-admin.php'], array_keys((new PublicHtmlCleanup)->blocklist()));

            // Inside sub-folders: open one, delete a file and a folder in it.
            foreach (['sub/thj/images/p2x.php.png', 'sub/thj/images/ok.png', 'sub/thj/old/a.php', 'sub/thj/.htaccess'] as $path) {
                File::ensureDirectoryExists(dirname("$pub/$path"));
                file_put_contents("$pub/$path", 'x');
            }
            $as()->get('/security_scan?dir=sub/thj')->assertOk()->assertSee('dir=sub%2Fthj%2Fimages', false)->assertSee('.htaccess');
            $as()->get('/security_scan?dir=sub/thj/images')->assertOk()->assertSee('p2x.php.png');
            $as()->post('/security_scan/cleanup', [
                'dir' => 'sub/thj/images', 'names' => ['p2x.php.png'], 'confirm' => 'DELETE', 'block' => '1',
            ])->assertRedirect(route('security.index', ['dir' => 'sub/thj/images']) . '#cleanup');
            $this->assertFileDoesNotExist("$pub/sub/thj/images/p2x.php.png");
            $this->assertFileExists("$pub/sub/thj/images/ok.png");

            // .htaccess below the top level is not protected; deleting a folder removes all inside.
            $as()->post('/security_scan/cleanup', ['dir' => 'sub/thj', 'names' => ['old', '.htaccess'], 'confirm' => 'DELETE']);
            $this->assertDirectoryDoesNotExist("$pub/sub/thj/old");
            $this->assertFileDoesNotExist("$pub/sub/thj/.htaccess");

            file_put_contents("$pub/sub/thj/images/p2x.php.png", 'back');
            $this->artisan('security:purge-blocked')->assertSuccessful();
            $this->assertFileDoesNotExist("$pub/sub/thj/images/p2x.php.png");

            // Never outside public_html.
            foreach (['..', '../', 'sub/../..', 'sub/../../public_html/..'] as $bad) {
                $as()->post('/security_scan/cleanup', ['dir' => $bad, 'names' => ['outside.txt'], 'confirm' => 'DELETE']);
            }
            $this->assertFileExists("$root/outside.txt");
            $this->assertDirectoryExists("$pub/sub/thj/images");
        } finally {
            File::deleteDirectory($root);
            User::whereKey($user->id)->delete();
            $savedList === null ? @unlink($listFile) : file_put_contents($listFile, $savedList);
        }
    }
}
