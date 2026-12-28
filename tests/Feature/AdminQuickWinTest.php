<?php

namespace Tests\Feature;

use App\Console\Commands\CheckForGitUpdates;
use App\Models\Booking;
use App\Models\Page;
use App\Models\Post;
use App\Models\Property;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\SeoCompletenessService;
use App\Services\SettingsService;
use App\Services\SystemStatusService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminQuickWinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SettingSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    protected function createAdminUser(): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $role = Role::updateOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin']);
        DB::table('model_has_roles')->updateOrInsert(
            ['role_id' => $role->id, 'model_type' => User::class, 'model_id' => $user->id],
            ['model_type' => User::class]
        );

        return $user;
    }

    public function test_global_search_requires_admin(): void
    {
        // Session auth: tamu diarahkan ke login, bukan diberi hasil.
        $this->getJson(route('admin.global-search', ['q' => 'sky']))
            ->assertRedirect(route('login'));

        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user)
            ->getJson(route('admin.global-search', ['q' => 'sky']))
            ->assertForbidden();
    }

    public function test_global_search_returns_limited_results_across_types(): void
    {
        $admin = $this->createAdminUser();
        Property::factory()->count(7)->create(['name' => 'Skyhouse Unit']);
        Post::factory()->create(['title' => 'Skyhouse Guide']);
        Page::create(['title' => 'Skyhouse Page', 'slug' => 'skyhouse-page', 'status' => 'published']);
        Booking::factory()->create(['customer_name' => 'Skyhouse Guest', 'code' => 'SKY-001']);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.global-search', ['q' => 'skyhouse']))
            ->assertOk();

        $results = collect($response->json('results'));
        $this->assertSame(5, $results->where('type', 'Properti')->count());
        $this->assertTrue($results->contains('type', 'Post'));
        $this->assertTrue($results->contains('type', 'Halaman'));
        $this->assertTrue($results->contains('type', 'Booking'));
        $this->assertLessThanOrEqual(25, $results->count());
    }

    public function test_global_search_short_query_and_menu_match(): void
    {
        $admin = $this->createAdminUser();

        $this->actingAs($admin)
            ->getJson(route('admin.global-search', ['q' => 's']))
            ->assertOk()
            ->assertJson(['results' => []]);

        $results = $this->actingAs($admin)
            ->getJson(route('admin.global-search', ['q' => 'version']))
            ->assertOk()
            ->json('results');

        $this->assertTrue(collect($results)->contains(
            fn (array $r) => $r['type'] === 'Menu' && $r['label'] === 'Version Control'
        ));
    }

    public function test_system_status_reports_version_update_and_captcha(): void
    {
        Cache::put(CheckForGitUpdates::CACHE_KEY, [
            'available' => true,
            'commits_behind' => 3,
            'checked_at' => now()->toIso8601String(),
        ]);
        Setting::updateOrCreate(['key' => 'captcha_provider'], ['value' => 'turnstile', 'type' => 'string', 'group' => 'captcha']);
        Setting::updateOrCreate(['key' => 'captcha_site_key'], ['value' => '', 'type' => 'string', 'group' => 'captcha']);
        Setting::updateOrCreate(['key' => 'captcha_secret_key'], ['value' => '', 'type' => 'string', 'group' => 'captcha']);
        SettingsService::clearCache();

        $summary = app(SystemStatusService::class)->summary();
        $items = collect($summary['items'])->keyBy('key');

        $this->assertSame('v'.config('artivo.version'), $items['version']['value']);
        $this->assertStringContainsString('3 commit tertinggal', $items['version']['detail']);
        $this->assertSame('warning', $items['version']['status']);
        $this->assertSame('Mati', $items['captcha']['value']);
        $this->assertStringContainsString('turnstile', $items['captcha']['detail']);
        $this->assertTrue($summary['needs_attention']);
    }

    public function test_dashboard_shows_system_status_and_search(): void
    {
        $admin = $this->createAdminUser();

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('systemStatus')
            ->assertSee('Status Sistem')
            ->assertSee('Pencarian global', false)
            ->assertSee('data-confirm', false);
    }

    public function test_seo_completeness_for_post_and_property(): void
    {
        $service = app(SeoCompletenessService::class);

        $post = Post::factory()->create([
            'slug' => 'artikel-lengkap',
            'featured_image' => 'posts/cover.jpg',
            'content' => '<p>Lihat <a href="/blog/artikel-lain">artikel lain</a>.</p>',
        ]);
        $post->seo()->create([
            'meta_title' => 'Judul SEO',
            'meta_description' => 'Deskripsi SEO',
        ]);
        $post->load('seo');

        $result = $service->forPost($post);
        $this->assertSame(5, $result['score']);
        $this->assertSame(100, $result['percent']);
        $this->assertSame([], $result['missing']);

        $property = Property::factory()->create([
            'slug' => 'skyhouse-bsd',
            'featured_image_id' => null,
            'description' => 'Deskripsi tanpa tautan.',
        ]);
        $property->load('seo');

        $result = $service->forProperty($property);
        $this->assertContains('Meta title', $result['missing']);
        $this->assertContains('Meta description', $result['missing']);
        $this->assertContains('Gambar utama', $result['missing']);
        $this->assertContains('Internal link', $result['missing']);
        $this->assertNotContains('Slug', $result['missing']);
    }

    public function test_seo_badge_shows_in_post_and_property_lists(): void
    {
        $admin = $this->createAdminUser();
        Post::factory()->create(['title' => 'Post Tanpa SEO']);
        Property::factory()->create(['name' => 'Properti Tanpa SEO']);

        $this->actingAs($admin)->get(route('admin.posts.index'))
            ->assertOk()
            ->assertSee('SEO 1/5')
            ->assertSee('Kurang: Meta title');

        $this->actingAs($admin)->get(route('admin.properties.index'))
            ->assertOk()
            ->assertSee('SEO')
            ->assertSee('Kurang: Meta title');
    }
}
