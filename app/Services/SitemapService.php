<?php

namespace App\Services;

use App\Models\Page;
use App\Models\Post;
use App\Models\Property;
use App\Models\SeoMetadata;
use Illuminate\Support\Facades\Cache;

class SitemapService
{
    /** Max images listed per URL (Google allows up to 1,000). */
    protected const MAX_IMAGES_PER_URL = 20;

    /**
     * Generate cached sitemap XML content.
     */
    public function generate(): string
    {
        return Cache::remember('sitemap.xml', fn (): int => Post::indexCacheSeconds(), fn (): string => $this->buildXml());
    }

    /**
     * Build the raw XML sitemap.
     *
     * Only loc + a truthful lastmod + images are emitted. changefreq and
     * priority are omitted on purpose: Google ignores both, and a fabricated
     * "changed just now" lastmod teaches crawlers to distrust the file.
     */
    protected function buildXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
            .' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'."\n";

        foreach ($this->collectUrls() as $url) {
            $xml .= "  <url>\n";
            $xml .= '    <loc>'.e($url['loc'])."</loc>\n";
            if (! empty($url['lastmod'])) {
                $xml .= '    <lastmod>'.e($url['lastmod'])."</lastmod>\n";
            }
            foreach ($url['images'] ?? [] as $image) {
                $xml .= "    <image:image>\n";
                $xml .= '      <image:loc>'.e($image)."</image:loc>\n";
                $xml .= "    </image:image>\n";
            }
            $xml .= "  </url>\n";
        }

        return $xml.'</urlset>';
    }

    /**
     * Collect all indexable public URLs using named routes and configurable slugs.
     *
     * lastmod always comes from a real updated_at. Aggregate pages
     * (homepage, listing, blog index) use the newest change among the
     * content they aggregate; static pages without an underlying record
     * (promotions, contact) omit lastmod instead of faking one.
     *
     * @return array<int, array{loc: string, lastmod?: string|null, images?: array<int, string>}>
     */
    protected function collectUrls(): array
    {
        $properties = Property::published()
            ->with(['featuredImage', 'photos.media', 'seo'])
            ->orderBy('order')
            ->orderBy('name')
            ->get()->filter(fn (Property $p): bool => SeoMetadata::includesUrl($p->seo, route('properties.public.show', $p)));
        $posts = Post::published()->with('seo')->orderByDesc('published_at')->get()
            ->filter(fn (Post $p): bool => SeoMetadata::includesUrl($p->seo, route('blog.show', $p->slug)));
        $pages = Page::published()->with('seo')->where('is_homepage', false)->get()
            ->filter(fn (Page $p): bool => SeoMetadata::includesUrl($p->seo, url('/'.$p->slug)));

        $propertyLastmod = $this->newestLastmod($properties);
        $postLastmod = $this->newestLastmod($posts);
        $homeLastmod = collect([$propertyLastmod, $postLastmod])
            ->filter()
            ->max();

        $urls = [];
        foreach (SeoService::publicSystemUrls() as $key => $loc) {
            $urls[] = ['loc' => $loc, 'lastmod' => match ($key) {
                'home' => $homeLastmod,
                'properties.index' => $propertyLastmod,
                'blog.index' => $postLastmod,
                default => null,
            }];
        }

        foreach ($properties as $property) {
            $urls[] = [
                'loc' => route('properties.public.show', $property),
                'lastmod' => $property->updated_at?->toIso8601String(),
                'images' => $this->propertyImages($property),
            ];
        }

        foreach ($pages as $page) {
            $urls[] = [
                'loc' => url('/'.$page->slug),
                'lastmod' => $page->updated_at?->toIso8601String(),
            ];
        }

        foreach ($posts as $post) {
            $images = [];
            if ($post->featured_image) {
                $image = SeoService::absoluteImageUrl($post->featured_image);
                if ($image !== '') {
                    $images[] = $image;
                }
            }
            $urls[] = [
                'loc' => route('blog.show', $post->slug),
                'lastmod' => $post->updated_at?->toIso8601String(),
                'images' => $images,
            ];
        }

        return $urls;
    }

    /**
     * Newest updated_at (ISO 8601) among the given records, or null.
     */
    protected function newestLastmod($records): ?string
    {
        $newest = $records
            ->map(fn ($record) => $record->updated_at)
            ->filter()
            ->max();

        return $newest?->toIso8601String();
    }

    /**
     * Absolute image URLs for a property: featured image first, then the
     * gallery, deduplicated and capped.
     *
     * @return array<int, string>
     */
    protected function propertyImages(Property $property): array
    {
        $images = [];

        if ($property->featuredImage?->url) {
            $images[] = $property->featuredImage->url;
        }

        foreach ($property->photos as $photo) {
            if ($photo->media?->url) {
                $images[] = $photo->media->url;
            }
        }

        return array_slice(array_values(array_unique($images)), 0, self::MAX_IMAGES_PER_URL);
    }
}
