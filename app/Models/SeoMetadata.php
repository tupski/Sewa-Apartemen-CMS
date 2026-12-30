<?php

namespace App\Models;

use App\Services\LlmsTxtService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SeoMetadata extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            Cache::forget('sitemap.xml');
            Cache::forget(LlmsTxtService::CACHE_KEY);
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public static function includesUrl(?self $seo, string $url): bool
    {
        return ! $seo || ($seo->index_status && (! $seo->canonical_url
            || rtrim($seo->canonical_url, '/') === rtrim($url, '/')));
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'meta_title',
        'meta_description',
        'open_graph',
        'twitter',
        'canonical_url',
        'index_status',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'open_graph' => 'array',
        'twitter' => 'array',
        'index_status' => 'boolean',
    ];

    /**
     * Get the parent seoable model.
     */
    public function seoable()
    {
        return $this->morphTo();
    }
}
