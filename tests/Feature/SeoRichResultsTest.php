<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Media;
use App\Models\Post;
use App\Models\Property;
use App\Models\User;
use App\Services\SchemaService;
use App\Services\SeoService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rich-results completion: FAQPage/ItemList/listing schema, priceRange from
 * weekday/weekend nightly rates, telephone from settings only, author page.
 */
class SeoRichResultsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('id');
        SettingsService::clearCache();
        $this->withoutVite();
    }

    private function propertyWithNightPrices(): Property
    {
        return Property::factory()->create([
            'name' => 'Skyhouse Test',
            'slug' => 'skyhouse-test',
            'city' => 'Tangerang Selatan',
            'status' => 'published',
            'unit_types' => ['studio'],
            'prices' => ['studio' => ['night_wd' => 300000, 'night_we' => 450000, 't3_wd' => 150000]],
        ]);
    }

    public function test_telephone_comes_from_settings_and_is_omitted_when_unset(): void
    {
        $this->assertNull(SchemaService::telephone());
        $this->assertArrayNotHasKey('telephone', SchemaService::organization());

        SettingsService::set('whatsapp_default', '0812-3456-7890');
        SettingsService::clearCache();

        $this->assertSame('+6281234567890', SchemaService::telephone());
        $org = SchemaService::organization();
        $this->assertSame('+6281234567890', $org['telephone']);
        $this->assertSame('+6281234567890', $org['contactPoint']['telephone']);
    }

    public function test_price_range_uses_weekday_weekend_nightly_rates(): void
    {
        $property = $this->propertyWithNightPrices();

        $this->assertSame('Rp300.000 - Rp450.000', SchemaService::priceRangeLabel($property));
        $listing = SchemaService::realEstateListing($property);
        $this->assertArrayNotHasKey('priceRange', $listing);
    }

    public function test_rental_has_one_breadcrumb_and_no_retail_or_stock_claims(): void
    {
        $property = $this->propertyWithNightPrices();
        $media = Media::create([
            'filename' => 'test.jpg', 'original_filename' => 'test.jpg', 'directory' => 'properties',
            'path' => 'properties/test.jpg',
            'disk' => 'public',
            'mime_type' => 'image/jpeg',
            'size' => 1234, 'extension' => 'jpg', 'type' => 'image',
        ]);
        $property->update(['featured_image_id' => $media->id]);
        $property->load('featuredImage', 'photos.media');

        $media->update(['alt' => 'Lobby']);
        $url = route('properties.public.show', $property->slug);
        $html = $this->get($url)->assertOk()->assertSee('Skyhouse Test — Lobby')->getContent();
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $matches);
        $schemas = collect($matches[1])->map(fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        $this->assertCount(1, $schemas->where('@type', 'BreadcrumbList'));
        $listing = $schemas->firstWhere('@type', 'RealEstateListing');
        $this->assertSame($url.'#breadcrumb', $listing['breadcrumb']['@id']);
        $this->assertSame($listing['breadcrumb']['@id'], $schemas->firstWhere('@type', 'BreadcrumbList')['@id']);
        foreach (['Product', 'AggregateOffer', 'InStock', '"offers"', 'product:price'] as $token) {
            $this->assertStringNotContainsString($token, implode('', $matches[1]));
        }
        $this->assertStringNotContainsString('product:price', $html);
    }

    public function test_homepage_emits_faq_and_itemlist_with_visible_faq(): void
    {
        SettingsService::set('site_name', 'Kakarama Test');
        $this->propertyWithNightPrices();

        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee('FAQPage', false);
        $response->assertSee('ItemList', false);
        $response->assertSee('Pertanyaan yang Sering Diajukan');
        $response->assertSee('Bagaimana cara menyewa apartemen');
    }

    public function test_blogposting_author_url_and_author_page(): void
    {
        $category = Category::create(['name' => 'City guides', 'slug' => 'city-guides']);
        $this->get(route('blog.category', $category->slug))->assertSee('noindex, follow');
        $author = User::factory()->create(['name' => 'KR Admin']);
        $post = Post::factory()->published()->create([
            'user_id' => $author->id,
            'category_id' => $category->id,
            'title' => 'Panduan Check-in',
            'slug' => 'panduan-check-in',
        ]);

        $schema = SchemaService::postArticle($post->load('author', 'category', 'tags'));
        $this->assertSame('BlogPosting', $schema['@type']);
        $this->assertStringContainsString('/author/kr-admin-'.$author->id, $schema['author']['url']);

        $this->get(route('blog.show', $post->slug))->assertOk()->assertSee('href="'.$schema['author']['url'].'"', false);
        $this->get('/author/kr-admin-'.$author->id)
            ->assertStatus(200)
            ->assertSee('Artikel oleh KR Admin')
            ->assertSee(route('blog.category', $category->slug), false)
            ->assertSee('Panduan Check-in');
    }

    public function test_property_fallback_title_and_description(): void
    {
        SettingsService::set('site_name', 'Moza Test');
        $property = $this->propertyWithNightPrices();

        $seo = SeoService::forPropertyDetail($property);
        $this->assertStringContainsString('Sewa apartemen Skyhouse Test di Tangerang Selatan', $seo['title']);
        $this->assertSame(1, substr_count($seo['description'], 'Rp 150.000'));
        $this->assertStringContainsString('Rp 150.000/3 jam', $seo['description']);
        $property->update(['prices' => ['studio' => ['night_wd' => 350000]]]);
        $this->assertStringContainsString('Rp 350.000/malam', SeoService::forPropertyDetail($property)['description']);
        $property->seo()->create(['meta_description' => 'Tarif khusus sesuai tanggal.', 'open_graph' => ['image' => 'custom.jpg']]);
        $meta = SeoService::forPropertyDetail($property->fresh());
        $this->assertSame('Tarif khusus sesuai tanggal.', $meta['description']);
        $this->assertSame('custom.jpg', $meta['image']);
    }

    public function test_indexes_refresh_when_visibility_or_brand_changes(): void
    {
        $property = $this->propertyWithNightPrices();
        foreach (['/sitemap.xml', '/llms.txt'] as $path) {
            $this->get($path)->assertSee($property->slug);
        }
        $property->seo()->create(['index_status' => false]);
        $post = Post::factory()->published()->create();
        SettingsService::set('site_name', 'New Brand');
        SettingsService::set('meta_description', 'New summary');
        $this->get('/')->assertSee('content="New summary"', false)->assertSee('property="og:site_name" content="New Brand"', false);
        foreach (['/sitemap.xml', '/llms.txt'] as $path) {
            $this->get($path)->assertDontSee($property->slug)->assertSee($post->slug);
        }
        $this->get('/llms.txt')->assertSee('New Brand');
        $this->get(route('properties.public.index', ['city' => 'Test']))->assertSee('noindex, follow');
        $this->get(route('search.suggest'))->assertHeader('X-Robots-Tag', 'noindex');
        $this->get(route('blog.index', ['page' => 2]))->assertSee('rel="canonical" href="'.route('blog.index').'?page=2"', false);
    }

    public function test_scheduled_post_and_metadata_only_edits_refresh_indexes(): void
    {
        $post = Post::factory()->published()->create(['published_at' => now()->addMinutes(10)]);
        $url = route('blog.show', $post->slug);
        $this->get($url)->assertNotFound();
        foreach (['/llms.txt', '/sitemap.xml'] as $path) {
            $this->get($path)->assertDontSee($url);
        }
        $this->travel(11)->minutes();
        foreach (['/llms.txt', '/sitemap.xml'] as $path) {
            $this->get($path)->assertSee($url);
        }
        $post->seo()->create(['index_status' => true, 'canonical_url' => url('/other')]);
        foreach (['/llms.txt', '/sitemap.xml'] as $path) {
            $this->get($path)->assertDontSee($url);
        }
    }

    public function test_duration_tracks_the_visible_day_and_custom_alt_is_preserved(): void
    {
        $property = $this->propertyWithNightPrices();
        $property->weekend_days = range(0, 6);
        $property->prices = ['studio' => ['t3_wd' => 100000, 't3_we' => 400000, 'night_we' => 350000]];
        $this->assertStringContainsString('Rp 350.000/malam', SeoService::forPropertyDetail($property)['description']);
        foreach (['weekly' => '/minggu', 'monthly' => '/bulan', 't24_we' => '/24 jam'] as $key => $suffix) {
            $property->prices = ['studio' => [$key => 450000]];
            $this->assertStringContainsString('Rp 450.000'.$suffix, SeoService::forPropertyDetail($property)['description']);
        }
        app()->setLocale('en');
        $this->assertStringContainsString('Rp 450.000/24 hours', SeoService::forPropertyDetail($property)['description']);
        $property->prices = [];
        $this->assertStringNotContainsString('Rp', SeoService::forPropertyDetail($property)['description']);
        $this->assertSame('Skyhouse Test — Bedroom', $property->photoAlt(null, 'Bedroom'));
        $this->assertSame('View from the east balcony', $property->photoAlt('View from the east balcony', 'Lobby'));
    }

    public function test_homepage_canonical_keeps_trailing_slash(): void
    {
        $this->assertStringEndsWith('/', SeoService::canonical(url('/')));
    }
}
