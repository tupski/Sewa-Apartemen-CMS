<?php

namespace App\Services;

use App\Models\Post;
use App\Models\Property;
use Illuminate\Support\Str;

class SchemaService
{
    /**
     * Organization schema.
     */
    public static function organization(): array
    {
        $siteName = (string) SettingsService::get('site_name', config('app.name', ''));
        $logo = trim((string) SettingsService::get('site_logo', ''));
        $sameAs = array_values(array_filter([
            SettingsService::get('social_instagram', ''),
            SettingsService::get('social_facebook', ''),
            SettingsService::get('social_twitter', ''),
            SettingsService::get('social_linkedin', ''),
            SettingsService::get('social_youtube', ''),
        ], static fn ($url): bool => is_string($url) && preg_match('~^https?://~i', $url) && filter_var($url, FILTER_VALIDATE_URL)));

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            '@id' => url('/').'#organization',
            'name' => $siteName,
            'url' => url('/'),
        ];

        if ($logo !== '') {
            $schema['logo'] = SeoService::absoluteImageUrl($logo);
        }

        if ($sameAs !== []) {
            $schema['sameAs'] = $sameAs;
        }

        $phone = self::telephone();
        if ($phone !== null) {
            $schema['telephone'] = $phone;
            $schema['contactPoint'] = [
                '@type' => 'ContactPoint',
                'telephone' => $phone,
                'contactType' => 'customer service',
            ];
        }
        $email = trim((string) SettingsService::get('contact_email', ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $schema['email'] = $email;
        }
        $address = trim((string) SettingsService::get('contact_address', ''));
        if ($address !== '') {
            $schema['address'] = [
                '@type' => 'PostalAddress',
                'streetAddress' => $address,
            ];
        }

        return $schema;
    }

    /**
     * Public telephone from CMS settings only (WhatsApp number preferred,
     * then contact phone). Null when unset — never hardcoded per install.
     */
    public static function telephone(): ?string
    {
        foreach (['whatsapp_default', 'contact_phone'] as $key) {
            $raw = trim((string) SettingsService::get($key, ''));
            if ($raw === '') {
                continue;
            }
            $digits = preg_replace('/[^0-9]/', '', $raw);
            if (str_starts_with($digits, '0')) {
                $digits = '62'.substr($digits, 1);
            }
            if (preg_match('/^[1-9][0-9]{8,14}$/', $digits)) {
                return '+'.$digits;
            }
        }

        return null;
    }

    /**
     * Weekday/weekend nightly price range across room types.
     *
     * @return array{low: float, high: float}|null
     */
    public static function nightPriceRange(Property $property): ?array
    {
        $rates = [];
        foreach ($property->unit_types ?? [] as $type) {
            foreach (['night_wd', 'night_we'] as $key) {
                $v = $property->priceFor($type, $key);
                if ($v !== null && $v > 0) {
                    $rates[] = $v;
                }
            }
        }
        if ($rates === []) {
            return null;
        }

        return ['low' => min($rates), 'high' => max($rates)];
    }

    public static function priceRangeLabel(Property $property): ?string
    {
        $range = self::nightPriceRange($property);
        if ($range === null) {
            return null;
        }
        $fmt = fn (float $v): string => 'Rp'.number_format($v, 0, ',', '.');

        return $range['low'] === $range['high']
            ? $fmt($range['low'])
            : $fmt($range['low']).' - '.$fmt($range['high']);
    }

