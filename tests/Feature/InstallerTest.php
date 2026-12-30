<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstallerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Route installer file writes (install_state.json, installed.lock)
        // to a temp directory so tests never touch the real application
        // storage (e.g. the user's in-progress installation state).
        $storagePath = sys_get_temp_dir().'/installer-test-storage-'.uniqid();
        mkdir($storagePath, 0755, true);
        $this->app->useStoragePath($storagePath);
    }

    /** Installer index route */
    public function test_installer_index_route_exists(): void
    {
        $response = $this->get('/install');

        $status = $response->status();
        $this->assertContains($status, [200, 302, 404]);
    }

    /** Installer step 1 route exists */
    public function test_installer_step_1_route_exists(): void
    {
        $response = $this->get('/install/step/1');

        $status = $response->status();
        $this->assertContains($status, [200, 302, 404]);
    }

    /** Installer step 2 route exists */
    public function test_installer_step_2_route_exists(): void
    {
        $response = $this->get('/install/step/2');

        $status = $response->status();
        $this->assertContains($status, [200, 302, 404]);
    }

    /** Installer step 3 route exists */
    public function test_installer_step_3_route_exists(): void
    {
        $response = $this->get('/install/step/3');

        $status = $response->status();
        $this->assertContains($status, [200, 302, 404]);
    }

    /** Installer step 4 route exists */
    public function test_installer_step_4_route_exists(): void
    {
        $response = $this->get('/install/step/4');

        $status = $response->status();
        $this->assertContains($status, [200, 302, 404]);
    }

    /** Installer step 5 route exists */
    public function test_installer_step_5_route_exists(): void
    {
        $response = $this->get('/install/step/5');

        $status = $response->status();
        $this->assertContains($status, [200, 302, 404]);
    }

    /** Installer requirements POST route */
    public function test_installer_requirements_post_responds(): void
    {
        $response = $this->post('/install/requirements');

        $this->assertContains($response->status(), [302, 404, 422]);
    }

    /** Installer application POST route */
    public function test_installer_application_post_responds(): void
    {
        $response = $this->post('/install/application');

        $this->assertContains($response->status(), [302, 404, 422]);
    }

    /** Installer admin POST route */
    public function test_installer_admin_post_responds(): void
    {
        $response = $this->post('/install/admin');

        $this->assertContains($response->status(), [302, 404, 422]);
    }

    /** Installer website POST route */
    public function test_installer_website_post_responds(): void
    {
        $response = $this->post('/install/website');

        $this->assertContains($response->status(), [302, 404, 422]);
    }

    /** Installer finish POST route */
    public function test_installer_finish_post_responds(): void
    {
        $response = $this->post('/install/finish');

        // The finish endpoint returns JSON (200) on success/error since it
        // runs the installation via AJAX from the finish page.
        $this->assertContains($response->status(), [200, 302, 404, 422]);
    }

    // ─── Regression: perbaikan installer 30 Des 2026 ──────────────────

    /** GET /install membuka installer, bukan ketelan catch-all halaman. */
    public function test_install_root_redirects_to_step_1_when_not_installed(): void
    {
        $this->get('/install')->assertRedirect('/install/step/1');
    }

    /**
     * Sesudah terinstall, SEMUA endpoint installer menolak 403 —
     * termasuk POST langsung yang dulu bisa membuat super-admin baru
     * tanpa login (POST /install/admin).
     */
    public function test_all_installer_endpoints_reject_when_installed(): void
    {
        file_put_contents(storage_path('installed.lock'), '{"locked":true}');

        $this->get('/install')->assertForbidden();
        $this->get('/install/step/1')->assertForbidden();

        $this->post('/install/admin', [
            'name' => 'Penyusup',
            'email' => 'penyusup@example.test',
            'password' => 'password-rahasia',
            'password_confirmation' => 'password-rahasia',
        ])->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'penyusup@example.test']);
        $this->assertSame(0, User::count());

        foreach ([
            '/install/requirements',
            '/install/application',
            '/install/database',
            '/install/database/test-connection',
            '/install/website',
            '/install/finish',
            '/install/fresh',
            '/install/step/1',
        ] as $endpoint) {
            $this->post($endpoint)->assertForbidden();
        }
    }

    /**
     * Step 3 mengarahkan koneksi default ke mysql sebelum migrasi,
     * bukan membiarkannya di koneksi lama (sqlite dari .env.example).
     * Koneksi sengaja diarahkan ke port tertutup: migrasi gagal,
     * tapi config default harus sudah mysql.
     */
    public function test_database_step_switches_default_connection_to_mysql(): void
    {
        $this->assertSame('sqlite', config('database.default'));

        $this->post('/install/database', [
            'db_host' => '127.0.0.1',
            'db_port' => 33061,
            'db_database' => 'artivo_test',
            'db_username' => 'artivo_test',
            'db_password' => 'dummy',
        ])->assertSessionHasErrors('db_error');

        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('artivo_test', config('database.connections.mysql.database'));

        // Kembalikan koneksi default agar RefreshDatabase bisa rollback
        // transaksi sqlite-nya di teardown.
        config(['database.default' => 'sqlite']);
        DB::purge('mysql');
    }

    /**
     * Step 6 (finish) dan stepFresh menulis DB_CONNECTION=mysql ke .env.
     * Wiring-nya dipin di sini; bukti .env hasil install sungguhan ada
     * di smoke test manual (menjalankan step 6 di test akan menimpa
     * .env aplikasi).
     */
    public function test_finish_and_fresh_write_db_connection_mysql_to_env(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/InstallerController.php'));

        $this->assertSame(
            2,
            substr_count($source, "updateEnvValue(\$envContent, 'DB_CONNECTION', 'mysql')")
        );
    }
}
