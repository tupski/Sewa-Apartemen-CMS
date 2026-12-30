<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InstalledLockGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Insiden v1.2.1: pull update menghapus storage/installed.lock di
 * instalasi lama (file itu dulu ter-track git), lalu situs sehat
 * ter-redirect ke /install. Guard harus membuat ulang lock dari bukti
 * database, tanpa mengunci fresh install yang sedang berjalan.
 */
class InstalledLockGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $storagePath = sys_get_temp_dir().'/lock-guard-test-storage-'.uniqid();
        mkdir($storagePath.'/app', 0755, true);
        $this->app->useStoragePath($storagePath);
    }

    private function seedInstalledEvidence(): void
    {
        DB::table('settings')->insert([
            'key' => 'site_name',
            'value' => 'Situs Uji',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        User::factory()->create();
    }

    public function test_lock_dibuat_ulang_bila_database_membuktikan_terinstall(): void
    {
        $this->seedInstalledEvidence();
        $this->assertFileDoesNotExist(storage_path('installed.lock'));

        $this->assertTrue(app(InstalledLockGuard::class)->ensureLock());

        $this->assertFileExists(storage_path('installed.lock'));
        $lock = json_decode(file_get_contents(storage_path('installed.lock')), true);
        $this->assertTrue($lock['locked']);
        $this->assertSame(config('artivo.version'), $lock['version']);
        $this->assertNotEmpty($lock['installed_at']);
    }

    public function test_fresh_install_belum_terinstall_tidak_dibuatkan_lock(): void
    {
        // Tabel inti ada (migrasi jalan) tapi masih kosong: belum terinstall.
        $this->assertFalse(app(InstalledLockGuard::class)->ensureLock());
        $this->assertFileDoesNotExist(storage_path('installed.lock'));
    }

    public function test_installer_sedang_berjalan_tidak_ikut_terkunci(): void
    {
        // Langkah database installer sudah migrasi + seed (bukti terisi),
        // tapi state file masih ada: proses belum selesai, jangan kunci.
        $this->seedInstalledEvidence();
        file_put_contents(storage_path('app/install_state.json'), json_encode([
            'highest_step' => 3,
            'data' => [],
        ]));

        $this->assertFalse(app(InstalledLockGuard::class)->ensureLock());
        $this->assertFileDoesNotExist(storage_path('installed.lock'));
    }

    public function test_endpoint_installer_tetap_403_sesudah_lock_dibuat_ulang(): void
    {
        $this->seedInstalledEvidence();

        // Lock hilang (kehapus pull), lalu penyerang mencoba endpoint
        // installer langsung: guard membuat ulang lock dan menolak.
        $this->post('/install/admin', [
            'name' => 'Penyusup',
            'email' => 'penyusup@example.test',
            'password' => 'password-penyusup-123',
            'password_confirmation' => 'password-penyusup-123',
        ])->assertForbidden();

        $this->assertFileExists(storage_path('installed.lock'));
        $this->assertDatabaseMissing('users', ['email' => 'penyusup@example.test']);
        $this->assertGuest();
    }

    public function test_pesan_error_version_control_tidak_menempel_body_html(): void
    {
        $blade = file_get_contents(resource_path('views/admin/settings/partials/_git.blade.php'));

        $this->assertStringNotContainsString('snippet', $blade);
        $this->assertStringContainsString('server tidak mengembalikan data yang diharapkan', $blade);
    }
}
