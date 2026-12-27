<?php

namespace App\Http\Controllers;

use App\Services\IndexNowService;
use App\Services\LlmsTxtService;
use App\Services\RobotsService;
use App\Services\SitemapService;
use Illuminate\Http\Response;

class SeoController extends Controller
{
    /**
     * Serve the dynamic robots.txt.
     */
    public function robots(RobotsService $robotsService): Response
    {
        return response($robotsService->generate(), 200)
            ->header('Content-Type', 'text/plain');
    }

    /**
     * Serve the dynamic sitemap.xml.
     */
    public function sitemap(SitemapService $sitemapService): Response
    {
        $xml = $sitemapService->generate();

        return response($xml, 200)
            ->header('Content-Type', 'application/xml')
            ->header('Cache-Control', 'public, max-age=86400')
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Serve the dynamic /llms.txt Markdown index for AI agents.
     *
     * text/plain (not text/markdown) so every fetcher renders it as-is;
     * the content itself is Markdown per the llms.txt proposal.
     */
    public function llms(LlmsTxtService $llmsTxtService): Response
    {
        return response($llmsTxtService->generate(), 200)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=86400')
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Serve the IndexNow ownership key file at /{key}.txt.
     *
     * Only the exact configured key resolves; anything else (including
     * "no key configured") is a plain 404 so the route reveals nothing.
     */
    public function indexNowKey(string $key): Response
    {
        $configured = IndexNowService::key();

        abort_if($configured === '' || ! hash_equals($configured, $key), 404);

        return response($configured, 200)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('X-Robots-Tag', 'noindex');
    }
}
