<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

class SettingsService
{
    protected static ?array $cache = null;

    /**
     * Get a setting value by key.
     *
     * @param  mixed  $default
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        if (self::$cache === null) {
            self::loadCache();
        }

        return self::$cache[$key] ?? $default;
    }

    /**
     * Set a setting value.
     *
     * @param  mixed  $value
     */
    public static function set(string $key, $value, string $group = 'general'): void
    {
        // settings.value is NOT NULL; normalize null (e.g. empty file inputs) to empty string.
        $value = $value ?? '';

        $type = self::determineType($value);

        Setting::updateOrCreate(
            ['key' => $key],
            [
                'value' => is_bool($value) ? (int) $value : $value,
                'type' => $type,
                'group' => $group,
            ]
        );

        self::clearCache();
    }

    /**
     * Get all settings as an array.
     *
     * @param  string|null  $group  Optional group filter
     */
    public static function all(?string $group = null): array
    {
        if (self::$cache === null) {
            self::loadCache();
        }

        if ($group !== null) {
            return Setting::where('group', $group)->pluck('value', 'key')->toArray();
        }

        return self::$cache;
    }

    /**
     * Load settings into cache.
     */
    protected static function loadCache(): void
    {
        self::$cache = Cache::rememberForever('settings', function () {
            return Setting::pluck('value', 'key')->toArray();
        });
    }

    /**
     * Clear settings cache.
     */
    public static function clearCache(): void
    {
        self::$cache = null;
        Cache::forget('settings');
        Cache::forget('sitemap.xml');
        Cache::forget(LlmsTxtService::CACHE_KEY);
    }

    /**
     * Determine the type of a value.
     *
     * @param  mixed  $value
     */
    protected static function determineType($value): string
    {
        if (is_string($value)) {
            return 'string';
        } elseif (is_int($value) || is_float($value)) {
            return 'integer';
        } elseif (is_bool($value)) {
            return 'boolean';
        } elseif (is_array($value)) {
            return 'json';
        }

        return 'string';
    }

    /**
     * Check if a setting exists.
     */
    public static function has(string $key): bool
    {
        if (self::$cache === null) {
            self::loadCache();
        }

        return array_key_exists($key, self::$cache);
    }
}
