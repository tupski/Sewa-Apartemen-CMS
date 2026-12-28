<?php

namespace App\Services;

use App\Console\Commands\CheckForGitUpdates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Ringkasan status sistem untuk kartu di dashboard admin.
 *
 * Semua baca murah: status git dari cache scheduler (tanpa fetch), captcha
 * dari settings, cache dari config/file bootstrap, storage dari disk lokal.
 */
class SystemStatusService
{
    /**
     * @return array<string,mixed>
     */
    public function summary(): array
    {
        $git = Cache::get(CheckForGitUpdates::CACHE_KEY);
        $git = is_array($git) ? $git : null;
        $behind = (int) ($git['commits_behind'] ?? 0);
        $updateAvailable = ($git['available'] ?? false) === true && $behind > 0;

        $provider = CaptchaService::provider();
        $captchaEnabled = CaptchaService::enabled();
        $captchaMisconfigured = CaptchaService::isProviderSelected() && ! $captchaEnabled;

        $diskTotal = @disk_total_space(base_path());
        $diskFree = @disk_free_space(base_path());
        $diskUsedPercent = ($diskTotal && $diskFree !== false && $diskTotal > 0)
            ? (int) round(($diskTotal - $diskFree) / $diskTotal * 100)
            : null;

        $lastBackupAt = $this->lastBackupAt();

        $items = [
            [
                'key' => 'version',
                'label' => 'Versi CMS',
                'value' => 'v'.config('artivo.version', '-'),
                'detail' => $updateAvailable
                    ? $behind.' commit tertinggal dari remote'
                    : ($git === null ? 'Status update belum pernah dicek' : 'Sudah versi terbaru'),
                'status' => $updateAvailable ? 'warning' : ($git === null ? 'warning' : 'ok'),
                'url' => route('admin.settings.index', ['group' => 'version_control']),
            ],
            [
                'key' => 'captcha',
                'label' => 'Captcha',
                'value' => $captchaEnabled ? 'Aktif ('.$provider.')' : 'Mati',
                'detail' => $captchaMisconfigured
                    ? 'Provider '.$provider.' dipilih tapi key belum lengkap, captcha tidak dipaksakan'
                    : ($captchaEnabled ? 'Form publik terlindungi' : 'Form publik tanpa captcha'),
                'status' => $captchaMisconfigured ? 'warning' : 'ok',
                'url' => route('admin.settings.index', ['group' => 'captcha']),
            ],
            [
                'key' => 'cache',
                'label' => 'Cache',
                'value' => ucfirst((string) config('cache.default', '-')),
                'detail' => 'Config cache: '.(file_exists(base_path('bootstrap/cache/config.php')) ? 'aktif' : 'mati')
                    .' · Route cache: '.(file_exists(base_path('bootstrap/cache/routes-v7.php')) || glob(base_path('bootstrap/cache/routes*.php')) ? 'aktif' : 'mati'),
                'status' => 'ok',
                'url' => null,
            ],
            [
                'key' => 'storage',
                'label' => 'Storage server',
                'value' => $diskUsedPercent === null ? '-' : $diskUsedPercent.'% terpakai',
                'detail' => ($diskTotal && $diskFree !== false)
                    ? $this->formatBytes((float) $diskFree).' bebas dari '.$this->formatBytes((float) $diskTotal)
                    : 'Tidak bisa dibaca',
                'status' => ($diskUsedPercent !== null && $diskUsedPercent >= 90) ? 'warning' : 'ok',
                'url' => null,
            ],
            [
                'key' => 'backup',
                'label' => 'Backup terakhir',
                'value' => $lastBackupAt ? $lastBackupAt->diffForHumans() : 'Belum ada catatan',
                'detail' => $lastBackupAt
                    ? $lastBackupAt->format('d M Y H:i')
                    : 'Backup manual dari menu Backup & Restore tidak tercatat di server',
                'status' => $lastBackupAt ? 'ok' : 'warning',
                'url' => route('admin.backup.index'),
            ],
        ];

        return [
            'items' => $items,
            'needs_attention' => collect($items)->contains(fn (array $item) => $item['status'] === 'warning'),
            'git_checked_at' => $git['checked_at'] ?? null,
        ];
    }

    private function lastBackupAt(): ?Carbon
    {
        $dir = storage_path('app/private');
        if (! is_dir($dir)) {
            return null;
        }

        $latest = null;
        foreach (glob($dir.'/rollback-backup-*.sql') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && ($latest === null || $mtime > $latest)) {
                $latest = $mtime;
            }
        }

        return $latest === null ? null : Carbon::createFromTimestamp($latest);
    }

    private function formatBytes(float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return number_format($bytes, $i === 0 ? 0 : 1, ',', '.').' '.$units[$i];
    }
}
