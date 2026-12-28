<?php

namespace App\Http\Controllers;

use App\Http\Requests\PropertyRequest;
use App\Jobs\FetchNearbyPlacesJob;
use App\Models\Amenity;
use App\Models\Media;
use App\Models\PlaceCategory;
use App\Models\Property;
use App\Models\PropertyPhoto;
use App\Services\GeoapifyService;
use App\Services\SafeHtmlService;
use App\Services\SchemaService;
use App\Services\SeoService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PropertyController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct()
    {
        $this->middleware('auth')->except(['publicIndex', 'publicShow']);
    }

    /**
     * Public listing of published properties.
     */
    public function publicIndex(Request $request)
    {
        $query = Property::published()->with(['featuredImage', 'photos.media', 'amenities']);

        // --- Search ---
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('city', 'like', '%'.$search.'%')
                    ->orWhere('province', 'like', '%'.$search.'%')
                    ->orWhere('address', 'like', '%'.$search.'%');
            });
        }

        // --- Filter: Booking type (durasi sewa) ---
        // BUG-012 FIX: Filter booking type dilakukan di DB level menggunakan
        // JSON_CONTAINS (MySQL) agar tidak perlu load semua properti ke memory.
        $typeFilter = $request->input('type');
        if ($typeFilter) {
            $query->whereRaw(
                "JSON_CONTAINS(JSON_KEYS(COALESCE(prices, '{}')), JSON_QUOTE(?))",
                [$typeFilter]
            );
        }

        // --- Filter: Tipe unit ---
        $unitTypeFilter = $request->input('unit_type');
        if ($unitTypeFilter) {
            $query->whereJsonContains('unit_types', $unitTypeFilter);
        }

        // --- Filter: Kota ---
        $cityFilter = $request->input('city');
        if ($cityFilter) {
            $query->where('city', $cityFilter);
        }

        // --- Filter: Harga min/max (menggunakan lowestPrice via JSON prices) ---
        $priceMin = $request->input('price_min');
        $priceMax = $request->input('price_max');
        // Price filtering dilakukan di PHP-side setelah query karena prices adalah JSON column
        // yang membutuhkan logic kompleks (lowestPrice across all types & keys).

        // --- Filter: Fasilitas/amenity ---
        $amenityFilter = $request->input('amenities', []);
        if (is_string($amenityFilter)) {
            $amenityFilter = array_filter(explode(',', $amenityFilter));
        }
        if (! empty($amenityFilter)) {
            $query->whereHas('amenities', function ($q) use ($amenityFilter) {
                $q->whereIn('amenities.id', $amenityFilter);
            }, '>=', count($amenityFilter));
        }

        // --- Sorting ---
        $sort = $request->input('sort', 'default');
        switch ($sort) {
            case 'newest':
                $query->orderBy('created_at', 'desc');
                break;
            case 'oldest':
                $query->orderBy('created_at', 'asc');
                break;
            case 'featured':
                $query->orderBy('is_featured', 'desc')->orderBy('order', 'asc');
                break;
            default:
                $query->orderBy('order', 'asc')->orderBy('created_at', 'desc');
        }

        // Paginate dahulu, lalu filter harga di PHP-side jika ada
        if ($priceMin || $priceMax) {
            $allProperties = $query->get();
            $filtered = $allProperties->filter(function ($p) use ($priceMin, $priceMax) {
                $lowest = $p->lowestPrice();
                if ($lowest === null) {
                    return false;
                }
                if ($priceMin && $lowest < (float) $priceMin) {
                    return false;
                }
                if ($priceMax && $lowest > (float) $priceMax) {
                    return false;
                }

                return true;
            });
            // Gunakan LengthAwarePaginator manual untuk hasil yang sudah difilter
            $page = $request->input('page', 1);
            $perPage = 12;
            $total = $filtered->count();
            $items = $filtered->slice(($page - 1) * $perPage, $perPage)->values();
            $properties = new LengthAwarePaginator(
                $items, $total, $perPage, $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );
        } else {
            $properties = $query->paginate(12)->withQueryString();
        }

        // --- Data untuk filter sidebar ---
        $availableCities = Property::published()
            ->whereNotNull('city')
            ->where('city', '!=', '')
            ->distinct()
            ->orderBy('city')
            ->pluck('city');

        $availableAmenities = Amenity::active()
            ->orderBy('name')
            ->get();

        // Only offer unit types that at least one published property actually
        // has — listing all six canonical types let visitors filter by a type
        // that can never match anything (guaranteed empty result).
        $presentUnitTypes = Property::published()
            ->whereNotNull('unit_types')
            ->pluck('unit_types')
            ->flatMap(fn ($types) => is_array($types) ? $types : [])
            ->unique()
            ->all();

        // Preserve the canonical order from Property::UNIT_TYPES.
        $availableUnitTypes = array_values(array_intersect(
            array_keys(Property::UNIT_TYPES),
            $presentUnitTypes
        ));

        // Build SEO for the listing page; the admin can override title/description
        // for this route via admin Pages → System Pages (`properties.index`).
        $seo = SeoService::forSystemPage(
            'properties.index',
            'Cari Apartemen & Properti Sewa',
            'Temukan apartemen sewa harian, transit, mingguan, atau bulanan di lokasi strategis. Harga transparan, fasilitas lengkap, booking mudah online.',
            route('properties.public.index'),
            [],
            [
                'jsonld' => [
                    SchemaService::organization(),
                    SchemaService::website(),
                    SchemaService::collectionPage(
                        'Cari Apartemen & Properti Sewa',
                        'Temukan apartemen sewa harian, transit, mingguan, atau bulanan di lokasi strategis.',
                        route('properties.public.index'),
                        $properties->getCollection()->values()->map(fn (Property $item, int $index): array => [
                            '@type' => 'ListItem',
                            'position' => $index + 1,
                            'url' => route('properties.public.show', $item),
                            'name' => $item->name,
                        ])->all(),
                    ),
                ],
            ],
        );

        return view('properties.index', [
            'properties' => $properties,
            'typeFilter' => $typeFilter,
            'unitTypeFilter' => $unitTypeFilter,
            'cityFilter' => $cityFilter,
            'priceMin' => $priceMin,
            'priceMax' => $priceMax,
            'amenityFilter' => (array) $amenityFilter,
            'sort' => $sort,
            'availableCities' => $availableCities,
            'availableAmenities' => $availableAmenities,
            'availableUnitTypes' => $availableUnitTypes,
            'seo' => $seo,
        ]);
    }

    /**
     * Public detail page for a published property.
     */
    public function publicShow(Property $property)
    {
        abort_unless($property->status === 'published', 404);

        $property->load([
            'seo',
            'featuredImage',
            'amenities',
            'photos.media',
            'promoRates' => fn ($q) => $q->where('is_active', true)->orderBy('name'),
        ]);

        $nearbyProperties = $this->nearbyProperties($property);

        // Compute Haversine distances for nearby places that carry lat/lng.
        // We enrich each place with a `distance_formatted` string ("850 m" or "2.2 km")
        // and a numeric `distance_m` value, then re-group for the view.
        $nearbyPlacesWithDistance = [];
        $propertyLat = $property->latitude !== null ? (float) $property->latitude : null;
        $propertyLng = $property->longitude !== null ? (float) $property->longitude : null;

        foreach ((array) ($property->nearby_places ?? []) as $place) {
            $placeLat = isset($place['lat']) && $place['lat'] !== null && $place['lat'] !== ''
                ? (float) $place['lat'] : null;
            $placeLng = isset($place['lng']) && $place['lng'] !== null && $place['lng'] !== ''
                ? (float) $place['lng'] : null;

            if ($propertyLat !== null && $propertyLng !== null && $placeLat !== null && $placeLng !== null) {
                $meters = $this->haversineMeters($propertyLat, $propertyLng, $placeLat, $placeLng);
                $place['distance_m'] = round($meters);
                $place['distance_formatted'] = $this->formatDistance($meters);
            } elseif (! empty($place['distance_km'])) {
                // Fallback: legacy distance_km field stored in admin
                $meters = (float) $place['distance_km'] * 1000;
                $place['distance_m'] = round($meters);
                $place['distance_formatted'] = $this->formatDistance($meters);
            } else {
                $place['distance_m'] = null;
                $place['distance_formatted'] = null;
            }

            $nearbyPlacesWithDistance[] = $place;
        }

        // Phase 6: persistent Geoapify POIs (source = 'geoapify'), nearest-first.
        // These are DISTINCT from the manual `nearby_places` JSON above, which is
        // preserved as a fallback for properties that have not been synced.
        // Only admin-visible rows are rendered on the frontend.
        $persistentPlaces = $property->propertyPlaces()
            ->where('source', 'geoapify')
            ->where('show_on_frontend', true)
            ->with('place')
            ->orderBy('distance_m', 'asc')
            ->get();

        // Build SEO with precedence: the property's own morph override, then the
        // admin-managed `properties.show` template (with :name/:city placeholders),
        // then the property's name/description columns. Title suffixing
        // (" - {Site Name}") is applied centrally by SeoService.
        $seo = SeoService::forPropertyDetail($property);
        $seo['jsonld'][] = SchemaService::breadcrumbList([
            'Home' => url('/'),
            'Apartments' => slug_url('slug_apartments', 'apartments'),
            $property->name => route('properties.public.show', $property),
        ]);

        return view('properties.show', compact('property', 'nearbyProperties', 'seo', 'nearbyPlacesWithDistance', 'persistentPlaces'));
    }

    /**
     * Find up to 3 other published properties to show in the
     * "nearby accommodations" section of the detail page.
     *
     * Selection strategy:
     *  - If the current property has coordinates, compute the great-circle
     *    (Haversine) distance to every other published property that also has
     *    coordinates, order by nearest, and take the 3 closest. Each returned
     *    property carries a `distance_km` attribute (float, KM).
     *  - Otherwise (or to backfill fewer than 3 results), fall back to
     *    same-city properties, then latest properties, excluding the current
     *    one and any already selected. Fallback entries have no `distance_km`.
     *
     * @return Collection<int, Property>
     */
    protected function nearbyProperties(Property $property, int $limit = 3): Collection
    {
        $candidates = Property::published()
            ->where('id', '!=', $property->id)
            ->with(['featuredImage', 'photos.media', 'amenities'])
            ->get();

        $selected = collect();

        $hasCoords = $property->latitude !== null && $property->longitude !== null;

        if ($hasCoords) {
            $withDistance = $candidates
                ->filter(fn ($c) => $c->latitude !== null && $c->longitude !== null)
                ->map(function ($c) use ($property) {
                    $c->distance_km = $this->haversineKm(
                        (float) $property->latitude,
                        (float) $property->longitude,
                        (float) $c->latitude,
                        (float) $c->longitude
                    );

                    return $c;
                })
                ->sortBy('distance_km')
                ->take($limit);

            $selected = $withDistance->values();
        }

        // Backfill if we don't yet have enough (no coords, or too few geocoded).
        if ($selected->count() < $limit) {
            $excludeIds = $selected->pluck('id')->all();

            // Same-city first, then latest; distance_km stays unset for these.
            $fallback = $candidates
                ->whereNotIn('id', $excludeIds)
                ->sort(function ($a, $b) use ($property) {
                    $aCity = $a->city === $property->city ? 0 : 1;
                    $bCity = $b->city === $property->city ? 0 : 1;
                    if ($aCity !== $bCity) {
                        return $aCity <=> $bCity;
                    }

                    return $b->created_at <=> $a->created_at;
                })
                ->take($limit - $selected->count())
                ->values();

            $selected = $selected->concat($fallback)->values();
        }

        return $selected;
    }

    /**
     * Great-circle distance between two lat/lng points in kilometers
     * using the Haversine formula.
     */
    protected function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371; // km

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Display a listing of properties.
     */
    public function index(Request $request)
    {
        $query = Property::with(['featuredImage', 'seo'])->withCount('photos');

        // Search by name
        if ($request->has('search') && $request->search) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        // Filter by status
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        // Filter by city
        if ($request->has('city') && $request->city) {
            $query->where('city', 'like', '%'.$request->city.'%');
        }

        $properties = $query->orderBy('order', 'asc')
            ->orderBy('created_at', 'desc')
            ->paginate(15)
            ->withQueryString();

        return view('admin.properties.index', compact('properties'));
    }

    /**
     * Show the form for creating a new property.
     */
    public function create()
    {
        // The amenity picker fetches options from admin.amenities.options
        // (server-side search + load-more). Only previously submitted ids
        // (old input after a validation failure) are resolved here — never
        // the full dataset.
        $amenitiesSelected = collect();
        if (is_array(old('amenities'))) {
            $amenitiesSelected = Amenity::whereIn('id', old('amenities'))->orderBy('name')->get();
        }

        $mediaImages = Media::where('type', 'image')->latest()->limit(60)->get();

        return view('admin.properties.create', compact('amenitiesSelected', 'mediaImages'));
    }

    /**
     * Store a newly created property.
     */
    public function store(PropertyRequest $request)
    {
        $createdPaths = [];
        $deletedMedia = [];

        try {
            DB::transaction(function () use ($request, &$createdPaths, &$deletedMedia): void {
                $data = array_merge($request->validated(), $this->normalizeDetailData($request), $this->buildPricingData($request));
                $data['description'] = SafeHtmlService::sanitize($data['description'] ?? null);

                if (empty($data['slug'])) {
                    $data['slug'] = Str::slug($data['name']);
                }

                $property = Property::create($data);
                $property->syncUnitTypeMetadata();
                $property->amenities()->sync($request->input('amenities', []));
                $this->saveGallery($request, $property, $createdPaths, $deletedMedia);
                $this->saveSeo($request, $property);
            });

            $this->deleteMediaFiles($deletedMedia);

            return redirect()
                ->route('admin.properties.index')
                ->with('success', 'Property created successfully.');
        } catch (\Throwable $e) {
            $this->cleanupUploadedPaths($createdPaths);
            Log::error('Property creation failed', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
            ]);

            return back()
                ->withInput()
                ->with('error', 'Failed to create property. Please check the gallery files and try again.');
        }
    }

    /**
     * Display the specified property (redirect to edit form).
     */
    public function show(Property $property)
    {
        return redirect()->route('admin.properties.edit', $property);
    }

    /**
     * Show the form for editing the specified property.
     */
    public function edit(Property $property)
    {
        $property->load(['amenities', 'photos.media']);

        // Persistent Geoapify POIs (Phase 5). Eager load the related place and
        // order nearest-first so the admin _nearby partial renders a clean table.
        // Guarded: the Geoapify migrations may not have run yet on an existing
        // install, and an unguarded eager load throws QueryException (500).
        // Read the relation only when it is loaded, otherwise the dynamic
        // property access would lazy-load and hit the missing table anyway.
        if (Schema::hasTable('property_places')) {
            $property->load(['propertyPlaces' => fn ($q) => $q->orderBy('distance_m', 'asc'), 'propertyPlaces.place']);
        }
        $propertyPlaces = $property->relationLoaded('propertyPlaces')
            ? $property->propertyPlaces
            : collect();

        // The picker streams active amenities from the options endpoint;
        // only the selection needs server-rendered rows (bounded by the
        // property's own pivot or old input after a validation failure).
        if (is_array(old('amenities'))) {
            $amenitiesSelected = Amenity::whereIn('id', old('amenities'))->orderBy('name')->get();
        } else {
            $amenitiesSelected = $property->amenities->sortBy('name')->values();
        }

        $mediaImages = Media::where('type', 'image')->latest()->limit(60)->get();

        return view('admin.properties.edit', compact('property', 'amenitiesSelected', 'mediaImages', 'propertyPlaces'));
    }

    /**
     * Update the specified property.
     */
    public function update(PropertyRequest $request, Property $property)
    {
        $createdPaths = [];
        $deletedMedia = [];

        try {
            DB::transaction(function () use ($request, $property, &$createdPaths, &$deletedMedia): void {
                $data = array_merge($request->validated(), $this->normalizeDetailData($request), $this->buildPricingData($request));
                $data['description'] = SafeHtmlService::sanitize($data['description'] ?? null);

                if (empty($data['slug'])) {
                    $data['slug'] = Str::slug($data['name']);
                }

                $property->update($data);
                $property->syncUnitTypeMetadata();
                $property->amenities()->sync($request->input('amenities', []));
                $this->saveGallery($request, $property, $createdPaths, $deletedMedia);
                $this->saveSeo($request, $property);
            });

            $this->deleteMediaFiles($deletedMedia);

            return redirect()
                ->route('admin.properties.index')
                ->with('success', 'Properti berhasil diperbarui.');
        } catch (\Throwable $e) {
            $this->cleanupUploadedPaths($createdPaths);
            Log::error('Property update failed', [
                'property_id' => $property->id,
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
            ]);

            return back()
                ->withInput()
                ->with('error', 'Gagal memperbarui properti. Please check the gallery files and try again.');
        }
    }

    /**
     * Update property status.
     */
    public function updateStatus(Request $request, Property $property)
    {
        try {
            $validated = $request->validate([
                'status' => 'required|string|in:published,draft',
            ]);

            $property->update(['status' => $validated['status']]);

            return response()->json([
                'success' => true,
                'message' => 'Status properti berhasil diperbarui.',
                'status' => $property->status,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui status properti: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Save photo gallery: categories, uploads, media-library picks, deletions.
     */
    protected function saveGallery(Request $request, Property $property, array &$createdPaths = [], array &$deletedMedia = []): void
    {
        // 1. Categories
        $categories = $request->input('photo_categories', []);
        if (is_string($categories)) {
            $categories = json_decode($categories, true) ?: [];
        }
        $categories = array_values(array_unique(array_filter(array_map('trim', (array) $categories))));
        if ($categories) {
            $property->update(['photo_categories' => $categories]);
        }

        // 2. Photos picked from the Media library (no file move, just link + category)
        //    Legacy format: gallery_media[categoryIndex][] = mediaId
        foreach ((array) $request->input('gallery_media', []) as $index => $mediaIds) {
            $category = $categories[(int) $index] ?? null;
            if (! $category) {
                continue;
            }
            foreach ((array) $mediaIds as $mediaId) {
                if (! Media::whereKey($mediaId)->exists()) {
                    continue;
                }
                $exists = $property->photos()->where('media_id', $mediaId)->where('category', $category)->exists();
                if (! $exists) {
                    $property->photos()->create([
                        'media_id' => $mediaId,
                        'category' => $category,
                        'sort_order' => $property->photos()->count(),
                    ]);
                }
            }
        }

        // 2b. Photos picked from the Media library via the new picker modal.
        //     Format: gallery_media_ids[mediaId] = 'Category Name'
        //     Sent by prepareSubmit() for each item in libraryPhotos[].
        foreach ((array) $request->input('gallery_media_ids', []) as $mediaId => $category) {
            $mediaId = (int) $mediaId;
            $category = trim((string) $category) ?: 'Others';
            if (! $mediaId || ! Media::whereKey($mediaId)->exists()) {
                continue;
            }
            // Skip if this media is already attached to this property
            $alreadyAttached = $property->photos()->where('media_id', $mediaId)->exists();
            if (! $alreadyAttached) {
                $property->photos()->create([
                    'media_id' => $mediaId,
                    'category' => $category,
                    'sort_order' => $property->photos()->count(),
                ]);
            }
        }

        // 3. Direct uploads (stored under properties/{id}/{category-slug}/)
        $uploadFiles = [];
        foreach ((array) $request->file('gallery_uploads', []) as $files) {
            foreach ((array) $files as $file) {
                $uploadFiles[] = $file;
            }
        }

        $maxFiles = max(1, (int) config('filesystems.property_uploads.max_files', 30));
        $maxTotalBytes = max(1, (int) config('filesystems.property_uploads.max_total_bytes', 104857600));
        if (count($uploadFiles) > $maxFiles) {
            throw new \RuntimeException("Too many gallery files. You can upload up to {$maxFiles} files per save.");
        }

        $totalBytes = 0;
        foreach ($uploadFiles as $file) {
            if (! $file instanceof \Illuminate\Http\UploadedFile || ! $file->isValid()) {
                throw new \RuntimeException('One of the gallery uploads is invalid.');
            }
            $totalBytes += (int) $file->getSize();
        }
        if ($totalBytes > $maxTotalBytes) {
            $maxMegabytes = number_format($maxTotalBytes / 1048576, 0);
            throw new \RuntimeException("The gallery upload is too large. The total limit is {$maxMegabytes} MB per save.");
        }

        foreach ((array) $request->file('gallery_uploads', []) as $index => $files) {
            $category = $categories[(int) $index] ?? null;
            if (! $category) {
                if ((array) $files !== []) {
                    throw new \RuntimeException('Every gallery upload must have a valid category.');
                }
                continue;
            }

            foreach ((array) $files as $file) {
                try {
                    $originalName = $file->getClientOriginalName();
                    // FIND-007: extension must come from the verified MIME type, never the client filename.
                    // Konvensi penamaan + folder terstruktur Apartment/{Nama}/{Kategori} via helper.
                    $result = upload_file($file, [
                        'base_folder' => 'Apartment',
                        'sub_folders' => [$property->name, $category],
                        'name_prefix' => $property->name,
                        'name_category' => $category,
                    ]);
                    $extension = $result['extension'];
                    $filename = $result['filename'];
                    $folder = $result['folder'];
                    $path = $result['path'];
                    if (! is_string($path) || $path === '' || ! Storage::disk('public')->exists($path)) {
                        throw new \RuntimeException('The gallery file could not be saved to storage.');
                    }
                    $createdPaths[] = $path;

                    $media = Media::create([
                        'user_id' => auth()->id(),
                        'disk' => 'public',
                        'directory' => $folder,
                        'filename' => $filename,
                        'original_filename' => $originalName,
                        'mime_type' => $file->getMimeType(),
                        'extension' => $extension,
                        'size' => $file->getSize(),
                        'type' => 'image',
                        'alt' => $category,
                        'title' => $category,
                    ]);

                    $property->photos()->create([
                        'media_id' => $media->id,
                        'category' => $category,
                        'sort_order' => $property->photos()->count(),
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Property gallery file failed', [
                        'property_id' => $property->id,
                        'user_id' => auth()->id(),
                        'error' => $e->getMessage(),
                    ]);
                    throw $e;
                }
            }
        }

        // 4. Deletions (photo rows; file removed only when no longer referenced anywhere)
        $deletedIds = $request->input('deleted_photo_ids', []);
        if (is_string($deletedIds)) {
            $deletedIds = array_filter(array_map('trim', explode(',', $deletedIds)));
        }
        foreach ((array) $deletedIds as $photoId) {
            $photo = $property->photos()->find($photoId);
            if (! $photo) {
                continue;
            }
            $media = $photo->media;
            $photo->delete();

            if ($media && $this->mediaIsUnused($media)) {
                $deletedMedia[] = $media;
                $media->delete();
            }
        }

        // 5. Category updates for existing saved photos
        //    Submitted as photo_categories_update[{photo_id}] = 'Category Name'
        foreach ((array) $request->input('photo_categories_update', []) as $photoId => $newCategory) {
            $newCategory = trim((string) $newCategory);
            if (! $newCategory) {
                continue;
            }
            $photo = $property->photos()->find($photoId);
            if ($photo) {
                $photo->update(['category' => $newCategory]);
            }
        }
    }

    /**
     * Persist the property's polymorphic SEO metadata inside the same transaction.
     */
    protected function saveSeo(Request $request, Property $property): void
    {
        $property->seo()->updateOrCreate([], [
            'meta_title' => $request->input('seo.meta_title'),
            'meta_description' => $request->input('seo.meta_description'),
            'open_graph' => $request->input('seo.open_graph'),
            'twitter' => $request->input('seo.twitter'),
            'canonical_url' => $request->input('seo.canonical_url'),
            'index_status' => $request->boolean('seo.index_status', true),
        ]);
    }

    /**
     * Delete files belonging to media rows removed by a committed gallery save.
     *
     * @param array<int, Media> $mediaItems
     */
    protected function deleteMediaFiles(array $mediaItems): void
    {
        foreach ($mediaItems as $media) {
            try {
                $media->deleteFile();
            } catch (\Throwable $e) {
                Log::warning('Failed to remove deleted property gallery file', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Remove files written during a failed database transaction.
     *
     * Existing media files are not included; only paths created by this request
     * are tracked and removed.
     *
     * @param array<int, string> $paths
     */
    protected function cleanupUploadedPaths(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            try {
                if (Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to clean up property gallery file', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * True when a media file is not referenced by any property photo or featured image.
     */
    protected function mediaIsUnused(Media $media): bool
    {
        $asPhoto = PropertyPhoto::where('media_id', $media->id)->exists();
        $asFeatured = Property::where('featured_image_id', $media->id)->exists();

        return ! $asPhoto && ! $asFeatured;
    }

    /**
     * Normalize JSON detail fields (required documents, nearby places) from the form.
     */
    protected function normalizeDetailData(Request $request): array
    {
        $docs = array_values(array_filter(array_map('trim', (array) $request->input('required_documents', []))));
        $places = [];

        foreach ((array) $request->input('nearby_places', []) as $place) {
            $name = trim((string) ($place['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $lat = ($place['lat'] ?? null) !== '' && ($place['lat'] ?? null) !== null
                ? (float) $place['lat'] : null;
            $lng = ($place['lng'] ?? null) !== '' && ($place['lng'] ?? null) !== null
                ? (float) $place['lng'] : null;

            // Preserve legacy distance_km if present; otherwise will be computed server-side on display
            $distanceKm = ($place['distance_km'] ?? null) !== '' && ($place['distance_km'] ?? null) !== null
                ? (float) $place['distance_km']
                : null;

            $places[] = [
                'name' => $name,
                'category' => $place['category'] ?? 'Others',
                'lat' => $lat,
                'lng' => $lng,
                'distance_km' => $distanceKm,
            ];
        }

        return [
            'required_documents' => $docs ?: null,
            'nearby_places' => $places ?: null,
        ];
    }

    /**
     * Calculate great-circle distance in meters using the Haversine formula.
     */
    protected function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371000; // meters
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Format a distance in meters to a human-readable string.
     *  < 1000 m → "850 m"
     * >= 1000 m → "2.2 km"
     */
    protected function formatDistance(float $meters): string
    {
        if ($meters < 1000) {
            return round($meters).' m';
        }

        return number_format($meters / 1000, 1).' km';
    }

    /**
     * Build unit_types / weekend_days / prices arrays from the form.
     */
    protected function buildPricingData(Request $request): array
    {
        $types = $request->input('unit_types', []);
        $types = array_values(array_intersect(array_keys(Property::UNIT_TYPES), (array) $types));

        $weekendDays = $request->input('weekend_days', []);
        $weekendDays = array_values(array_unique(array_map('intval', (array) $weekendDays)));

        $priceKeys = ['night_wd', 'night_we', 't3_wd', 't3_we', 't6_wd', 't6_we', 't9_wd', 't9_we', 't12_wd', 't12_we', 't24_wd', 't24_we', 'weekly', 'monthly'];

        $prices = [];
        foreach ($types as $type) {
            $typePrices = $request->input("prices.{$type}", []);
            foreach ($priceKeys as $key) {
                $value = $typePrices[$key] ?? null;
                if ($value !== null && $value !== '') {
                    $prices[$type][$key] = (float) $value;
                }
            }
        }

        return [
            'unit_types' => $types,
            'weekend_days' => $weekendDays ?: [6, 0],
            'prices' => $prices,
        ];
    }

    /**
     * Toggle featured status via AJAX.
     */
    public function toggleFeatured(Property $property)
    {
        $property->update(['is_featured' => ! $property->is_featured]);

        return response()->json([
            'success' => true,
            'is_featured' => $property->is_featured,
        ]);
    }

    /**
     * Bulk action on multiple properties.
     */
    public function bulkAction(Request $request)
    {
        $request->validate([
            'action' => 'required|in:publish,draft,feature,unfeature,delete',
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:properties,id',
        ]);

        $action = $request->input('action');
        $ids = $request->input('ids');
        $count = count($ids);

        switch ($action) {
            case 'publish':
                Property::whereIn('id', $ids)->update(['status' => 'published']);
                $message = "{$count} ".($count === 1 ? 'property' : 'properties').' published.';
                break;

            case 'draft':
                Property::whereIn('id', $ids)->update(['status' => 'draft']);
                $message = "{$count} ".($count === 1 ? 'property' : 'properties').' set to draft.';
                break;

            case 'feature':
                Property::whereIn('id', $ids)->update(['is_featured' => true]);
                $message = "{$count} ".($count === 1 ? 'property' : 'properties').' featured.';
                break;

            case 'unfeature':
                Property::whereIn('id', $ids)->update(['is_featured' => false]);
                $message = "{$count} ".($count === 1 ? 'property' : 'properties').' unfeatured.';
                break;

            case 'delete':
                Property::whereIn('id', $ids)->delete();
                $message = "{$count} ".($count === 1 ? 'property' : 'properties').' deleted.';
                break;

            default:
                return response()->json(['success' => false, 'message' => 'Unknown action.'], 422);
        }

        return response()->json(['success' => true, 'message' => $message]);
    }

    /**
     * Phase 5: Display the persistent Geoapify POIs for a property (admin only).
     *
     * Renders the same _nearby partial used inside the edit form, providing a
     * standalone view of the found POIs ordered nearest-first.
     */
    public function nearbyPlaces(Property $property)
    {
        $propertyPlaces = $property->propertyPlaces()
            ->with('place')
            ->orderBy('distance_m', 'asc')
            ->get();

        return view('admin.properties._nearby', compact('property', 'propertyPlaces'));
    }

    /**
     * Re-sync the persistent Geoapify POIs for a property (admin only).
     *
     * Runs the sync INLINE (FetchNearbyPlacesJob::dispatchSync) so the freshly
     * fetched POIs are persisted and re-rendered in the same request — the admin
     * never has to save again or reload to see the result. The job remains the
     * only caller of GeoapifyService, so no external API call can happen on a
     * page render.
     *
     * Responds with JSON (message + counts + per-group status + freshly rendered
     * POI table) when the admin form calls it via fetch(), so the edit page
     * updates in place instead of navigating away. Plain requests still get the
     * redirect-back + flash.
     */
    public function resyncNearbyPlaces(Request $request, Property $property)
    {
        // Require coordinates before any fetch can be meaningful.
        if ($property->latitude === null || $property->longitude === null) {
            return $this->resyncResponse(
                $request,
                $property,
                false,
                __('Property must have coordinates set before syncing POI.'),
                'missing_coordinates'
            );
        }

        // Require the Geoapify API key to be configured (Settings → Integrations).
        if (! GeoapifyService::isConfigured()) {
            return $this->resyncResponse(
                $request,
                $property,
                false,
                __('Geoapify API key is not configured. Add it in Settings → Integrations.'),
                'missing_api_key'
            );
        }

        // Force a fresh fetch by clearing the cached payload for this property,
        // and clear any previous sync result so the outcome we read back below
        // can only come from THIS run.
        Cache::forget("geoapify_places_{$property->id}");
        Cache::forget(FetchNearbyPlacesJob::resultCacheKey($property->id));

        try {
            FetchNearbyPlacesJob::dispatchSync($property);
        } catch (\Throwable $e) {
            // A database or unexpected provider failure must never surface as a
            // 500: log the detail and report a short, actionable message instead.
            Log::error('POI sync failed for property '.$property->id.': '.$e->getMessage());

            return $this->resyncResponse(
                $request,
                $property,
                false,
                __('Unable to synchronize nearby places. Please check your Geoapify API key and try again.'),
                'failed'
            );
        }

        // dispatchSync runs the job in-process, but Laravel discards the job's
        // return value — the job therefore caches its structured result, which is
        // read back here. A null result means the job never ran (Queue::fake in
        // tests, or a non-sync queue connection): fall back to the "queued"
        // message and let the re-rendered table show the persisted rows.
        $result = Cache::get(FetchNearbyPlacesJob::resultCacheKey($property->id));

        if (! is_array($result)) {
            return $this->resyncResponse(
                $request,
                $property,
                true,
                __('POI sync queued successfully.'),
                null
            );
        }

        return $this->resyncResponse(
            $request,
            $property,
            $this->isSyncSuccessful($result),
            $this->syncMessage($result),
            $result['reason'] ?? null,
            $result
        );
    }

    /**
     * Whether a sync result should be presented as a success.
     *
     * A partial sync (some groups failed, others persisted) counts as successful
     * but is flagged separately so the UI never claims total success.
     *
     * @param  array<string, mixed>  $result
     */
    protected function isSyncSuccessful(array $result): bool
    {
        $reason = $result['reason'] ?? null;

        if ($reason === 'partial') {
            return true;
        }

        return (bool) ($result['success'] ?? false);
    }

    /**
     * Build the admin-facing message for a sync result.
     *
     * Raw provider errors are never surfaced: each failure reason maps to a
     * short, actionable sentence.
     *
     * @param  array<string, mixed>  $result
     */
    protected function syncMessage(array $result): string
    {
        $reason = $result['reason'] ?? null;
        $synced = (int) ($result['synced'] ?? 0);
        $new = (int) ($result['new'] ?? 0);

        switch ($reason) {
            case 'missing_coordinates':
                return __('Property must have coordinates set before syncing POI.');

            case 'missing_api_key':
                return __('Geoapify API key is not configured. Add it in Settings → Integrations.');

            case 'busy':
                return __('A POI synchronization is already running for this property. Please wait a moment.');

            case 'route_failed':
                return __('Unable to calculate walking times. Please check your Geoapify API key and try again.');

            case 'partial':
                return __(':count nearby places synchronized. Failed category: :categories.', [
                    'count' => $synced,
                    'categories' => implode(', ', $this->failedCategoryLabels($result)),
                ]);
        }

        if ($synced === 0) {
            return __('No nearby places found within a 15-minute walk of this property.');
        }

        return __(':count nearby places synchronized (:new newly discovered).', [
            'count' => $synced,
            'new' => $new,
        ]);
    }

    /**
     * Display labels of the place categories that failed during a sync.
     *
     * @param  array<string, mixed>  $result
     * @return array<int, string>
     */
    protected function failedCategoryLabels(array $result): array
    {
        $categories = $result['categories'] ?? [];

        if (! is_array($categories)) {
            return [];
        }

        return array_map(
            fn (string $slug): string => PlaceCategory::labelForSlug($slug),
            array_keys(array_filter(
                $categories,
                fn ($status): bool => is_array($status) && ($status['status'] ?? null) !== 'ok'
            ))
        );
    }

    /**
     * Build the resync response: JSON for fetch()/XHR callers, redirect-back otherwise.
     *
     * The JSON payload carries the re-rendered POI table so the caller can swap
     * it into the edit form without a page navigation. The sync runs inline, so
     * the table reflects the rows that were just persisted.
     *
     * @param  array<string, mixed>|null  $result  Structured sync result, when available
     */
    protected function resyncResponse(
        Request $request,
        Property $property,
        bool $success,
        string $message,
        ?string $reason = null,
        ?array $result = null
    ) {
        if (! $request->expectsJson() && ! $request->ajax()) {
            return back()->with($success ? 'success' : 'error', $message);
        }

        $propertyPlaces = collect();

        if (Schema::hasTable('property_places')) {
            $propertyPlaces = $property->propertyPlaces()
                ->with('place')
                ->orderBy('distance_m', 'asc')
                ->get();
        }

        return response()->json([
            'success' => $success,
            'partial' => ($reason ?? null) === 'partial',
            'reason' => $reason,
            'message' => $message,
            'count' => $propertyPlaces->count(),
            'budgets' => is_array($result['budgets'] ?? null) ? $result['budgets'] : [],
            'categories' => is_array($result['categories'] ?? null) ? $result['categories'] : [],
            'html' => view('admin.properties._nearby-table', [
                'propertyPlaces' => $propertyPlaces,
            ])->render(),
        ], $success ? 200 : 422);
    }

    /**
     * Remove the specified property.
     */
    public function destroy(Property $property)
    {
        try {
            $property->delete();

            return redirect()
                ->route('admin.properties.index')
                ->with('success', 'Property deleted successfully.');
        } catch (\Exception $e) {
            return back()
                ->with('error', 'Failed to delete property: '.$e->getMessage());
        }
    }
}
