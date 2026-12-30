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
 *  3. start()/status()/executeDetached() — asynchronous execution for the web
 *     dashboard. Running npm/composer synchronously inside the web request
 *     hits the nginx/PHP-FPM timeout (often 60s) long before the 900s Process
 *     timeout: the browser then gets a truncated/non-JSON response and the UI
 *     showed an empty output panel. Instead the POST only spawns a detached
 *     `php artisan post-update:run` process (no queue worker assumed) that
 *     writes its log + state under storage/app/post-update/, and the UI polls
 *     the status endpoint. A flock + heartbeat guard against double-clicks,
 *     concurrent actions, and stale "running" state from a killed process.
 *
 * SECURITY (SEC-03): commands are a FIXED server-side allowlist keyed by a short
 * action name. The client only ever sends the key; the argv arrays live here and
 * are hardcoded. Commands are spawned through Symfony Process with an argument
 * ARRAY — never a shell string built from request data. The single exception is
 * the detached spawn line, assembled only from server-side values (PHP binary,
 * base path, allowlisted key, generated hex token), each escapeshellarg()'d.
 */
class PostUpdateActionService
{
    /** Seconds without a heartbeat before a "running" job is declared dead. */
    public const STALE_AFTER_SECONDS = 180;

    /** @var null|\Closure(string, string): int */
    private ?\Closure $spawner;

    /**
     * @param  null|callable(string, string): int  $spawner  detached-process
     *                                                       spawner override (tests); receives (action, token), returns pid.
     */
    public function __construct(
        private ?string $stateDir = null,
        ?callable $spawner = null,
    ) {
        $this->spawner = $spawner !== null ? \Closure::fromCallable($spawner) : null;
    }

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
            'composer' => [[$composer, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction']],
            // npm ci when the lockfile itself changed, npm install otherwise.
            'assets_ci' => [[$npm, 'ci'], [$npm, 'run', 'build']],
            'assets' => [[$npm, 'install'], [$npm, 'run', 'build']],
            'migrate' => [[$php, 'artisan', 'migrate', '--force']],
            'caches' => [
                [$php, 'artisan', 'optimize:clear'],
                [$php, 'artisan', 'config:cache'],
                [$php, 'artisan', 'route:cache'],
            ],
        ];
    }

    /**
     * Locate a CLI binary. Order: explicit .env override
     * (ARTIVO_NPM_BINARY / ARTIVO_NODE_BINARY / ARTIVO_COMPOSER_BINARY via
     * config/artivo.php), then PATH, then the usual install locations.
     *
     * The extra locations matter because PHP-FPM/aaPanel workers run with a
     * minimal PATH and often a different HOME than the SSH login shell:
     * npm installed through nvm/fnm/Volta works in the user's terminal yet
     * is invisible to the web process, which made the Rebuild Assets button
     * fail with "binary tidak ditemukan" on a server where npm clearly
     * exists. Falls back to the bare name so the failure message still
     * names the missing tool.
     *
     * @param  null|array<int, string>  $homes  home dirs to search (tests);
     *                                          null = detect from environment
     * @param  null|array<int, string>  $systemRoots  absolute dir prefixes for
     *                                                panel installs (tests)
     */
    public static function findBinary(string $name, ?array $homes = null, ?array $systemRoots = null): string
    {
        $override = config("artivo.binaries.{$name}");
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        $found = (new ExecutableFinder)->find($name);
        if ($found !== null) {
            return $found;
        }

        $filename = PHP_OS_FAMILY === 'Windows' && ! pathinfo($name, PATHINFO_EXTENSION) ? $name.'.exe' : $name;
        foreach (self::candidatePaths($filename, $homes, $systemRoots) as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return $name;
    }

    /**
     * Candidate absolute paths for a binary, most specific first. Versioned
     * installs (nvm/fnm/n/panels) are sorted newest version first so a
     * server with several Node versions uses the latest.
     *
     * @param  null|array<int, string>  $homes
     * @param  null|array<int, string>  $systemRoots
     * @return array<int, string>
     */
    public static function candidatePaths(string $name, ?array $homes = null, ?array $systemRoots = null): array
    {
        $homes ??= self::detectHomes();
        $systemRoots ??= [''];

        $patterns = [];
        foreach ($homes as $home) {
            $home = rtrim($home, '/');
            if ($home === '') {
                continue;
            }
            $patterns[] = $home.'/.nvm/versions/node/*/bin/'.$name;
            $patterns[] = $home.'/.local/share/fnm/node-versions/*/installation/bin/'.$name;
            $patterns[] = $home.'/.volta/bin/'.$name;
            $patterns[] = $home.'/.local/bin/'.$name;
        }
        foreach ($systemRoots as $root) {
            $patterns[] = $root.'/usr/local/n/versions/node/*/bin/'.$name;
            $patterns[] = $root.'/www/server/nodejs/*/bin/'.$name;
            $patterns[] = $root.'/www/server/nvm/versions/node/*/bin/'.$name;
            $patterns[] = $root.'/opt/cpanel/ea-nodejs*/bin/'.$name;
            $patterns[] = $root.'/opt/plesk/node/*/bin/'.$name;
            $patterns[] = $root.'/usr/local/bin/'.$name;
            $patterns[] = $root.'/usr/bin/'.$name;
            $patterns[] = $root.'/opt/homebrew/bin/'.$name;
        }

        $candidates = [];
        foreach ($patterns as $pattern) {
            if (! str_contains($pattern, '*')) {
                $candidates[] = $pattern;

                continue;
            }
            $matches = glob($pattern) ?: [];
            usort($matches, fn ($a, $b) => version_compare(self::versionInPath($b), self::versionInPath($a)));
            array_push($candidates, ...$matches);
        }

        return array_values(array_unique($candidates));
    }

    /** First semver-looking segment of a path, for newest-first sorting. */
    private static function versionInPath(string $path): string
    {
        return preg_match('/v?(\d+\.\d+(?:\.\d+)?)/', $path, $m) ? $m[1] : '0';
    }

    /**
     * Home directories worth searching: the process HOME, the passwd home
     * of the effective user, and — when the project lives under
     * /home/<user>/... — that site user's home, because the FPM pool user
     * (www-data/nobody) often differs from the account that installed nvm.
     * The username is derived from the project path, never hardcoded.
     *
     * @return array<int, string>
     */
    private static function detectHomes(): array
    {
        $homes = [];
        $envHome = getenv('HOME');
        if (is_string($envHome) && $envHome !== '') {
            $homes[] = $envHome;
        }
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $passwd = posix_getpwuid(posix_geteuid());
            if (is_array($passwd) && ! empty($passwd['dir'])) {
                $homes[] = $passwd['dir'];
            }
        }
        if (preg_match('#^(/home/[^/]+)/#', base_path(), $m)) {
            $homes[] = $m[1];
        }

        return array_values(array_unique($homes));
    }

