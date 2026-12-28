<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression coverage for `php artisan route:cache` failing in production with
 * "Unable to prepare route [{page}] for serialization. Another route has
 * already been assigned name [pages.show]."
 *
 * The legacy /pages/{slug} route and the catch-all /{slug} route both carried
 * the name 'pages.show'. Duplicate route names are tolerated at runtime (the
 * last registration wins for URL generation) but explode when the route
 * collection is serialized for the cache. The catch-all keeps the canonical
 * name so generated URLs stay /{slug}; the legacy path is 'pages.legacy'.
 */
class RouteNameUniquenessTest extends TestCase
{
    public function test_no_route_name_is_registered_twice(): void
    {
        $names = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();

            if ($name === null || $name === '') {
                continue;
            }

            $names[] = $name;
        }

        $duplicates = array_values(array_unique(array_diff_assoc($names, array_unique($names))));

        $this->assertSame([], $duplicates, 'Duplicate route names break route:cache: '.implode(', ', $duplicates));
    }

    public function test_route_collection_can_be_serialized_for_the_cache(): void
    {
        // compile() is what route:cache runs; it throws a LogicException on
        // the first duplicate route name it meets.
        $compiled = Route::getRoutes()->compile();

        $this->assertNotNull($compiled);
    }

    public function test_pages_show_generates_the_canonical_slug_url(): void
    {
        $this->assertSame(url('/tentang-kami'), route('pages.show', 'tentang-kami'));
        $this->assertSame(url('/pages/tentang-kami'), route('pages.legacy', 'tentang-kami'));
    }
}
