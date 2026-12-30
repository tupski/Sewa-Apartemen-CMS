<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\PostUpdateActionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature tests for the post-update action system on the admin Git dashboard.
 *
 * Three areas are covered:
 *  1. Detection: PostUpdateActionService::detect() maps changed-file lists to
 *     the correct action keys (service-layer only, no HTTP, no process exec).
 *  2. Allowlist enforcement: the POST endpoint rejects unknown action keys (422).
 *  3. Authorization: guests and non-admin users cannot reach the endpoint.
 *
 * NOTE: Actual command execution (composer/npm/migrate/artisan) is NOT performed.
 * The test asserts on the allowlist mapping and HTTP authz only. The command-
 * runner path is covered by the PostUpdateActionService unit above (it can be
 * swapped out via the IoC container in integration tests).
 */
class GitPostUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $plain;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');

        $this->plain = User::factory()->create();

        $this->admin = User::factory()->create();
        $role = Role::updateOrCreate(
            ['slug' => 'super-admin'],
            ['name' => 'Super Admin']
        );
        $this->admin->roles()->syncWithoutDetaching([
            $role->id => ['model_type' => User::class],
        ]);
    }

    // =========================================================================
    // 1. Detection — service-layer, no HTTP
    // =========================================================================

    public function test_composer_json_change_requires_composer_action(): void
    {
        $svc = new PostUpdateActionService;

        $this->assertContains('composer', $svc->detect(['composer.json']));
        $this->assertContains('composer', $svc->detect(['composer.lock']));
    }

    public function test_lockfile_change_requires_assets_ci_not_plain_assets(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['package-lock.json']);
        $this->assertContains('assets_ci', $actions);
        $this->assertNotContains('assets', $actions);
    }

    public function test_js_resource_change_without_lockfile_requires_plain_assets(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['resources/js/app.js']);
        $this->assertContains('assets', $actions);
        $this->assertNotContains('assets_ci', $actions);
    }

    public function test_css_resource_change_requires_plain_assets(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['resources/css/app.css']);
        $this->assertContains('assets', $actions);
    }

    public function test_vite_config_change_requires_plain_assets(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['vite.config.js']);
        $this->assertContains('assets', $actions);
    }

    public function test_tailwind_config_change_requires_plain_assets(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['tailwind.config.js']);
        $this->assertContains('assets', $actions);
    }

    public function test_migration_file_requires_migrate_action(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['database/migrations/2026_09_01_000000_add_foo.php']);
        $this->assertContains('migrate', $actions);
    }

    public function test_config_file_requires_caches_action(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['config/app.php']);
        $this->assertContains('caches', $actions);
    }

    public function test_routes_file_requires_caches_action(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['routes/web.php']);
        $this->assertContains('caches', $actions);
    }

    public function test_env_example_change_requires_caches_action(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect(['.env.example']);
        $this->assertContains('caches', $actions);
    }

    public function test_unrelated_file_requires_no_actions(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect([
            'README.md',
            'resources/views/properties/show.blade.php',
            'app/Models/Property.php',
        ]);
        $this->assertEmpty($actions);
    }

    public function test_empty_file_list_requires_no_actions(): void
    {
        $svc = new PostUpdateActionService;

        $this->assertEmpty($svc->detect([]));
    }

    public function test_mixed_changes_returns_all_required_actions(): void
    {
        $svc = new PostUpdateActionService;

        $actions = $svc->detect([
            'composer.json',
            'package-lock.json',
            'database/migrations/2026_09_02_000000_add_bar.php',
            'config/mail.php',
            'resources/views/welcome.blade.php', // irrelevant
        ]);

        $this->assertContains('composer', $actions);
        $this->assertContains('assets_ci', $actions);
        $this->assertContains('migrate', $actions);
        $this->assertContains('caches', $actions);
    }

    public function test_detect_returns_keys_in_canonical_order(): void
    {
        $svc = new PostUpdateActionService;

        // All triggers present — order must be canonical: composer, assets_ci, migrate, caches.
        $actions = $svc->detect([
            'config/app.php',
            'database/migrations/2026_09_03_000000_add_baz.php',
            'package-lock.json',
            'composer.lock',
        ]);

        $this->assertSame(['composer', 'assets_ci', 'migrate', 'caches'], $actions);
    }

    // =========================================================================
    // 2. Allowlist enforcement — unknown key → 422
    // =========================================================================

    public function test_unknown_action_key_is_rejected_with_422(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.settings.post-update', ['action' => 'drop_tables']))
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);
    }

    public function test_unknown_key_shell_injection_attempt_is_rejected(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.settings.post-update', ['action' => 'composer; rm -rf /']))
            ->assertStatus(422);
    }

    // =========================================================================
    // 3. Authorization — guests and non-admin users are blocked
    // =========================================================================

    public function test_guest_cannot_reach_post_update_endpoint(): void
    {
        // Unauthenticated web requests redirect to /login (302).
        // postJson sends Accept: application/json which makes Laravel return 401
        // only when the route guard returns a JSON-aware redirect, but the admin
        // group uses the 'auth' middleware whose unauthenticated handler may still
        // return 302 depending on the request type. Accept both.
        $response = $this->post(
            route('admin.settings.post-update', ['action' => 'caches']),
            [],
            ['Accept' => 'text/html']
        );
        $this->assertContains($response->getStatusCode(), [302, 401],
            'Guest must be redirected (302) or unauthorised (401).');
    }

    public function test_non_admin_user_is_forbidden_from_post_update_endpoint(): void
    {
        $this->actingAs($this->plain)
            ->postJson(route('admin.settings.post-update', ['action' => 'caches']))
            ->assertForbidden();
    }

    public function test_admin_user_can_reach_post_update_endpoint_for_valid_key(): void
    {
        // The endpoint only STARTS a detached background job (202) — it must
        // never run npm/composer synchronously inside the web request, where
        // the nginx/PHP-FPM timeout killed it with an empty output panel.
        $mock = $this->mock(PostUpdateActionService::class);
        $mock->shouldReceive('start')
            ->once()
            ->with('caches')
            ->andReturn(['conflict' => false, 'status' => ['started_at' => 123]]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.settings.post-update', ['action' => 'caches']))
            ->assertStatus(202)
            ->assertJsonFragment(['success' => true, 'state' => 'running', 'action' => 'caches']);
    }

    public function test_second_action_while_one_is_running_gets_409(): void
    {
        $mock = $this->mock(PostUpdateActionService::class);
        $mock->shouldReceive('start')
            ->once()
            ->with('assets')
            ->andReturn(['conflict' => true, 'status' => ['action' => 'composer', 'state' => 'running']]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.settings.post-update', ['action' => 'assets']))
            ->assertStatus(409)
            ->assertJsonFragment(['success' => false, 'state' => 'running', 'action' => 'composer']);
    }

    // =========================================================================
    // 4. Failure transparency — real output + manual fallback reach the admin
    // =========================================================================

    public function test_failed_start_returns_real_output_and_manual_instructions(): void
    {
        $mock = $this->mock(PostUpdateActionService::class);
        $mock->shouldReceive('start')
            ->once()
            ->with('composer')
            ->andThrow(new \RuntimeException("$ composer install\nYour requirements could not be resolved"));
        $mock->shouldReceive('manualInstructions')
            ->once()
            ->with('composer')
            ->andReturn("cd /var/www\ncomposer install");

        $this->actingAs($this->admin)
            ->postJson(route('admin.settings.post-update', ['action' => 'composer']))
            ->assertStatus(500)
            ->assertJsonFragment(['success' => false])
            ->assertJsonPath('output', fn ($v) => str_contains($v, 'could not be resolved'))
            ->assertJsonPath('manual_instructions', fn ($v) => str_contains($v, 'composer install'));
    }

    public function test_manual_instructions_list_the_allowlisted_commands(): void
    {
        $svc = new PostUpdateActionService;
        $text = $svc->manualInstructions('caches');

        $this->assertStringContainsString('artisan optimize:clear', $text);
        $this->assertStringContainsString('artisan config:cache', $text);
    }

    public function test_find_binary_falls_back_to_bare_name_when_missing(): void
    {
        $this->assertSame(
            'definitely-not-a-real-binary-xyz',
            PostUpdateActionService::findBinary('definitely-not-a-real-binary-xyz')
        );
    }

    // =========================================================================
    // 5. Async job status endpoint + detached-job bookkeeping
    // =========================================================================

    public function test_status_endpoint_reports_idle_when_no_job_ran(): void
    {
        $mock = $this->mock(PostUpdateActionService::class);
        $mock->shouldReceive('status')->once()->andReturn(null);

        $this->actingAs($this->admin)
            ->getJson(route('admin.settings.post-update-status'))
            ->assertOk()
            ->assertJsonFragment(['success' => true, 'state' => 'idle']);
    }

    public function test_status_endpoint_reports_running_log(): void
    {
        $mock = $this->mock(PostUpdateActionService::class);
        $mock->shouldReceive('status')->once()->andReturn([
            'action' => 'assets', 'state' => 'running', 'log' => "$ npm install\nadded 125 packages",
            'error' => null, 'started_at' => 123, 'finished_at' => null,
        ]);

        $this->actingAs($this->admin)
            ->getJson(route('admin.settings.post-update-status'))
            ->assertOk()
            ->assertJsonFragment(['state' => 'running', 'action' => 'assets'])
            ->assertJsonPath('output', fn ($v) => str_contains($v, 'added 125 packages'));
    }

    public function test_status_endpoint_failed_job_has_output_and_manual_instructions(): void
    {
        $mock = $this->mock(PostUpdateActionService::class);
        $mock->shouldReceive('status')->once()->andReturn([
            'action' => 'assets', 'state' => 'failed', 'log' => '',
            'error' => 'Binary node tidak ditemukan', 'started_at' => 123, 'finished_at' => 456,
        ]);
        $mock->shouldReceive('manualInstructions')
            ->once()
            ->with('assets')
            ->andReturn("cd /var/www\nnpm install\nnpm run build");

        $this->actingAs($this->admin)
            ->getJson(route('admin.settings.post-update-status'))
            ->assertOk()
            ->assertJsonFragment(['success' => false, 'state' => 'failed'])
            // Output must never be empty on failure (the original bug).
            ->assertJsonPath('output', fn ($v) => $v !== '' && str_contains($v, 'node'))
            ->assertJsonPath('manual_instructions', fn ($v) => str_contains($v, 'npm run build'));
    }

    public function test_guest_cannot_reach_status_endpoint(): void
    {
        $response = $this->get(route('admin.settings.post-update-status'), ['Accept' => 'text/html']);
        $this->assertContains($response->getStatusCode(), [302, 401]);
    }

    public function test_start_is_anti_double_and_status_round_trips(): void
    {
        $dir = sys_get_temp_dir().'/post-update-test-'.bin2hex(random_bytes(4));
        $spawned = [];
        $svc = new PostUpdateActionService($dir, function (string $key, string $token) use (&$spawned) {
            $spawned[] = [$key, $token];

            return 4242;
        });

        try {
            $first = $svc->start('caches');
            $this->assertFalse($first['conflict']);
            $this->assertSame('running', $first['status']['state']);
            $this->assertSame(4242, $first['status']['pid']);

            // Double-click / concurrent action: no second spawn.
            $second = $svc->start('assets');
            $this->assertTrue($second['conflict']);
            $this->assertSame('caches', $second['status']['action']);
            $this->assertCount(1, $spawned);

            $status = $svc->status();
            $this->assertSame('running', $status['state']);
            $this->assertSame('caches', $status['action']);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function test_stale_running_job_is_marked_failed_and_unblocks(): void
    {
        $dir = sys_get_temp_dir().'/post-update-test-'.bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        file_put_contents($dir.'/status.json', json_encode([
            'token' => 'abc', 'action' => 'assets', 'state' => 'running', 'pid' => 1,
            'started_at' => time() - 3600, 'heartbeat_at' => time() - 3600,
            'finished_at' => null, 'exit_code' => null, 'error' => null,
        ]));
        file_put_contents($dir.'/job.log', "$ npm install\n");

        $svc = new PostUpdateActionService($dir, fn () => 4242);

        try {
            $status = $svc->status();
            $this->assertSame('failed', $status['state']);
            $this->assertNotEmpty($status['error']);

            // And a fresh action may start again.
            $this->assertFalse($svc->start('caches')['conflict']);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function test_spawn_failure_is_reported_not_silent(): void
    {
        $dir = sys_get_temp_dir().'/post-update-test-'.bin2hex(random_bytes(4));
        $svc = new PostUpdateActionService($dir, function () {
            throw new \RuntimeException('exec dinonaktifkan');
        });

        try {
            $svc->start('caches');
            $this->fail('start() must throw when the detached spawn fails');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('exec dinonaktifkan', $e->getMessage());
            $this->assertSame('failed', $svc->status()['state']);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function test_detached_runner_ignores_wrong_token(): void
    {
        $dir = sys_get_temp_dir().'/post-update-test-'.bin2hex(random_bytes(4));
        $svc = new PostUpdateActionService($dir, fn () => 4242);

        try {
            $svc->start('caches');
            $this->assertSame(1, $svc->executeDetached('caches', 'token-yang-salah'));
            $this->assertSame('running', $svc->status()['state']);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function test_dashboard_polls_status_and_handles_non_json_timeout(): void
    {
        // Regression pin for the empty-output bug: the Blade must poll the
        // status endpoint and turn non-JSON/timeout responses into a clear
        // message instead of an empty panel.
        $blade = file_get_contents(resource_path('views/admin/settings/partials/_git.blade.php'));

        $this->assertStringContainsString('post-update-status', $blade);
        $this->assertStringContainsString('pollPostUpdate', $blade);
        $this->assertStringContainsString('Server timeout', $blade);
        $this->assertStringContainsString('server tidak mengembalikan data yang diharapkan', $blade);
        // Insiden v1.2.1: potongan body HTML/CSS tidak boleh ditempel ke pesan error.
        $this->assertStringNotContainsString('snippet', $blade);
    }
}
