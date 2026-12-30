<?php

namespace App\Services;

use App\Models\Page;
use App\Models\Post;
use App\Models\Property;
use App\Models\SeoMetadata;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Dynamic /llms.txt (https://llmstxt.org proposal).
 *
 * A curated Markdown index of the public site for AI agents/assistants that
 * choose to read it. Honest note: Google Search ignores llms.txt and no major
 * AI crawler documents reading it — this file is a low-cost courtesy index,
 * not a ranking lever. It is generated from the database/settings (never
 * hardcoded brand data) so it cannot go stale: only published properties,
 * posts, and pages are listed, and the cache is invalidated on save/delete
 * of those models and on any settings change.
 */
class LlmsTxtService
{
    public const CACHE_KEY = 'llms.txt';

    /** Latest blog posts listed in the index. */
    protected const MAX_POSTS = 20;

    public function generate(): string
    {
        return Cache::remember(self::CACHE_KEY, fn (): int => Post::indexCacheSeconds(), fn (): string => $this->build());
    }

    protected function build(): string
    {
        $siteName = trim((string) SettingsService::get('site_name', config('app.name', ''))) ?: 'Website';
        $summary = trim((string) SettingsService::get('site_description', ''))
            ?: trim((string) SettingsService::get('site_tagline', ''));

        $properties = Property::published()->with('seo')
            ->orderByDesc('is_featured')
            ->orderBy('order')
            ->orderBy('name')
            ->get()->filter(fn (Property $p): bool => SeoMetadata::includesUrl($p->seo, route('properties.public.show', $p)));

        $lines = [];
        $lines[] = '# '.$this->escapeMarkdown($siteName);
        $lines[] = '';
        if ($summary !== '') {
            $lines[] = '> '.$this->oneLine($summary);
            $lines[] = '';
        }

        $bookingSummary = $this->bookingSummary($properties);
        if ($bookingSummary !== '') {
            $lines[] = $bookingSummary;
            $lines[] = '';
        }

        $lines[] = '## Halaman utama';
        $lines[] = '';
        $labels = ['home' => 'Beranda', 'properties.index' => 'Daftar apartemen', 'blog.index' => 'Blog', 'promotions' => 'Promosi', 'contact' => 'Kontak'];
        foreach (SeoService::publicSystemUrls() as $key => $loc) {
            $lines[] = '- ['.$labels[$key].']('.$loc.')';
        }
        $lines[] = '- [Sitemap XML]('.url('/sitemap.xml').')';
        $lines[] = '';

        if ($properties->isNotEmpty()) {
            $lines[] = '## Apartemen';
            $lines[] = '';
            foreach ($properties as $property) {
                $lines[] = '- ['.$this->escapeMarkdown((string) $property->name).']('
                    .route('properties.public.show', $property).')'
                    .$this->propertySuffix($property);
            }
            $lines[] = '';
        }

        $posts = Post::published()
            ->orderByDesc('published_at')
            ->limit(self::MAX_POSTS)
            ->with('seo')->get(['id', 'title', 'slug', 'excerpt'])
            ->filter(fn (Post $p): bool => SeoMetadata::includesUrl($p->seo, route('blog.show', $p->slug)));
        if ($posts->isNotEmpty()) {
            $lines[] = '## Artikel terbaru';
            $lines[] = '';
            foreach ($posts as $post) {
                $suffix = $post->excerpt
                    ? ': '.$this->oneLine(Str::limit(strip_tags((string) $post->excerpt), 160))
                    : '';
                $lines[] = '- ['.$this->escapeMarkdown((string) $post->title).']('
                    .route('blog.show', $post->slug).')'.$suffix;
            }
            $lines[] = '';
        }

        $pages = Page::published()
            ->where('is_homepage', false)
            ->orderBy('title')
            ->with('seo')->get(['id', 'title', 'slug'])
            ->filter(fn (Page $p): bool => SeoMetadata::includesUrl($p->seo, url('/'.$p->slug)));
        if ($pages->isNotEmpty()) {
            $lines[] = '## Halaman';
            $lines[] = '';
            foreach ($pages as $page) {
                $lines[] = '- ['.$this->escapeMarkdown((string) $page->title).']('.url('/'.$page->slug).')';
            }
            $lines[] = '';
        }

        $contact = $this->contactLines();
        if ($contact !== []) {
            $lines[] = '## Kontak';
            $lines[] = '';
            foreach ($contact as $line) {
                $lines[] = $line;
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * One-paragraph rental summary derived from what the published
     * properties actually offer (booking types present in their prices).
     * Returns '' when nothing is published — never invents an offer.
     */
    protected function bookingSummary($properties): string
    {
        if ($properties->isEmpty()) {
            return '';
        }

        $offered = [];
        foreach ($properties as $property) {
            foreach ($property->availableBookingTypes() as $key => $label) {
                $offered[$key] = $label;
            }
        }

        if ($offered === []) {
            return 'Sewa apartemen. Lihat daftar apartemen untuk unit, harga, dan ketersediaan terbaru.';
        }

        $labels = [];
        foreach (['transit', 'daily', 'weekly', 'monthly'] as $key) {
            if (isset($offered[$key])) {
                $labels[] = $key === 'transit'
                    ? 'transit (per jam, sesuai durasi yang tersedia di tiap unit)'
                    : mb_strtolower($offered[$key]);
            }
        }

        return 'Sewa apartemen: '.implode(', ', $labels)
            .'. Harga dan ketersediaan tiap unit ada di halaman apartemennya; '
            .'harga yang tercantum di indeks ini adalah harga mulai (tarif terendah unit tersebut).';
    }

    protected function propertySuffix(Property $property): string
    {
        $parts = [];

        $location = implode(', ', array_filter([
            trim((string) $property->city),
            trim((string) $property->province),
        ]));
        if ($location !== '') {
            $parts[] = $location;
        }

        $types = array_filter(array_map(
            fn ($type) => Property::UNIT_TYPES[$type] ?? null,
            $property->unit_types ?? []
        ));
        if ($types !== []) {
            $parts[] = 'tipe '.implode('/', $types);
        }

        $bookingTypes = $property->availableBookingTypes();
        if ($bookingTypes !== []) {
            $parts[] = implode('/', array_values($bookingTypes));
        }

        $lowest = $property->lowestPrice();
        if ($lowest !== null && $lowest > 0) {
            $parts[] = 'mulai Rp '.number_format($lowest, 0, ',', '.');
        }

        return $parts === [] ? '' : ': '.implode(' — ', $parts);
    }

    /**
     * @return array<int, string>
     */
    protected function contactLines(): array
    {
        $lines = [];

        $email = trim((string) SettingsService::get('contact_email', ''));
        if ($email !== '') {
            $lines[] = '- Email: '.$email;
        }

        $phone = trim((string) SettingsService::get('contact_phone', ''));
        if ($phone !== '') {
            $lines[] = '- Telepon: '.$phone;
        }

        $whatsapp = preg_replace('/\D+/', '', (string) SettingsService::get('whatsapp_default', ''));
        if ($whatsapp !== '') {
            // Stored numbers may start with 0 (local format); wa.me needs the
            // international form. Only rewrite the unambiguous leading 0.
            if (str_starts_with($whatsapp, '0')) {
                $whatsapp = '62'.substr($whatsapp, 1);
            }
            $lines[] = '- [WhatsApp](https://wa.me/'.$whatsapp.')';
        }

        $address = trim((string) SettingsService::get('contact_address', ''));
        if ($address !== '') {
            $lines[] = '- Alamat: '.$this->oneLine($address);
        }

        return $lines;
    }

    protected function escapeMarkdown(string $value): string
    {
        return str_replace(['[', ']', "\r", "\n"], ['\\[', '\\]', ' ', ' '], trim($value));
    }

    protected function oneLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($value)));
    }
}
