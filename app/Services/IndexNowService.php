<?php

namespace App\Services;

use App\Jobs\PingIndexNowJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * IndexNow (https://www.indexnow.org) URL-change notifications.
 *
 * One submission to the shared endpoint is relayed to all participating
 * engines (Bing, Yandex, Naver, Seznam, Yep, ...). Google does not
 * participate. The feature is OFF until INDEXNOW_KEY is configured: without
 * a key nothing is queued, sent, or served, and admin saves behave exactly
 * as before. A failed ping never fails the save that triggered it.
 */
class IndexNowService
{
    public static function key(): string
    {
        $key = trim((string) config('services.indexnow.key', ''));

        // Protocol: 8-128 chars, letters/digits/dashes only. Anything else is
        // treated as "not configured" instead of pinging with a broken key.
        return preg_match('/^[A-Za-z0-9-]{8,128}$/', $key) === 1 ? $key : '';
    }

    public static function enabled(): bool
    {
        return self::key() !== '';
    }

    /**
     * Queue a ping for the given public URLs (after the response is sent).
     *
     * @param  array<int, string>  $urls
     */
    public static function queue(array $urls): void
    {
        $urls = array_values(array_unique(array_filter($urls)));

        if (! self::enabled() || $urls === []) {
            return;
        }

        // Seeders/console bulk work should not ping per row; admin saves are
        // web requests. Unit tests may still assert the dispatch.
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }

        PingIndexNowJob::dispatch($urls)->afterResponse();
    }

    /**
     * Submit URLs to the IndexNow endpoint. Never throws.
     *
     * @param  array<int, string>  $urls
     */
    public static function submit(array $urls): bool
    {
        $key = self::key();
        $urls = array_values(array_unique(array_filter($urls)));

        if ($key === '' || $urls === []) {
            return false;
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST)
            ?: parse_url($urls[0], PHP_URL_HOST);

        if (! $host) {
            return false;
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->post((string) config('services.indexnow.endpoint', 'https://api.indexnow.org/indexnow'), [
                    'host' => $host,
                    'key' => $key,
                    'keyLocation' => url('/'.$key.'.txt'),
                    'urlList' => $urls,
                ]);

            // 200 = accepted, 202 = accepted, key verification pending.
            return in_array($response->status(), [200, 202], true);
        } catch (\Throwable $e) {
            // IndexNow is a hint to crawlers, never a reason to break admin
            // work. Log without the key or payload.
            Log::warning('IndexNow ping failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