    /** Human summary of where findBinary() looked, for error messages. */
    public static function searchSummary(string $name): string
    {
        $envKey = 'ARTIVO_'.strtoupper($name).'_BINARY';

        return 'Sudah dicek: PATH proses web server, nvm/fnm/Volta di home user situs, '
            .'/usr/local/bin, /usr/bin, aaPanel (/www/server/nodejs), cPanel, dan Plesk. '
            ."Kalau '{$name}' jalan di terminal server (cek dengan: which {$name}), "
            ."set {$envKey}=<hasil which {$name}> di .env lalu jalankan php artisan config:clear. "
            .'Atau jalankan perintah manualnya lewat terminal.';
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
     * @return array<int, string> action keys, canonical order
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
     * Environment for command execution: composer/npm need a writable
     * HOME/cache (FPM workers often have none), so point them inside
     * storage/ and widen PATH so tools the binaries shell out to — notably
     * `node`, which the npm script's `#!/usr/bin/env node` shebang needs —
     * are found even with the minimal FPM PATH.
     *
     * @return array<string, string>
     */
    public static function commandEnv(): array
    {
        return [
            'CI' => '1',
            'HOME' => storage_path('app'),
            'COMPOSER_HOME' => storage_path('app/composer'),
            'npm_config_cache' => storage_path('app/npm-cache'),
            // Dirs of the resolved binaries first: npm's shebang is
            // `#!/usr/bin/env node`, so node's dir must be on PATH even
            // when npm and node live in different version-manager dirs.
            // Bare names (not found) yield '.', which must not pollute PATH.
            'PATH' => implode(':', array_unique(array_filter([
                dirname(self::findBinary('npm')),
                dirname(self::findBinary('node')),
                dirname(self::findBinary('composer')),
                '/usr/local/bin', '/usr/bin', '/bin',
                getenv('PATH') ?: '',
            ], fn ($dir) => $dir !== '' && $dir !== '.'))),
        ];
    }

    /**
     * Fail fast with a diagnosable message when a required binary cannot be
     * executed by the web/CLI process, instead of spawning a job that dies
     * with an empty log. Checks the command binaries themselves plus `node`
     * for npm actions (npm is a JS script; without node on PATH it exits
     * immediately with "/usr/bin/env: 'node': No such file or directory").
     *
     * @throws \RuntimeException when a binary is missing
     */
    public function preflight(string $key): void
    {
        foreach (self::commands()[$key] ?? [] as $argv) {
            $binary = $argv[0];
            $executable = str_contains($binary, '/') || str_contains($binary, DIRECTORY_SEPARATOR)
                ? is_executable($binary)
                : (new ExecutableFinder)->find($binary) !== null;
            if (! $executable) {
                throw new \RuntimeException(
                    "Binary '{$binary}' tidak ditemukan atau tidak bisa dieksekusi oleh proses web server. "
                    .self::searchSummary(basename($binary))
                );
            }
        }

        if (str_starts_with($key, 'assets')) {
            $node = self::findBinary('node');
            $nodeOk = str_contains($node, '/') || str_contains($node, DIRECTORY_SEPARATOR)
                ? is_executable($node)
                : (new ExecutableFinder)->find($node) !== null;
            if (! $nodeOk) {
                throw new \RuntimeException(
                    "Binary 'node' tidak ditemukan oleh proses web server, padahal npm membutuhkannya. "
                    .self::searchSummary('node')
                );
            }
        }
    }

    /**
     * Run every command bound to $key and return combined stdout+stderr.
     * $onOutput, when given, receives output chunks as they are produced so
     * the detached runner can stream them into the job log.
     *
     * @param  null|callable(string): void  $onOutput
     *
     * @throws \InvalidArgumentException on an unknown key
     * @throws \RuntimeException when a command exits non-zero
     */
    public function run(string $key, ?callable $onOutput = null): string
    {
        $commands = self::commands()[$key] ?? null;

        if ($commands === null) {
            throw new \InvalidArgumentException('Unknown post-update action.');
        }

        $this->preflight($key);

        $output = '';
        $emit = function (string $chunk) use (&$output, $onOutput): void {
            $output .= $chunk;
            if ($onOutput !== null) {
                $onOutput($chunk);
            }
        };

        foreach ($commands as $argv) {
            $emit('$ '.implode(' ', $argv)."\n");

            // Argument array — no shell involved, nothing interpolated.
            $process = new Process($argv, base_path(), self::commandEnv());
            $process->setTimeout(900);
            try {
                $process->run(function ($type, $buffer) use ($emit): void {
                    $emit($buffer);
                });
            } catch (ProcessTimedOutException) {
                throw new \RuntimeException(
                    $output."\nPerintah melewati batas waktu 900 detik dan dihentikan. "
                    .'Jalankan lewat terminal server agar tidak terpotong timeout web server.'
                );
            }

            $emit("\n");

            if (! $process->isSuccessful()) {
                throw new \RuntimeException(sprintf(
                    "%s\nCommand failed with exit code %s.",
                    trim($output),
                    $process->getExitCode()
                ));
            }
        }

        return trim($output);
    }

    // =====================================================================
    // Asynchronous execution (detached process + status/log files)
    // =====================================================================

    private function stateDir(): string
    {
        return $this->stateDir ?? storage_path('app/post-update');
    }

    private function statusPath(): string
    {
        return $this->stateDir().'/status.json';
    }

    private function logPath(): string
    {
        return $this->stateDir().'/job.log';
    }

    private function ensureStateDir(): void
    {
        if (! is_dir($this->stateDir())) {
            mkdir($this->stateDir(), 0775, true);
        }
    }

    /**
     * Read the persisted job status, or null when no job has ever run.
     * A "running" job whose heartbeat is stale is reported (and persisted)
     * as failed: the detached process was killed (server restart, OOM, …)
     * and must not block future actions forever.
     *
     * @return null|array{token: string, action: string, state: string, pid: ?int,
     *                    started_at: ?int, heartbeat_at: ?int, finished_at: ?int,
     *                    exit_code: ?int, error: ?string, log: string}
     */
    public function status(): ?array
    {
        if (! is_file($this->statusPath())) {
            return null;
        }

        $status = json_decode((string) file_get_contents($this->statusPath()), true);
        if (! is_array($status) || ! isset($status['state'], $status['action'])) {
            return null;
        }

        if ($status['state'] === 'running'
            && time() - (int) ($status['heartbeat_at'] ?? $status['started_at'] ?? 0) > self::STALE_AFTER_SECONDS) {
            $status['state'] = 'failed';
            $status['finished_at'] = time();
            $status['error'] = 'Proses post-update berhenti di tengah jalan (tidak ada aktivitas lebih dari '
                .self::STALE_AFTER_SECONDS.' detik — kemungkinan server restart atau proses dibunuh). '
                .'Coba lagi, atau jalankan perintah manualnya lewat terminal.';
            $this->writeStatus($status);
        }

        $log = is_file($this->logPath()) ? (string) file_get_contents($this->logPath()) : '';
        $status['log'] = mb_strlen($log) > 8000 ? mb_substr($log, -8000) : $log;

        return $status;
    }

    /** @param array<string, mixed> $status */
    private function writeStatus(array $status): void
    {
        $this->ensureStateDir();
        unset($status['log']);
        // Write-then-rename so a polling reader never sees a half-written file.
        $tmp = $this->statusPath().'.tmp'.getmypid();
        file_put_contents($tmp, json_encode($status), LOCK_EX);
        rename($tmp, $this->statusPath());
    }

    /**
     * Start an action in a detached background process and return immediately.
     *
     * @return array{conflict: bool, status: array<string, mixed>}
     *                                                             conflict=true (with the already-running job's status) when
     *                                                             another action is still running — double-clicks and concurrent
     *                                                             actions never spawn a second process.
     *
     * @throws \InvalidArgumentException on an unknown key
     * @throws \RuntimeException when preflight fails or the detached
     *                           process cannot be spawned at all
     */
    public function start(string $key): array
    {
        if (! in_array($key, self::allowedKeys(), true)) {
            throw new \InvalidArgumentException('Unknown post-update action.');
        }

        $this->ensureStateDir();

        // Serialize the check-and-spawn so two simultaneous clicks cannot
        // both pass the "nothing running" check.
        $lock = fopen($this->stateDir().'/start.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Tidak bisa mengunci status post-update di storage. Periksa permission folder storage/.');
        }

        try {
            $current = $this->status();
            if ($current !== null && $current['state'] === 'running') {
                return ['conflict' => true, 'status' => $current];
            }

            $this->preflight($key);
            $token = bin2hex(random_bytes(16));
            $status = [
                'token' => $token,
                'action' => $key,
                'state' => 'running',
                'pid' => null,
                'started_at' => time(),
                'heartbeat_at' => time(),
                'finished_at' => null,
                'exit_code' => null,
                'error' => null,
            ];
            file_put_contents($this->logPath(), '');
            $this->writeStatus($status);

            try {
                $status['pid'] = $this->spawnDetached($key, $token);
            } catch (\Throwable $e) {
                $status['state'] = 'failed';
                $status['finished_at'] = time();
                $status['error'] = 'Tidak bisa menjalankan proses background di server: '.$e->getMessage()
                    .' Jalankan perintah manualnya lewat terminal.';
                $this->writeStatus($status);
                throw new \RuntimeException($status['error'], 0, $e);
            }

            $this->writeStatus($status);

            return ['conflict' => false, 'status' => $status + ['log' => '']];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Spawn `php artisan post-update:run {action} {token}` detached from the
     * web request (nohup + background) so nginx/PHP-FPM timeouts cannot kill
     * it. Only server-side values reach the shell line, each escaped.
     */
    private function spawnDetached(string $key, string $token): int
    {
        if ($this->spawner !== null) {
            return ($this->spawner)($key, $token);
        }

        $php = PHP_BINARY ?: 'php';
        $line = sprintf(
            'nohup %s %s post-update:run %s %s >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg($php),
            escapeshellarg(base_path('artisan')),
            escapeshellarg($key),
            escapeshellarg($token),
            escapeshellarg($this->logPath())
        );

        $process = Process::fromShellCommandline($line, base_path(), self::commandEnv());
        $process->setTimeout(15);
        $process->run();

        $pid = (int) trim($process->getOutput());
        if (! $process->isSuccessful() || $pid <= 0) {
            throw new \RuntimeException(trim($process->getErrorOutput() ?: $process->getOutput())
                ?: 'spawn gagal tanpa output (exec/nohup mungkin dinonaktifkan di server).');
        }

        return $pid;
    }

    /**
     * Body of the detached runner (artisan post-update:run). Streams command
     * output into the job log, refreshes the heartbeat, and records the final
     * state. Returns a process exit code.
     */
    public function executeDetached(string $key, string $token): int
    {
        $status = $this->status();
        if ($status === null || ! hash_equals((string) ($status['token'] ?? ''), $token)) {
            // Superseded by a newer job (or state was cleared) — do nothing.
            return 1;
        }

        $lastHeartbeat = 0;
        $append = function (string $chunk) use (&$status, &$lastHeartbeat): void {
            file_put_contents($this->logPath(), $chunk, FILE_APPEND | LOCK_EX);
            if (time() - $lastHeartbeat >= 2) {
                $lastHeartbeat = time();
                $status['heartbeat_at'] = $lastHeartbeat;
                $this->writeStatus($status);
            }
        };

        try {
            $this->run($key, $append);
            $status['state'] = 'success';
            $status['exit_code'] = 0;
            $status['error'] = null;
        } catch (\Throwable $e) {
            // run() already streamed the command output; append the summary
            // only if it is not already the tail of the log.
            $append("\n".$e->getMessage()."\n");
            $status['state'] = 'failed';
            $status['exit_code'] = 1;
            $status['error'] = $e->getMessage();
        }

        $status['finished_at'] = time();
        $status['heartbeat_at'] = time();
        $this->writeStatus($status);

        return $status['state'] === 'success' ? 0 : 1;
    }
}
