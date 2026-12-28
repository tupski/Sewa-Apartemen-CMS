<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression tests for the two production errors reported 2026-12-28:
 *
 *  1. FontAwesome webfonts blocked by CORS — all.min.css was loaded from
 *     cdn.jsdelivr.net, whose font files carry no Access-Control-Allow-Origin
 *     for the site origin, so every fa-* icon rendered empty. FontAwesome is
 *     now self-hosted through the Vite bundle.
 *  2. settings/version_control returned 500 — PR #9 accidentally removed the
 *     admin.settings.post-update-status route that PR #8 added, and
 *     _git.blade.php calls route() for it while rendering, so the whole page
 *     threw RouteNotFoundException.
 */
class ProductionErrorFixTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');

        $this->admin = User::factory()->create();
        $role = Role::updateOrCreate(
            ['slug' => 'super-admin'],
            ['name' => 'Super Admin']
        );
        $this->admin->roles()->syncWithoutDetaching([
            $role->id => ['model_type' => User::class],
        ]);
    }

    public function test_post_update_status_route_is_registered(): void
    {
        $this->assertTrue(
            Route::has('admin.settings.post-update-status'),
            'admin.settings.post-update-status route is missing; _git.blade.php '
            .'calls route() for it while rendering and the version_control '
            .'page 500s without it.'
        );
    }

    public function test_version_control_page_renders_for_admin(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.settings.index', ['group' => 'version_control']))
            ->assertOk()
            ->assertSee('post-update-status', false);
    }

    public function test_layouts_do_not_load_fontawesome_from_a_cdn(): void
    {
        foreach (['admin', 'frontend', 'app', 'guest'] as $layout) {
            $blade = file_get_contents(resource_path("views/layouts/{$layout}.blade.php"));

            $this->assertStringNotContainsString(
                'fontawesome-free@',
                $blade,
                "layouts/{$layout}.blade.php still references the FontAwesome CDN; "
                .'its webfonts are CORS-blocked on production origins.'
            );
            $this->assertDoesNotMatchRegularExpression(
                '#https?://[^"\']*fontawesome[^"\']*\.css#i',
                $blade,
                "layouts/{$layout}.blade.php loads FontAwesome CSS from a remote origin."
            );
        }
    }

    public function test_fontawesome_is_bundled_through_vite(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString(
            '@import "@fortawesome/fontawesome-free/css/all.min.css"',
            $css,
            'resources/css/app.css must import the self-hosted FontAwesome CSS '
            .'so Vite emits the webfonts into public/build.'
        );

        $package = json_decode(file_get_contents(base_path('package.json')), true);
        $this->assertArrayHasKey(
            '@fortawesome/fontawesome-free',
            $package['dependencies'] ?? [],
            '@fortawesome/fontawesome-free must be an npm dependency so the '
            .'self-hosted bundle can be rebuilt on the server.'
        );
    }
}
