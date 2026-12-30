<?php

namespace Tests\Feature;

use App\Services\PostUpdateActionService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Regression: Rebuild Assets failed on production with
 * "Binary 'npm' tidak ditemukan[path] bisa dieksekusi..." even though npm
 * worked in the server terminal — PHP-FPM's minimal PATH/HOME hid the
 * nvm-style install, and the output redactor mangled "ditemukan/tidak"
 * into "ditemukan[path]". Discovery must cover version managers and
 * hosting panels, honour an explicit .env override, and explain itself.
 */
class BinaryDiscoveryTest extends TestCase
{
    private string $tmp;

    private string|false $oldPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/artivo-binary-test-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp);
        // Hide the real PATH so discovery falls through to candidates.
        $this->oldPath = getenv('PATH');
        putenv('PATH='.$this->tmp.'/empty-bin');
        $_SERVER['PATH'] = $this->tmp.'/empty-bin';
        config(['artivo.binaries' => ['npm' => null, 'node' => null, 'composer' => null]]);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.($this->oldPath ?: ''));
        $_SERVER['PATH'] = $this->oldPath ?: '';
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function dummyBinary(string $relative): string
    {
        $path = $this->tmp.'/'.$relative;
        File::ensureDirectoryExists(dirname($path));
        if (PHP_OS_FAMILY === 'Windows') {
            $path .= '.exe';
            copy(PHP_BINARY, $path);

            return $path;
        }
        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0755);

        return $path;
    }

    public function test_nvm_install_in_site_home_is_found_newest_version_first(): void
    {
        $home = $this->tmp.'/home/siteuser';
        $this->dummyBinary('home/siteuser/.nvm/versions/node/v18.19.0/bin/npm');
        $newest = $this->dummyBinary('home/siteuser/.nvm/versions/node/v22.11.0/bin/npm');

        $this->assertSame($newest, PostUpdateActionService::findBinary('npm', [$home], [$this->tmp.'/root']));
    }

    public function test_fnm_and_volta_installs_are_found(): void
    {
        $home = $this->tmp.'/home/siteuser';
        $fnm = $this->dummyBinary('home/siteuser/.local/share/fnm/node-versions/v20.18.0/installation/bin/node');
        $volta = $this->dummyBinary('home/siteuser/.volta/bin/npm');

        $this->assertSame($fnm, PostUpdateActionService::findBinary('node', [$home], [$this->tmp.'/root']));
        $this->assertSame($volta, PostUpdateActionService::findBinary('npm', [$home], [$this->tmp.'/root']));
    }

    public function test_panel_installs_are_found(): void
    {
        $root = $this->tmp.'/root';
        $aapanel = $this->dummyBinary('root/www/server/nodejs/v20.11.0/bin/npm');
        $this->assertSame($aapanel, PostUpdateActionService::findBinary('npm', [], [$root]));

        File::delete($aapanel);
        $cpanel = $this->dummyBinary('root/opt/cpanel/ea-nodejs20/bin/npm');
        $this->assertSame($cpanel, PostUpdateActionService::findBinary('npm', [], [$root]));

        File::delete($cpanel);
        $plesk = $this->dummyBinary('root/opt/plesk/node/20/bin/npm');
        $this->assertSame($plesk, PostUpdateActionService::findBinary('npm', [], [$root]));
    }

    public function test_env_override_wins_over_discovery(): void
    {
        $home = $this->tmp.'/home/siteuser';
        $this->dummyBinary('home/siteuser/.nvm/versions/node/v22.11.0/bin/npm');
        $override = $this->dummyBinary('custom/bin/npm');
        config(['artivo.binaries.npm' => $override]);

        $this->assertSame($override, PostUpdateActionService::findBinary('npm', [$home], [$this->tmp.'/root']));
    }

    public function test_missing_binary_falls_back_to_bare_name_with_helpful_summary(): void
    {
        $this->assertSame('npm', PostUpdateActionService::findBinary('npm', [$this->tmp.'/home/nobody'], [$this->tmp.'/root']));

        $summary = PostUpdateActionService::searchSummary('npm');
        $this->assertStringContainsString('nvm/fnm/Volta', $summary);
        $this->assertStringContainsString('which npm', $summary);
        $this->assertStringContainsString('ARTIVO_NPM_BINARY', $summary);
        $this->assertStringContainsString('config:clear', $summary);
    }

    public function test_preflight_error_is_not_mangled_by_output_redactor(): void
    {
        config(['artivo.binaries.npm' => $this->tmp.'/does-not-exist/npm']);
        try {
            (new PostUpdateActionService)->preflight('assets_ci');
            $this->fail('preflight should throw for a missing npm');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        $this->assertStringContainsString('tidak ditemukan atau tidak bisa dieksekusi', $message);
        $this->assertStringContainsString('ARTIVO_NPM_BINARY', $message);
        $this->assertStringNotContainsString('[path]', $message);
    }

    public function test_small_unlabeled_check_button_stays_removed(): void
    {
        // PR #10 removed the small check button ("hapus tombol ini
        // ganggu"); the labeled Check for Updates remains. Pin both.
        $blade = file_get_contents(resource_path('views/admin/settings/partials/_git.blade.php'));
        $this->assertStringNotContainsString('triggerCheck', $blade);
        $this->assertStringContainsString('Check for Updates', $blade);
    }
}
