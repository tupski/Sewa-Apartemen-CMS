<?php

namespace App\Services;

class RobotsService
{
    /**
     * AI search crawlers: allowed, so the site can be cited in AI answers
     * (ChatGPT Search, Claude search, Perplexity). Their groups repeat the
     * private-area disallows because a specific User-agent group replaces
     * the `*` group in robots.txt semantics.
     *
     * @var array<int, string>
     */
    protected const AI_SEARCH_BOTS = [
        'OAI-SearchBot',
        'Claude-SearchBot',
        'PerplexityBot',
    ];

    /**
     * AI training crawlers: blocked. Blocking training does not remove the
     * site from AI search answers; Google-Extended in particular does not
     * affect Google Search or AI Overviews inclusion.
     *
     * @var array<int, string>
     */
    protected const AI_TRAINING_BOTS = [
        'GPTBot',
        'ClaudeBot',
        'Google-Extended',
        'Applebot-Extended',
        'CCBot',
        'Bytespider',
        'meta-externalagent',
    ];

    /**
     * Generate robots.txt content.
     */
    public function generate(): string
    {
        // Check for override setting
        $override = SettingsService::get('robots_txt', '');
        if ($override) {
            return $override;
        }

        $privatePaths = [
            '/'.slug('admin_prefix', 'admin'),
            '/install',
            '/login',
            '/logout',
            '/profile',
            '/dashboard',
            '/'.slug('slug_booking', 'bookings'),
        ];

        $lines = [];
        $lines[] = 'User-agent: *';
        $lines[] = 'Allow: /';
        $lines[] = '';
        $lines[] = '# Disallow admin areas';
        foreach ($privatePaths as $path) {
            $lines[] = 'Disallow: '.$path;
        }
        $lines[] = '';

        $lines[] = '# AI search crawlers: allowed (may cite this site in AI answers),';
        $lines[] = '# private areas stay disallowed.';
        foreach (self::AI_SEARCH_BOTS as $bot) {
            $lines[] = 'User-agent: '.$bot;
            $lines[] = 'Allow: /';
            foreach ($privatePaths as $path) {
                $lines[] = 'Disallow: '.$path;
            }
            $lines[] = '';
        }

        $lines[] = '# AI training crawlers: blocked (content is not offered for model training).';
        foreach (self::AI_TRAINING_BOTS as $bot) {
            $lines[] = 'User-agent: '.$bot;
            $lines[] = 'Disallow: /';
            $lines[] = '';
        }

        $lines[] = '# Sitemap location';
        $lines[] = 'Sitemap: '.url('/sitemap.xml');

        return implode("\n", $lines)."\n";
    }
}