    /**
     * FAQPage schema; callers must render the same Q&A visibly.
     *
     * @param  array<int, array{q: string, a: string}>  $faqs
     */
    public static function faqPage(array $faqs): ?array
    {
        $items = [];
        foreach ($faqs as $faq) {
            $q = trim(strip_tags((string) ($faq['q'] ?? '')));
            $a = trim(strip_tags((string) ($faq['a'] ?? '')));
            if ($q === '' || $a === '') {
                continue;
            }
            $items[] = [
                '@type' => 'Question',
                'name' => $q,
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a],
            ];
        }
        if ($items === []) {
            return null;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => $items,
        ];
    }

    /**
     * ItemList of featured properties for the homepage.
     */
    public static function propertyItemList(iterable $properties): ?array
    {
        $items = [];
        $position = 1;
        foreach ($properties as $property) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $position++,
                'name' => (string) $property->name,
                'url' => route('properties.public.show', $property),
            ];
        }
        if ($items === []) {
            return null;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'itemListElement' => $items,
        ];
    }

    /**
     * WebSite schema.
     */
    public static function website(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            '@id' => url('/').'#website',
            'name' => SettingsService::get('site_name', config('app.name', '')),
            'url' => url('/'),
            'publisher' => ['@id' => url('/').'#organization'],
        ];
    }

    /**
     * WebPage schema for non-record public routes.
     */
    public static function webPage(string $name, string $description, string $url): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $name,
            'description' => Str::limit(strip_tags($description), 300),
            'url' => $url,
            'isPartOf' => ['@id' => url('/').'#website'],
        ];
    }

    /**
     * CollectionPage and ItemList schema for apartment/blog indexes.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public static function collectionPage(string $name, string $description, string $url, array $items = []): array
    {
        $schema = self::webPage($name, $description, $url);
        $schema['@type'] = 'CollectionPage';

        if ($items !== []) {
            $schema['mainEntity'] = [
                '@type' => 'ItemList',
                'itemListElement' => array_values($items),
            ];
        }

        return $schema;
    }

    /** @return array<string,string> */
    private static function propertyAddress(Property $property): array
    {
        $fields = array_filter([
            'streetAddress' => $property->address,
            'addressLocality' => $property->city,
            'addressRegion' => $property->province,
            'postalCode' => $property->postal_code,
        ]);

        return $fields ? ['@type' => 'PostalAddress'] + $fields : [];
    }

    /**
     * RealEstateListing schema for a published property.
     */
    public static function realEstateListing(Property $property, ?string $url = null): array
    {
        $url ??= route('properties.public.show', $property);
        $description = Str::limit(strip_tags((string) ($property->description ?? '')), 300);
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'RealEstateListing',
            '@id' => $url.'#listing',
            'name' => (string) ($property->name ?? ''),
            'description' => $description,
            'url' => $url,
        ];

        $image = $property->featuredImage?->url ?: optional($property->photos->first())->media?->url;
        if ($image) {
            $schema['image'] = [$image];
        }

        if ($address = self::propertyAddress($property)) {
            $schema['mainEntity'] = [
                '@type' => 'Place',
                '@id' => $url.'#place',
                'name' => $property->name,
                'address' => $address,
            ];
        }

        $schema['breadcrumb'] = ['@id' => $url.'#breadcrumb'];
        $schema['isPartOf'] = ['@id' => url('/').'#website'];

        return $schema;
    }

    /**
     * VacationRental schema for a published property, or null when the
     * listing lacks Google's required data.
     *
     * Eight distinct URLs are necessary but do not prove photo coverage,
     * coordinate accuracy or Google integration eligibility.
     * No rating/review is ever invented: the CMS stores none.
     */
    public static function vacationRental(Property $property, ?string $url = null): ?array
    {
        $url ??= route('properties.public.show', $property);

        $images = collect([$property->featuredImage?->url])
            ->merge($property->photos->map(fn ($photo) => $photo->media?->url))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (! $property->name
            || $property->status !== 'published'
            || count($images) < 8
            || abs((float) $property->latitude) > 90
            || abs((float) $property->longitude) > 180
            || $property->latitude === null
            || $property->longitude === null
            || $property->max_guests < 1) {
            return null;
        }

        $accommodation = [
            '@type' => 'Accommodation',
            'occupancy' => [
                '@type' => 'QuantitativeValue',
                'value' => (int) $property->max_guests,
            ],
        ];

        if ($property->amenities->isNotEmpty()) {
            $accommodation['amenityFeature'] = $property->amenities
                ->map(fn ($amenity): array => [
                    '@type' => 'LocationFeatureSpecification',
                    'name' => (string) $amenity->name,
                    'value' => true,
                ])->values()->all();
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'VacationRental',
            '@id' => $url.'#vacation-rental',
            // Stable across name/price edits: the numeric id never changes.
            'identifier' => 'property-'.$property->id,
            'additionalType' => 'Apartment',
            'name' => (string) $property->name,
            'description' => Str::limit(strip_tags((string) ($property->description ?? '')), 300),
            'url' => $url,
            'image' => $images,
            'brand' => ['@id' => url('/').'#organization'],
            'geo' => [
                '@type' => 'GeoCoordinates',
                'latitude' => (float) $property->latitude,
                'longitude' => (float) $property->longitude,
            ],
            'containsPlace' => $accommodation,
        ];

        if ($address = self::propertyAddress($property)) {
            $schema['address'] = $address;
        }

        if ($property->checkin_time) {
            $schema['checkinTime'] = (string) $property->checkin_time;
        }
        if ($property->checkout_time) {
            $schema['checkoutTime'] = (string) $property->checkout_time;
        }

        if ($phone = self::telephone()) {
            $schema['telephone'] = $phone;
        }

        return $schema;
    }

    /**
     * Promotion page schema.
     */
    public static function promotionPage(string $name, string $description, string $url, iterable $vouchers = []): array
    {
        $offers = [];
        foreach ($vouchers as $voucher) {
            $offer = [
                '@type' => 'Offer',
                'name' => (string) $voucher->name,
                'description' => (string) $voucher->code,
                'url' => $url,
            ];
            if ($voucher->valid_until) {
                $offer['validThrough'] = $voucher->valid_until->toDateString();
            }
            $offers[] = $offer;
        }

        $schema = self::collectionPage($name, $description, $url);
        $schema['mainEntity'] = [
            '@type' => 'OfferCatalog',
            'name' => $name,
            'itemListElement' => $offers,
        ];

        return $schema;
    }

    /**
     * Contact page schema backed by configured business contact details.
     */
    public static function contactPage(string $name, string $description, string $url): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'ContactPage',
            'name' => $name,
            'description' => Str::limit(strip_tags($description), 300),
            'url' => $url,
            'mainEntity' => ['@id' => url('/').'#organization'],
        ];
    }

    /**
     * Article schema from a persisted Post.
     */
    public static function postArticle(Post $post, ?string $url = null): array
    {
        $url ??= route('blog.show', $post->slug);
        $schema = self::article([
            'headline' => $post->title,
            'description' => $post->excerpt ?: Str::limit(strip_tags((string) $post->content), 300),
            'datePublished' => $post->published_at?->toIso8601String(),
            'dateModified' => $post->updated_at?->toIso8601String(),
            'author' => $post->author?->name,
            'authorUrl' => $post->author
                ? route('author.show', Str::slug($post->author->name).'-'.$post->author->id)
                : null,
        ]);
        $schema['@id'] = $url.'#article';
        $schema['url'] = $url;
        $schema['mainEntityOfPage'] = ['@type' => 'WebPage', '@id' => $url];
        $schema['publisher'] = ['@id' => url('/').'#organization'];

        if ($post->featured_image) {
            $schema['image'] = [SeoService::absoluteImageUrl($post->featured_image)];
        }

        $wordCount = str_word_count(
            html_entity_decode(strip_tags((string) $post->content), ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
        if ($wordCount > 0) {
            $schema['wordCount'] = $wordCount;
        }

        if (filled($post->category?->name)) {
            $schema['articleSection'] = (string) $post->category->name;
        }

        $about = $post->tags
            ->map(fn ($tag): string => (string) $tag->name)
            ->filter()
            ->values();
        if ($about->isNotEmpty()) {
            $schema['about'] = $about->map(fn (string $name): array => ['@type' => 'Thing', 'name' => $name])->all();
        }

        return $schema;
    }

    /**
     * BreadcrumbList schema.
     *
     * @param  array<string, string>|array<int, array{name: string, url: string}>  $items
     */
    public static function breadcrumbList(array $items): array
    {
        $listItems = [];
        $position = 1;
        foreach ($items as $name => $url) {
            if (is_array($url)) {
                $name = $url['name'] ?? '';
                $url = $url['url'] ?? '';
            }
            $listItems[] = [
                '@type' => 'ListItem',
                'position' => $position++,
                'name' => $name,
                'item' => $url,
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            '@id' => $listItems[array_key_last($listItems)]['item'].'#breadcrumb',
            'itemListElement' => $listItems,
        ];
    }

    /**
     * Article schema from a data array, retained for existing callers/tests.
     *
     * @param  array<string, mixed>  $data
     */
    public static function article(array $data): array
    {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => (string) ($data['headline'] ?? ''),
            'description' => Str::limit(strip_tags((string) ($data['description'] ?? '')), 300),
        ];

        foreach (['datePublished', 'dateModified'] as $date) {
            if (! empty($data[$date])) {
                $schema[$date] = $data[$date];
            }
        }
        if (! empty($data['author'])) {
            $schema['author'] = ['@type' => 'Person', 'name' => $data['author']];
            if (! empty($data['authorUrl'])) {
                $schema['author']['@id'] = $data['authorUrl'].'#person';
                $schema['author']['url'] = $data['authorUrl'];
            }
        }

        return $schema;
    }
}
