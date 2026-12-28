<?php

namespace App\Services;

use App\Models\Post;
use App\Models\Property;

/**
 * Skor kelengkapan SEO sederhana untuk daftar admin.
 *
 * Bukan penilaian kualitas konten: hanya memeriksa keberadaan elemen dasar
 * (meta title, meta description, gambar utama, slug, internal link) supaya
 * admin cepat melihat item mana yang belum lengkap.
 */
class SeoCompletenessService
{
    /**
     * @return array{score:int,total:int,percent:int,missing:array<int,string>}
     */
    public function forPost(Post $post): array
    {
        return $this->summarize([
            'Meta title' => filled($post->seo?->meta_title),
            'Meta description' => filled($post->seo?->meta_description),
            'Gambar utama' => filled($post->featured_image),
            'Slug' => filled($post->slug),
            'Internal link' => $this->hasInternalLink((string) $post->content),
        ]);
    }

    /**
     * @return array{score:int,total:int,percent:int,missing:array<int,string>}
     */
    public function forProperty(Property $property): array
    {
        $hasImage = filled($property->featured_image_id)
            || (isset($property->photos_count) ? $property->photos_count > 0 : $property->photos()->exists());

        return $this->summarize([
            'Meta title' => filled($property->seo?->meta_title),
            'Meta description' => filled($property->seo?->meta_description),
            'Gambar utama' => $hasImage,
            'Slug' => filled($property->slug),
            'Internal link' => $this->hasInternalLink((string) $property->description),
        ]);
    }

    /**
     * @param  array<string,bool>  $checks
     * @return array{score:int,total:int,percent:int,missing:array<int,string>}
     */
    private function summarize(array $checks): array
    {
        $missing = array_keys(array_filter($checks, fn (bool $ok) => ! $ok));
        $total = count($checks);
        $score = $total - count($missing);

        return [
            'score' => $score,
            'total' => $total,
            'percent' => $total > 0 ? (int) round($score / $total * 100) : 0,
            'missing' => $missing,
        ];
    }

    private function hasInternalLink(string $html): bool
    {
        if ($html === '') {
            return false;
        }

        // Tautan relatif (/...) atau tautan absolut ke host situs sendiri.
        if (preg_match('#href\s*=\s*["\']/(?!/)#i', $html) === 1) {
            return true;
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $host !== null && $host !== ''
            && preg_match('#href\s*=\s*["\']https?://'.preg_quote($host, '#').'(?:/|:|["\'])#i', $html) === 1;
    }
}
