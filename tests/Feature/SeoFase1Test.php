<?php

namespace Tests\Feature;

use App\Jobs\PingIndexNowJob;
use App\Models\Media;
use App\Models\Post;
use App\Models\Property;
use App\Models\PropertyPhoto;
use App\Services\IndexNowService;
use App\Services\SchemaService;
use App\Services\SeoService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * SEO Fase 1 (27 Dec 2026): dynamic /llms.txt, explicit AI-crawler robots
 * rules, VacationRental schema, truthful sitemap lastmod + image sitemap,
 * snippet-friendly meta robots, and opt-in IndexNow pings.
 */
class SeoFase1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SettingsService::clearCache();
    }

    // ------------------------------------------------------------- llms.txt

    public function test_llms_txt_lists_published_content_and_brand_from_settings(): void
    {
        SettingsService::set('site_name', 'Lya Rooms Test');
        SettingsService::set('site_description', 'Sewa apartemen transit dan harian.');
        SettingsService::set('whatsapp_default', '081234567890');

        Property::factory()->create([
            'name' => 'Sky House Test',
            'slug' => 'sky-house-test',
            'city' => 'Tangerang Selatan',
            'province' => 'Banten',
            'status' => 'published',
        ]);
        Property::factory()->create([
            'name' => 'Draft Secret',
            'slug' => 'draft-secret',
            'status' => 'draft',
        ]);
        Post::factory()->published()->create([
            'title' => 'Panduan Transit',
            'slug' => 'panduan-transit',
        ]);
        Post::factory()->create([
            'title' => 'Draft Article',
            'slug' => 'draft-article',
            'status' => 'draft',
        ]);

        $response = $this->get('/llms.txt');

        $response->assertStatus(200);
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
        $content = $response->getContent();
        $this->assertStringStartsWith('# Lya Rooms Test', $content);
        $this->assertStringContainsString('> Sewa apartemen transit dan harian.', $content);
        $this->assertStringContainsString('Sky House Test', $content);
        $this->assertStringContainsString('Tangerang Selatan', $content);
        // Factory lowest rate is the 3-hour transit price.
        $this->assertStringContainsString('mulai Rp 150.000', $content);
        $this->assertStringContainsString('Panduan Transit', $content);
        $this->assertStringContainsString('https://wa.me/6281234567890', $content);
        // Drafts must never leak into the public index.
        $this->assertStringNotContainsString('Draft Secret', $content);
        $this->assertStringNotContainsString('draft-secret', $content);
        $this->assertStringNotContainsString('Draft Article', $content);
    }

    public function test_llms_txt_cache_is_invalidated_when_a_property_is_saved(): void
    {
        $this->get('/llms.txt')->assertStatus(200);

        Property::factory()->create([
            'name' => 'Baru Terbit',
            'slug' => 'baru-terbit',
            'status' => 'published',
        ]);

        $this->assertStringContainsString('Baru Terbit', $this->get('/llms.txt')->getContent());
    }

    // --------------------------------------------------------------- robots

    public function test_robots_allows_ai_search_bots_but_blocks_training_bots(): void
    {
        $content = $this->get('/robots.txt')->assertStatus(200)->getContent();

        foreach (['OAI-SearchBot', 'Claude-SearchBot', 'PerplexityBot'] as $bot) {
            $this->assertMatchesRegularExpression(
                '/User-agent: '.preg_quote($bot, '/')."\nAllow: \/\nDisallow: \/admin/",
                $content,
                "{$bot} group must allow / and repeat the private-area disallows"
            );
        }

        foreach (['GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot', 'Bytespider', 'meta-externalagent'] as $bot) {
            $this->assertStringContainsString("User-agent: {$bot}\nDisallow: /", $content);
        }

        // The generic group and sitemap line are unchanged.
        $this->assertStringContainsString("User-agent: *\nAllow: /", $content);
        $this->assertStringContainsString('Sitemap: '.url('/sitemap.xml'), $content);
    }

    public function test_robots_override_setting_still_wins(): void
    {
        SettingsService::set('robots_txt', "User-agent: *\nDisallow: /semua\n");

        $this->assertSame(
            "User-agent: *\nDisallow: /semua\n",
            $this->get('/robots.txt')->assertStatus(200)->getContent()
        );
    }

    // -------------------------------------------------------------- sitemap

    public function test_sitemap_uses_real_lastmod_images_and_no_changefreq_priority(): void
    {
        $property = Property::factory()->create([
            'name' => 'Foto Apartemen',
            'slug' => 'foto-apartemen',
            'status' => 'published',
        ]);
        $property->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();

        $media = Media::create([
            'disk' => 'public',
            'directory' => 'properties/foto',
            'filename' => 'living.jpg',
            'original_filename' => 'living.jpg',
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'size' => 1024,
            'type' => 'image',
        ]);
        PropertyPhoto::create([
            'property_id' => $property->id,
            'media_id' => $media->id,
            'category' => 'Living Room',
            'sort_order' => 1,
        ]);

        $xml = $this->get('/sitemap.xml')->assertStatus(200)->getContent();

        $this->assertStringContainsString('xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"', $xml);
        $this->assertStringContainsString('<image:loc>'.$media->url.'</image:loc>', $xml);
        $this->assertStringContainsString(
            '<lastmod>'.$property->fresh()->updated_at->toIso8601String().'</lastmod>',
            $xml
        );
        $this->assertStringNotContainsString('<changefreq>', $xml);
        $this->assertStringNotContainsString('<priority>', $xml);

        $dom = new \DOMDocument;
        $this->assertTrue($dom->loadXML($xml), 'Sitemap XML is not valid');
    }

    // --------------------------------------------------------- meta robots

    public function test_indexable_pages_allow_full_snippets_and_large_image_previews(): void
    {
        $meta = SeoService::metaTagsArray(['title' => 'Halaman', 'description' => 'Deskripsi']);

        $this->assertSame(
            'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
            $meta['robots']
        );
        $this->assertStringContainsString(
            'max-snippet:-1',
            SeoService::renderMetaTags(['title' => 'Halaman', 'description' => 'Deskripsi'])
        );
    }

    // ------------------------------------------------------ VacationRental

    public function test_vacation_rental_schema_when_required_data_exists(): void
    {
        $property = Property::factory()->create([
            'name' => 'Vacation Test',
            'slug' => 'vacation-test',
            'status' => 'published',
            'latitude' => -6.30123456,
            'longitude' => 106.65234567,
            'max_guests' => 3,
            'checkin_time' => '13:00',
            'checkout_time' => '12:00',
        ]);
        $media = Media::create([
            'disk' => 'public',
            'directory' => 'properties/vacation',
            'filename' => 'room.jpg',
            'original_filename' => 'room.jpg',
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'size' => 1024,
            'type' => 'image',
        ]);
        PropertyPhoto::create([
            'property_id' => $property->id,
            'media_id' => $media->id,
            'category' => 'Bedroom',
            'sort_order' => 1,
        ]);

        $this->assertNull(SchemaService::vacationRental($property->fresh()));
        $urls = [$media->url];
        foreach (['Toilet', 'Lobby', 'Bedroom', 'Building', 'Lift', 'Exterior', 'Interior'] as $i => $category) {
            $photo = $media->replicate();
            $photo->filename = 'photo-'.$i.'.jpg';
            $photo->save();
            $urls[] = $photo->url;
            $property->photos()->create(['media_id' => $photo->id, 'category' => $category, 'sort_order' => $i + 2]);
        }
        $schema = SchemaService::vacationRental($property->fresh(['photos.media', 'featuredImage', 'amenities']));

        $this->assertNotNull($schema);
        $this->assertSame('VacationRental', $schema['@type']);
        $this->assertSame('property-'.$property->id, $schema['identifier']);
        $this->assertSame($urls, $schema['image']);
        $this->assertSame(3, $schema['containsPlace']['occupancy']['value']);
        $this->assertSame('13:00', $schema['checkinTime']);
        $this->assertArrayNotHasKey('aggregateRating', $schema);
    }

    public function test_vacation_rental_schema_is_omitted_without_required_data(): void
    {
        // Factory property has no photo, geo, or max_guests: emitting
        // VacationRental would be ineligible, so it must be omitted while
        // RealEstateListing (existing behavior) still renders.
        $property = Property::factory()->create(['status' => 'published']);

        $this->assertNull(SchemaService::vacationRental($property->fresh(['photos.media', 'featuredImage', 'amenities'])));
        $this->assertSame('RealEstateListing', SchemaService::realEstateListing($property)['@type']);
    }

    // ------------------------------------------------------------- IndexNow

    public function test_indexnow_is_fully_off_without_a_key(): void
    {
        config(['services.indexnow.key' => '']);
        Queue::fake();
        Http::fake();

        Property::factory()->create(['status' => 'published']);

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->get('/'.str_repeat('a', 32).'.txt')->assertStatus(404);
    }

    public function test_indexnow_key_file_and_ping_dispatch_when_configured(): void
    {
        $key = '0123456789abcdef0123456789abcdef';
        config(['services.indexnow.key' => $key]);
        Queue::fake();

        $this->get('/'.$key.'.txt')
            ->assertStatus(200)
            ->assertSee($key, false);
        $this->get('/'.str_repeat('b', 32).'.txt')->assertStatus(404);

        $property = Property::factory()->create([
            'slug' => 'indexnow-prop',
            'status' => 'published',
        ]);

        // The job is dispatched afterResponse(); run terminating callbacks
        // the way the HTTP kernel would after sending the admin response.
        $this->app->terminate();

        Queue::assertPushed(PingIndexNowJob::class, function (PingIndexNowJob $job) use ($property) {
            return $job->urls === [route('properties.public.show', $property)];
        });
    }

    public function test_indexnow_submit_posts_host_key_and_urls_and_never_throws(): void
    {
        $key = '0123456789abcdef0123456789abcdef';
        config([
            'services.indexnow.key' => $key,
            'app.url' => 'https://example.test',
        ]);
        Http::fake(['api.indexnow.org/*' => Http::response('', 202)]);

        $this->assertTrue(IndexNowService::submit(['https://example.test/apartments/x']));

        Http::assertSent(function ($request) use ($key) {
            return $request->url() === 'https://api.indexnow.org/indexnow'
                && $request['host'] === 'example.test'
                && $request['key'] === $key
                && $request['keyLocation'] === url('/'.$key.'.txt')
                && $request['urlList'] === ['https://example.test/apartments/x'];
        });
    }
}
