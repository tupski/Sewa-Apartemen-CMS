<?php

namespace App\Services;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * PostUpdateActionService
 *
 * Two jobs for the admin Version Control (Git) dashboard:
 *
 *  1. detect() — map a list of changed file paths (from `git diff --name-only`)
 *     to the set of post-update action keys that are actually required. When
 *     nothing relevant changed it returns an empty array, so the UI can hide
 *     every action button.
 *
 *  2. run() — execute the command(s) bound to an action key.
 *
 * SECURITY (SEC-03): commands are a FIXED server-side allowlist keyed by a short
 * action name. The client only ever sends the key; the argv arrays live here and
 * are hardcoded. Every command is spawned through Symfony Process with an
 * argument ARRAY — never a shell string — so no request data can reach a shell.
 */
class PostUpdateActionService
{
    /** Canonical display/run order of action keys. */
    private const ORDER = ['composer', 'assets_ci', 'assets', 'migrate', 'caches'];

    /** Files whose change requires an asset rebuild. */
    private const ASSET_FILES = [
        'package.json',
        'package-lock.json',
        'tailwind.config.js',
        'vite.config.js',
        'postcss.config.js',
    ];

    /**
     * Hardcoded allowlist: action key => list of argv arrays, run in order.
     *
     * @return array<string, array<int, array<int, string>>>
     */
    public static function commands(): array
    {
        $php = PHP_BINARY ?: 'php';
        // Resolve to absolute paths: PHP-FPM workers frequently run with a
        // minimal PATH that lacks composer/npm even when they work in an SSH
        // login shell, which made these buttons fail with a bare
        // "command not found" that was previously swallowed.
        $composer = self::findBinary('composer');
        $npm = self::findBinary('npm');

        return [
            'composer'  => [[$composer, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction']],
            // npm ci when the lockfile itself changed, npm install otherwise.
            'assets_ci' => [[$npm, 'ci'], [$npm, 'run', 'build']],
            'assets'    => [[$npm, 'install'], [$npm, 'run', 'build']],
            'migrate'   => [[$php, 'artisan', 'migrate', '--force']],
            'caches'    => [
                [$php, 'artisan', 'optimize:clear'],
                [$php, 'artisan', 'config:cache'],
                [$php, 'artisan', 'route:cache'],
            ],
        ];
    }

    /**
     * Locate a CLI binary: PATH first, then the usual install locations on
     * aaPanel / shared hosting where the FPM PATH is minimal. Falls back to
     * the bare name so the failure message still names the missing tool.
     */
    public static function findBinary(string $name): string
    {
        $found = (new ExecutableFinder())->find($name);
        if ($found !== null) {
            return $found;
        }

        $candidates = [
            '/usr/local/bin/'.$name,
            '/usr/bin/'.$name,
            '/opt/homebrew/bin/'.$name,
        ];
        // aaPanel installs Node under /www/server/nodejs/<version>/bin.
        foreach (glob('/www/server/nodejs/*/bin/'.$name) ?: [] as $path) {
            $candidates[] = $path;
        }
        foreach ($candidates as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return $name;
    }

    /**
     * Copy-paste terminal commands for running an action manually — shown
     * when the web process cannot execute it (missing binary, exec disabled,
     * web-server timeout), instead of a button that always fails.
     */
    public function manualInstructions(string $key): string
    {
        $lines = ['cd '.base_path()];
        foreach (self::commands()[$key] ?? [] as $argv) {
            $lines[] = implode(' ', $argv);
        }

        return implode("\n", $lines);
    }

    /** @return array<int, string> */
    public static function allowedKeys(): array
    {
        return array_keys(self::commands());
    }

    /**
     * Derive the required post-update action keys from a changed-file list.
     *
     * @param  array<int, string>  $files  paths relative to the repo root
     * @return array<int, string>          action keys, canonical order
     */
    public function detect(array $files): array
    {
        $needed = [];
        $assets = false;
        $lockChanged = false;

        foreach ($files as $file) {
            $path = ltrim(str_replace('\\', '/', trim((string) $file)), '/');
            if ($path === '') {
                continue;
            }

            if ($path === 'composer.json' || $path === 'composer.lock') {
                $needed['composer'] = true;
            }

            if ($path === 'package-lock.json') {
                $lockChanged = true;
            }

            if (in_array($path, self::ASSET_FILES, true)
                || str_starts_with($path, 'resources/js/')
                || str_starts_with($path, 'resources/css/')) {
                $assets = true;
            }

            if (str_starts_with($path, 'database/migrations/')) {
                $needed['migrate'] = true;
            }

            if (str_starts_with($path, 'config/')
                || str_starts_with($path, 'routes/')
                || $path === '.env.example') {
                $needed['caches'] = true;
            }
        }

        if ($assets) {
            $needed[$lockChanged ? 'assets_ci' : 'assets'] = true;
        }

        return array_values(array_filter(self::ORDER, fn ($key) => isset($needed[$key])));
    }

    /**
     * Run every command bound to $key and return combined stdout+stderr.
     *
     * @throws \InvalidArgumentException on an unknown key
     * @throws \RuntimeException         when a command exits non-zero
     */
    public function run(string $key): string
    {
        $commands = self::commands()[$key] ?? null;

        if ($commands === null) {
            throw new \InvalidArgumentException('Unknown post-update action.');
        }

        $output = '';

        // composer/npm need a writable HOME/cache; FPM workers often have
        // none. Point them inside storage/ and widen PATH so tools the
        // binaries shell out to (node, git, unzip) are also found.
        $env = [
            'CI' => '1',
            'HOME' => storage_path('app'),
            'COMPOSER_HOME' => storage_path('app/composer'),
            'npm_config_cache' => storage_path('app/npm-cache'),
            'PATH' => implode(':', array_filter([
                dirname(self::findBinary('npm')),
                dirname(self::findBinary('composer')),
                '/usr/local/bin', '/usr/bin', '/bin',
                getenv('PATH') ?: '',
            ])),
        ];

        foreach ($commands as $argv) {
            if (! str_contains($argv[0], '/') && (new ExecutableFinder())->find($argv[0]) === null) {
                throw new \RuntimeException(
                    "Binary '{$argv[0]}' tidak ditemukan di PATH proses web server. "
                    .'Install dulu di server, atau jalankan perintah manualnya lewat terminal.'
                );
            }

            // Argument array — no shell involved, nothing interpolated.
            $process = new Process($argv, base_path(), $env);
            $process->setTimeout(900);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                throw new \RuntimeException(
                    '$ '.implode(' ', $argv)."\nPerintah melewati batas waktu 900 detik dan dihentikan. "
                    .'Jalankan lewat terminal server agar tidak terpotong timeout web server.'
                );
            }

            $output .= '$ ' . implode(' ', $argv) . "\n"
                . trim($process->getOutput() . "\n" . $process->getErrorOutput()) . "\n\n";

            if (! $process->isSuccessful()) {
                throw new \RuntimeException(sprintf(
                    "%s\nCommand failed with exit code %s.",
                    $output,
                    $process->getExitCode()
                ));
            }
        }

        return trim($output);
    }
}
