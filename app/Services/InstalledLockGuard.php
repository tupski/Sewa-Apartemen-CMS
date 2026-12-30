<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pengaman installed.lock yang terhapus oleh git pull.
 *
 * Insiden v1.2.1: storage/installed.lock dihapus dari repo agar fresh clone
 * bisa install, tetapi di instalasi lama file itu masih ter-track git,
 * sehingga pull update ikut menghapusnya di server. CheckInstalled lalu
 * menganggap situs belum terinstall dan me-redirect semua request ke
 * /install, men-down-kan situs yang sebenarnya sehat.
 *
 * Guard ini membuktikan instalasi sudah selesai dari database (bukan dari
 * lock semata) dan membuat ulang lock-nya. Bukti yang dipakai sengaja
 * ketat agar fresh install yang sedang berjalan tidak ikut terkunci:
 *
 * - tidak ada state file installer (install_state.json ada selama proses
 *   installer berjalan, dihapus saat finish), dan
 * - database terkonfigurasi, dan
 * - tabel inti settings + users ada dan sama-sama terisi.
 *
 * Query database hanya berjalan saat lock hilang; sesudah lock dibuat
 * ulang, request berikutnya cukup file_exists seperti sebelumnya.
 */
class InstalledLockGuard
{
    public function lockPath(): string
    {
        return storage_path('installed.lock');
    }

    public function lockExists(): bool
    {
        return file_exists($this->lockPath());
    }

    /**
     * True bila database membuktikan instalasi sudah selesai, terlepas
     * dari ada/tidaknya lock file.
     */
    public function evidenceOfCompletedInstall(): bool
    {
        // Installer sedang berjalan: jangan kunci di tengah jalan, walau
        // migrasi + seed langkah database sudah mengisi tabel inti.
        if (file_exists(storage_path('app/install_state.json'))) {
            return false;
        }

        try {
            $connection = config('database.default');
            $database = config("database.connections.{$connection}.database");

            if (! is_string($database) || trim($database) === '') {
                return false;
            }

            // SQLite: file database harus benar-benar ada (bukan :memory:
            // di luar testing, yang tidak membuktikan instalasi apa pun).
            if ($connection === 'sqlite' && $database !== ':memory:' && ! file_exists($database)) {
                return false;
            }

            if (! Schema::hasTable('settings') || ! Schema::hasTable('users')) {
                return false;
            }

            return DB::table('settings')->exists()
                && DB::table('users')->exists();
        } catch (\Throwable) {
            // Database belum terkonfigurasi / belum bisa dihubungi:
            // perlakukan sebagai belum terinstall, jangan 500.
            return false;
        }
    }

    /**
     * Buat ulang lock bila hilang padahal instalasi terbukti selesai.
     * Mengembalikan true bila lock ada sesudah pemanggilan ini.
     */
    public function ensureLock(): bool
    {
        if ($this->lockExists()) {
            return true;
        }

        if (! $this->evidenceOfCompletedInstall()) {
            return false;
        }

        $written = @file_put_contents($this->lockPath(), json_encode([
            'installed_at' => now()->toIso8601String(),
            'version' => config('artivo.version'),
            'locked' => true,
            'restored' => true,
        ]));

        return $written !== false && $this->lockExists();
    }
}
