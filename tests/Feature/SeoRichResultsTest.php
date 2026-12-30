<?php

namespace Tests\Feature;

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
 * Rich-results completion: FAQPage/ItemList/Product schema, priceRange from
 * weekday/weekend nightly rates, telephone from settings only, author page.
 */
class SeoRichResultsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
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
        $this->assertSame('Rp300.000 - Rp450.000', $listing['priceRange']);
    }

    public function test_product_schema_aggregate_offer_spans_nightly_range(): void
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

        $product = SchemaService::product($property);
        $this->assertNotNull($product);
        $this->assertSame('Product', $product['@type']);
        $this->assertSame('AggregateOffer', $product['offers']['@type']);
        $this->assertEquals(300000, $product['offers']['lowPrice']);
        $this->assertEquals(450000, $product['offers']['highPrice']);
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
        $author = User::factory()->create(['name' => 'KR Admin']);
        $post = Post::factory()->published()->create([
            'user_id' => $author->id,
            'title' => 'Panduan Check-in',
            'slug' => 'panduan-check-in',
        ]);

        $schema = SchemaService::postArticle($post->load('author', 'category', 'tags'));
        $this->assertSame('BlogPosting', $schema['@type']);
        $this->assertStringContainsString('/author/kr-admin-'.$author->id, $schema['author']['url']);

        $this->get('/author/kr-admin-'.$author->id)
            ->assertStatus(200)
            ->assertSee('Artikel oleh KR Admin')
            ->assertSee('Panduan Check-in');
    }

    public function test_property_fallback_title_and_description(): void
    {
        SettingsService::set('site_name', 'Moza Test');
        $property = $this->propertyWithNightPrices();

        $seo = SeoService::forPropertyDetail($property);
        $this->assertStringContainsString('Sewa apartemen Skyhouse Test murah di Tangerang Selatan', $seo['title']);
        $this->assertStringContainsString('Mulai dari Rp 150.000', $seo['description']);
    }

    public function test_homepage_canonical_keeps_trailing_slash(): void
    {
        $this->assertStringEndsWith('/', SeoService::canonical(url('/')));
    }
}
