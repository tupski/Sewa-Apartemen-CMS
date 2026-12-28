<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Page;
use App\Models\Post;
use App\Models\Property;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pencarian global admin (Ctrl+K). Rute berada di grup admin
 * (auth + verified + admin), hasil dibatasi per tipe.
 */
class GlobalSearchController extends Controller
{
    private const LIMIT_PER_TYPE = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));

        if (mb_strlen($query) < 2) {
            return response()->json(['results' => []]);
        }

        $query = mb_substr($query, 0, 80);
        $like = '%'.addcslashes($query, '%_\\').'%';

        $results = [];

        foreach ($this->menus($query) as $menu) {
            $results[] = $menu;
        }

        Property::query()
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('slug', 'like', $like)->orWhere('city', 'like', $like))
            ->orderBy('name')
            ->limit(self::LIMIT_PER_TYPE)
            ->get(['id', 'name', 'slug', 'city', 'status'])
            ->each(function (Property $property) use (&$results) {
                $results[] = [
                    'type' => 'Properti',
                    'label' => $property->name,
                    'sublabel' => trim(($property->city ?? '').' · '.$property->status, ' ·'),
                    'url' => route('admin.properties.edit', $property),
                ];
            });

        Post::query()
            ->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('slug', 'like', $like))
            ->latest()
            ->limit(self::LIMIT_PER_TYPE)
            ->get(['id', 'title', 'slug', 'status'])
            ->each(function (Post $post) use (&$results) {
                $results[] = [
                    'type' => 'Post',
                    'label' => $post->title,
                    'sublabel' => $post->status,
                    'url' => route('admin.posts.edit', $post),
                ];
            });

        Page::query()
            ->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('slug', 'like', $like))
            ->orderBy('title')
            ->limit(self::LIMIT_PER_TYPE)
            ->get(['id', 'title', 'slug', 'status'])
            ->each(function (Page $page) use (&$results) {
                $results[] = [
                    'type' => 'Halaman',
                    'label' => $page->title,
                    'sublabel' => $page->status,
                    'url' => route('admin.pages.edit', $page),
                ];
            });

        Booking::query()
            ->where(fn ($q) => $q->where('customer_name', 'like', $like)
                ->orWhere('code', 'like', $like)
                ->orWhere('customer_phone', 'like', $like))
            ->latest()
            ->limit(self::LIMIT_PER_TYPE)
            ->get(['id', 'code', 'customer_name', 'status', 'check_in'])
            ->each(function (Booking $booking) use (&$results) {
                $results[] = [
                    'type' => 'Booking',
                    'label' => trim(($booking->code ? $booking->code.' — ' : '').$booking->customer_name),
                    'sublabel' => $booking->status.($booking->check_in ? ' · check-in '.$booking->check_in->format('d M Y') : ''),
                    'url' => route('admin.bookings.show', $booking),
                ];
            });

        return response()->json(['results' => array_slice($results, 0, 25)]);
    }

    /**
     * @return array<int,array{type:string,label:string,sublabel:string,url:string}>
     */
    private function menus(string $query): array
    {
        $menus = [
            ['Dashboard', route('dashboard')],
            ['Properti', route('admin.properties.index')],
            ['Posts', route('admin.posts.index')],
            ['Halaman', route('admin.pages.index')],
            ['Booking', route('admin.bookings.index')],
            ['Media', route('admin.media.index')],
            ['Voucher', route('admin.vouchers.index')],
            ['Users', route('admin.users.index')],
            ['Backup & Restore', route('admin.backup.index')],
            ['Settings', route('admin.settings.index')],
            ['Version Control', route('admin.settings.index', ['group' => 'version_control'])],
            ['Redirects', route('admin.redirects.index')],
        ];

        return collect($menus)
            ->filter(fn (array $menu) => str_contains(mb_strtolower($menu[0]), mb_strtolower($query)))
            ->take(self::LIMIT_PER_TYPE)
            ->map(fn (array $menu) => [
                'type' => 'Menu',
                'label' => $menu[0],
                'sublabel' => 'Buka halaman',
                'url' => $menu[1],
            ])
            ->values()
            ->all();
    }
}
