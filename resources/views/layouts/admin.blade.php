<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <meta name="unsaved-warning" content="{{ __('admin.unsaved_warning') }}">

    <title>{{ config('app.name', 'Laravel') }} - Admin Panel</title>

    @php
        $adminEnableDark = \App\Services\SettingsService::get('enable_dark_mode', false);
        $adminSiteLogo = \App\Services\SettingsService::get('site_logo', '');
        $adminSiteFavicon = \App\Services\SettingsService::get('site_favicon', '');
    @endphp

    @if($adminSiteFavicon)
        <link rel="icon" href="{{ asset('storage/' . $adminSiteFavicon) }}">
    @endif

    <!-- Apply dark mode before first paint (no flash) -->
    <script>
        (function () {
            var stored = localStorage.getItem('admin.theme');
            var dark = stored ? stored === 'dark' : {{ $adminEnableDark ? 'true' : 'false' }};
            if (dark) document.documentElement.classList.add('dark');
        })();
    </script>

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

    <!-- Font Awesome 6 (free) — loaded async so CDN slowness doesn't block render -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css"></noscript>

    <!-- Lucide Icons (MIT) — pinned version + defer (non-blocking) -->
    <script src="https://unpkg.com/lucide@1.42.0/dist/umd/lucide.min.js" defer></script>

    <!-- Quill 2 WYSIWYG (free, MIT) — loaded async -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css"></noscript>

    <!-- Scripts -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    @stack('head')
</head>
<body class="font-sans antialiased bg-gray-100 dark:bg-gray-950">
    @stack('body_start')

    <!-- Skip to content -->
    <a href="#main-content" class="sr-only focus:not-sr-only focus:absolute focus:top-4 focus:left-4 focus:z-50 focus:bg-blue-600 focus:text-white focus:px-4 focus:py-2 focus:rounded focus:outline-none focus:ring-2 focus:ring-blue-400">
        Skip to content
    </a>

    <div x-data="{ sidebarOpen: false, sidebarCollapsed: localStorage.getItem('admin.sidebar') === 'collapsed', dark: document.documentElement.classList.contains('dark') }"
         x-init="$watch('sidebarCollapsed', v => localStorage.setItem('admin.sidebar', v ? 'collapsed' : 'expanded'));
                 $watch('dark', v => { document.documentElement.classList.toggle('dark', v); localStorage.setItem('admin.theme', v ? 'dark' : 'light'); })"
         class="h-screen lg:flex overflow-hidden">
        <!-- Sidebar -->
        <aside :class="[sidebarOpen ? 'translate-x-0' : '-translate-x-full', sidebarCollapsed ? 'lg:w-20' : 'lg:w-64']"
               :data-collapsed="sidebarCollapsed"
               class="fixed inset-y-0 left-0 z-50 w-64 bg-gray-800 transform transition-all duration-300 ease-in-out lg:translate-x-0 lg:sticky lg:top-0 lg:inset-0 lg:h-screen lg:shrink-0 flex flex-col overflow-y-auto overflow-x-hidden">
            <div class="flex items-center justify-between h-16 px-4 bg-gray-900 shrink-0">
                <a href="{{ route('dashboard') }}" class="flex items-center gap-2 overflow-hidden min-w-0"
                   :class="sidebarCollapsed ? 'lg:justify-center' : ''">
                    @if($adminSiteLogo)
                        <img src="{{ asset('storage/' . $adminSiteLogo) }}" alt="Logo"
                             class="h-8 w-auto max-w-[9rem] shrink-0 object-contain dark:brightness-0 dark:invert" :class="sidebarCollapsed ? 'lg:hidden' : ''">
                    @else
                        <i data-lucide="building-2" class="w-6 h-6 text-blue-400 shrink-0"></i>
                    @endif
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''" class="truncate text-white text-lg font-bold"></span>
                </a>
                <div class="flex items-center gap-1">
                    <!-- Collapse toggle (desktop) -->
                    <button @click="sidebarCollapsed = !sidebarCollapsed" class="hidden lg:inline-flex text-gray-400 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 rounded-md p-1.5 transition" aria-label="Toggle sidebar" :title="sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'">
                        <svg class="w-5 h-5 transition-transform duration-300" :class="sidebarCollapsed ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"></path>
                        </svg>
                    </button>
                    <!-- Close (mobile) -->
                    <button @click="sidebarOpen = false" class="text-gray-400 hover:text-white lg:hidden focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 rounded-md p-1.5" aria-label="Close sidebar">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Navigation -->
            <nav class="py-4 flex-1 overflow-y-auto" role="navigation" aria-label="Sidebar navigation">
                <!-- Dashboard -->
                <a href="{{ route('dashboard') }}"
                   data-sidebar-tooltip="Dashboard"
                   title="Dashboard"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('dashboard') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-gauge-high w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Dashboard</span>
                </a>

                <!-- CMS Section -->
                <p class="px-4 pt-5 pb-2 text-xs font-semibold text-gray-400 uppercase" :class="sidebarCollapsed ? 'lg:hidden' : ''">Content</p>

                <a href="{{ route('admin.pages.index') }}"
                   data-sidebar-tooltip="Pages"
                   title="Pages"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.pages.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-regular fa-file-lines w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Pages</span>
                </a>

                <a href="{{ route('admin.blocks.index') }}"
                   data-sidebar-tooltip="Blocks"
                   title="Blocks"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.blocks.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-cubes w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Blocks</span>
                </a>

                <a href="{{ route('admin.media.index') }}"
                   data-sidebar-tooltip="Media"
                   title="Media"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.media.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-regular fa-images w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Media</span>
                </a>

                <a href="{{ route('admin.navigations.index') }}"
                   data-sidebar-tooltip="Navigation"
                   title="Navigation"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.navigations.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-bars-staggered w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Navigation</span>
                </a>

                <a href="{{ route('admin.properties.index') }}"
                   data-sidebar-tooltip="Properties"
                   title="Properties"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.properties.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-building w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Properties</span>
                </a>

                <a href="{{ route('admin.amenities.index') }}"
                   data-sidebar-tooltip="Amenities"
                   title="Amenities"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.amenities.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-spa w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Amenities</span>
                </a>

                <!-- Blog Section -->
                <p class="px-4 pt-5 pb-2 text-xs font-semibold text-gray-400 uppercase" :class="sidebarCollapsed ? 'lg:hidden' : ''">Blog</p>

                <a href="{{ route('admin.posts.index') }}"
                   data-sidebar-tooltip="Posts"
                   title="Posts"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.posts.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-regular fa-newspaper w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Posts</span>
                </a>

                <a href="{{ route('admin.categories.index') }}"
                   data-sidebar-tooltip="Categories"
                   title="Categories"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.categories.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-folder-tree w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Categories</span>
                </a>

                <a href="{{ route('admin.tags.index') }}"
                   data-sidebar-tooltip="Tags"
                   title="Tags"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.tags.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-tags w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Tags</span>
                </a>

                <!-- Bookings -->
                <p class="px-4 pt-5 pb-2 text-xs font-semibold text-gray-400 uppercase" :class="sidebarCollapsed ? 'lg:hidden' : ''">Booking</p>

                <a href="{{ route('admin.bookings.index') }}"
                   data-sidebar-tooltip="Bookings"
                   title="Bookings"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.bookings.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-regular fa-calendar-check w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Bookings</span>
                </a>

                <a href="{{ route('admin.vouchers.index') }}"
                   data-sidebar-tooltip="Voucher"
                   title="Voucher"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.vouchers.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-ticket w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Voucher</span>
                </a>

                {{-- Promo Rates are managed inside each property's edit screen; use the valid properties index route. --}}
                <a href="{{ route('admin.properties.index') }}"
                   data-sidebar-tooltip="Promo Rates"
                   title="Promo Rates"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.properties.promos.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-percent w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Promo Rates</span>
                </a>

                <!-- Users -->
                <a href="{{ route('admin.users.index') }}"
                   data-sidebar-tooltip="Users"
                   title="Users"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.users.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-users w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Users</span>
                </a>

                <!-- System Section -->
                <p class="px-4 pt-5 pb-2 text-xs font-semibold text-gray-400 uppercase" :class="sidebarCollapsed ? 'lg:hidden' : ''">System</p>

                <a href="{{ route('admin.languages.index') }}"
                   data-sidebar-tooltip="Bahasa"
                   title="Bahasa"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.languages.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-language w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Bahasa</span>
                </a>

                <a href="{{ route('admin.currency-rates.index') }}"
                   data-sidebar-tooltip="Kurs"
                   title="Kurs"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.currency-rates.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-money-bill-transfer w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Kurs</span>
                </a>

                <a href="{{ route('admin.slug-settings.index') }}"
                   data-sidebar-tooltip="Slug & Path"
                   title="Slug & Path"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.slug-settings.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-link w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Slug & Path</span>
                </a>

                <a href="{{ route('admin.redirects.index') }}"
                   data-sidebar-tooltip="Redirects"
                   title="Redirects"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.redirects.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-arrow-right-arrow-left w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Redirects</span>
                </a>

                <a href="{{ route('admin.backup.index') }}"
                   data-sidebar-tooltip="Backup & Restore"
                   title="Backup & Restore"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.backup.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-database w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Backup &amp; Restore</span>
                </a>

                <a href="{{ route('admin.settings.index') }}"
                   data-sidebar-tooltip="Settings"
                   title="Settings"
                   :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''"
                   class="sidebar-tooltip-link flex items-center w-full px-4 py-3 text-gray-300 hover:bg-gray-700 hover:text-white rounded-none transition {{ request()->routeIs('admin.settings.*') ? 'bg-gray-700 text-white border-l-2 border-blue-500' : '' }}">
                    <i class="fa-solid fa-gear w-5 mr-3 text-center shrink-0" :class="sidebarCollapsed ? 'lg:mr-0' : ''"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Settings</span>
                </a>
            </nav>
        </aside>

        <!-- Main Content Area -->
        <div class="lg:flex-1 flex flex-col min-w-0 h-screen overflow-y-auto">
            <!-- Header -->
            <header class="bg-white shadow-sm sticky top-0 z-40 dark:bg-gray-900 dark:border-b dark:border-gray-800">
                <div class="flex items-center justify-between h-16 px-4 sm:px-6 lg:px-8">
                    <!-- Mobile menu button -->
                    <button @click="sidebarOpen = true" class="text-gray-500 hover:text-gray-700 lg:hidden focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 rounded-md p-1 dark:text-gray-300 dark:hover:text-white" aria-label="Open sidebar menu">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>

                    <!-- Page Title -->
                    <h1 class="text-xl font-semibold text-gray-800 dark:text-gray-100">
                        @yield('page-title', 'Admin Panel')
                    </h1>

                    @php
                        $gitUpdateState = \Illuminate\Support\Facades\Cache::get(
                            \App\Console\Commands\CheckForGitUpdates::CACHE_KEY
                        );
                        $gitUpdateAvailable = ($gitUpdateState['available'] ?? false) === true;
                        $gitUpdateCount     = (int) ($gitUpdateState['commits_behind'] ?? 0);

                        // Header profile chip: photo when the user uploaded one, initials otherwise.
                        $authUser     = Auth::user();
                        $authRoleName = $authUser?->roles->first()?->name;
                    @endphp

                    <div class="flex items-center space-x-3">
                        @include('admin.partials.global-search')

                        <!-- View Website button -->
                        <a href="{{ url('/') }}" target="_blank" rel="noopener"
                           class="p-2 rounded-md text-gray-500 hover:text-gray-700 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:text-gray-300 dark:hover:text-white dark:hover:bg-gray-800 transition"
                           aria-label="View Website" title="View Website">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/>
                            </svg>
                        </a>

                        <!-- Calendar Button -->
                        <button @click="$dispatch('open-modal', 'calendar-modal')"
                                class="p-2 rounded-md text-gray-500 hover:text-gray-700 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:text-gray-300 dark:hover:text-white dark:hover:bg-gray-800 transition"
                                aria-label="{{ __('admin.calendar') }}" title="{{ __('admin.calendar') }}">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                        </button>

                        {{-- ===== Git Update Badge =====
                             Shown ONLY when the cached check reports updates available.
                             Read path: one Cache::get() per page render — no git, no network.
                             Turbo Drive: server-rendered, so it refreshes on every navigation.
                             Accessibility: text label + aria-label + focus ring + reduced-motion guard.
                        --}}
                        @if($gitUpdateAvailable)
                            <a href="{{ route('admin.settings.index', ['group' => 'version_control']) }}"
                               data-testid="git-update-badge"
                               class="relative inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-amber-500 hover:bg-amber-400 dark:bg-amber-600 dark:hover:bg-amber-500 text-white text-xs font-semibold shadow-sm focus:outline-none focus:ring-2 focus:ring-amber-400 focus:ring-offset-2 transition"
                               aria-label="{{ __('git.update_badge_aria', ['count' => $gitUpdateCount]) }}"
                               title="{{ __('git.update_badge_aria', ['count' => $gitUpdateCount]) }}">
                                {{-- Animated ping dot — gated behind motion-safe: so
                                     prefers-reduced-motion users get no animation. --}}
                                <span class="relative flex h-2 w-2 shrink-0" aria-hidden="true">
                                    <span class="motion-safe:animate-ping absolute inline-flex h-full w-full rounded-full bg-white opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-2 w-2 bg-white"></span>
                                </span>
                                <span>{{ __('git.update_badge_label', ['count' => $gitUpdateCount]) }}</span>
                            </a>
                        @endif

                        {{-- Clear Cache moved into the profile dropdown (icon-only row). --}}

                        <!-- Language Switcher -->
                        {{-- @php
                            $activeLanguages = \App\Models\Language::active();
                            $currentLocale   = app()->getLocale();
                            $currentLang     = $activeLanguages->firstWhere('code', $currentLocale) ?? $activeLanguages->first();
                        @endphp --}}
                        {{-- @if($activeLanguages->count() > 1)
                        <div x-data="{ langOpen: false }" class="relative">
                            <button @click="langOpen = !langOpen"
                                    class="flex items-center gap-1 px-2 py-1.5 rounded-md text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800 text-sm transition"
                                    title="Ganti Bahasa">
                                <span class="text-base leading-none">{{ $currentLang->flag ?? strtoupper($currentLocale) }}</span>
                                <svg class="w-3 h-3 opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                            </button>
                            <div x-show="langOpen" @click.away="langOpen = false"
                                 x-transition
                                 class="absolute right-0 mt-1 w-44 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-lg shadow-lg z-50 py-1"
                                 style="display:none">
                                @foreach($activeLanguages as $lang)
                                <form method="POST" action="{{ route('admin.set-locale') }}">
                                    @csrf
                                    <input type="hidden" name="locale" value="{{ $lang->code }}">
                                    <button type="submit"
                                            class="flex items-center gap-2 w-full px-3 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 transition
                                                   {{ $lang->code === $currentLocale ? 'font-semibold bg-blue-50 dark:bg-blue-900/30' : '' }}">
                                        <span class="text-base leading-none">{{ $lang->flag ?? '' }}</span>
                                        <span>{{ $lang->native_name }}</span>
                                    </button>
                                </form>
                                @endforeach
                            </div>
                        </div>
                        @endif --}}

                        {{-- ===== Profile Dropdown =====
                             Trigger is the avatar: the uploaded photo when present, otherwise
                             the user's initials. Menu order: name + role, profile, logout, then
                             an icon-only utility row (clear cache | dark-mode toggle).
                             `dark` lives on the page-root x-data, so the nested component here
                             still mutates the same state the pre-paint script reads.
                        --}}
                        <div x-data="{ dropdownOpen: false, cacheClearing: false }" class="relative">
                            <button @click="dropdownOpen = !dropdownOpen"
                                    data-testid="profile-menu-trigger"
                                    class="flex items-center rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 transition"
                                    aria-label="{{ __('admin.user_menu') }}"
                                    :aria-expanded="dropdownOpen"
                                    :title="'{{ $authUser?->name }}'">
                                @if($authUser?->avatar)
                                    <img src="{{ $authUser->avatarUrl(80) }}"
                                         alt="{{ $authUser->name }}"
                                         class="w-9 h-9 rounded-full object-cover ring-1 ring-gray-200 dark:ring-gray-700">
                                @else
                                    <span class="w-9 h-9 rounded-full bg-blue-600 text-white text-sm font-semibold inline-flex items-center justify-center select-none"
                                          aria-hidden="true">{{ $authUser?->initials() }}</span>
                                @endif
                            </button>

                            <div x-show="dropdownOpen"
                                 @click.away="dropdownOpen = false"
                                 @keydown.escape.window="dropdownOpen = false"
                                 x-transition:enter="transition ease-out duration-100"
                                 x-transition:enter-start="transform opacity-0 scale-95"
                                 x-transition:enter-end="transform opacity-100 scale-100"
                                 x-transition:leave="transition ease-in duration-75"
                                 x-transition:leave-start="transform opacity-100 scale-100"
                                 x-transition:leave-end="transform opacity-0 scale-95"
                                 class="absolute right-0 mt-2 w-56 bg-white rounded-md shadow-lg py-1 ring-1 ring-black ring-opacity-5 dark:bg-gray-800 dark:ring-gray-700"
                                 style="display: none;">
                                {{-- Identity --}}
                                <div class="px-4 py-3 border-b border-gray-100 dark:border-gray-700">
                                    <p class="text-sm font-semibold text-gray-800 truncate dark:text-gray-100">{{ $authUser?->name }}</p>
                                    <p class="text-xs text-gray-500 truncate dark:text-gray-400">{{ $authRoleName ?? __('admin.no_role') }}</p>
                                </div>

                                <a href="{{ route('profile.edit') }}" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700">{{ __('admin.profile') }}</a>
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button type="submit" class="block w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700">
                                        {{ __('admin.logout') }}
                                    </button>
                                </form>

                                {{-- Icon-only utilities --}}
                                <div class="mt-1 pt-1 border-t border-gray-100 dark:border-gray-700 flex items-center justify-center gap-2">
                                    <button @click="
                                        cacheClearing = true;
                                        fetch('{{ route('admin.clear-cache') }}', {
                                            method: 'POST',
                                            headers: {
                                                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                                                'Accept': 'application/json'
                                            }
                                        })
                                        .then(r => r.json())
                                        .then(d => {
                                            cacheClearing = false;
                                            if (d.success) window.toast(d.message, 'success');
                                            else window.toast(d.message || '{{ __('admin.clear_cache_failed') }}', 'error');
                                        })
                                        .catch(() => { cacheClearing = false; window.toast('{{ __('admin.clear_cache_failed') }}', 'error'); })"
                                        :disabled="cacheClearing"
                                        data-testid="clear-cache-button"
                                        class="p-2 rounded-md text-gray-500 hover:text-gray-700 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:text-gray-300 dark:hover:text-white dark:hover:bg-gray-700 transition disabled:opacity-50"
                                        aria-label="{{ __('admin.clear_cache') }}" title="{{ __('admin.clear_cache') }}">
                                        <svg x-show="!cacheClearing" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 20l5-5m0 0l3.5-3.5M9 15l-2-2m2 2l2 2m-4.5-4.5L13 5.5a2.121 2.121 0 013 3L8.5 16m-4.5 4h6"/>
                                        </svg>
                                        <svg x-show="cacheClearing" x-cloak class="w-5 h-5 animate-spin" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                                        </svg>
                                    </button>

                                    <button @click="dark = !dark"
                                            data-testid="dark-mode-toggle"
                                            class="p-2 rounded-md text-gray-500 hover:text-gray-700 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:text-gray-300 dark:hover:text-white dark:hover:bg-gray-700 transition"
                                            aria-label="{{ __('admin.toggle_dark_mode') }}"
                                            :title="dark ? '{{ __('admin.light_mode') }}' : '{{ __('admin.dark_mode') }}'">
                                        <svg x-show="!dark" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                                        <svg x-show="dark" class="w-5 h-5" style="display: none;" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </header>


            <!-- Main Content -->
            <main id="main-content" class="flex-1 w-full px-4 sm:px-6 lg:px-8 py-6" role="main">
                @yield('content')
            </main>

            @include('admin.partials.confirm-dialog')

            <!-- ─── Toast Notification Container (Task 2) ──────────────────────── -->
            <div id="toast-container"
                 x-data="toastManager()"
                 x-init="init()"
                 class="fixed bottom-6 right-6 z-[9999] flex flex-col-reverse gap-3 pointer-events-none"
                 aria-live="polite"
                 aria-atomic="false">
                <template x-for="toast in toasts" :key="toast.id">
                    <div x-show="toast.visible"
                         x-transition:enter="transition ease-out duration-300"
                         x-transition:enter-start="opacity-0 translate-y-4"
                         x-transition:enter-end="opacity-100 translate-y-0"
                         x-transition:leave="transition ease-in duration-200"
                         x-transition:leave-start="opacity-100 translate-y-0"
                         x-transition:leave-end="opacity-0 translate-y-4"
                         :class="{
                             'bg-green-600 text-white': toast.type === 'success',
                             'bg-red-600 text-white': toast.type === 'error',
                             'bg-yellow-500 text-white': toast.type === 'warning',
                             'bg-blue-600 text-white': toast.type === 'info'
                         }"
                         class="pointer-events-auto flex items-start gap-3 min-w-[280px] max-w-sm px-4 py-3 rounded-lg shadow-xl">
                        <!-- Icon -->
                        {{-- Alpine's x-if/x-for clone `template.content.firstElementChild`.
                             A bare text node (a raw emoji) has NO element child, so the
                             clone was `null` and Alpine threw
                             "Cannot set properties of null (setting '_x_dataStack')"
                             the first time any toast rendered — which killed every
                             Alpine component on the page. Each template must wrap its
                             content in a single root ELEMENT. --}}
                        <span class="shrink-0 mt-0.5">
                            <template x-if="toast.type === 'success'"><svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></template>
                            <template x-if="toast.type === 'error'"><svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></template>
                            <template x-if="toast.type === 'warning'"><svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4.5c-.77-.833-2.694-.833-3.464 0L3.34 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg></template>
                            <template x-if="toast.type === 'info'"><svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></template>
                        </span>
                        <span class="flex-1 text-sm font-medium leading-snug" x-text="toast.message"></span>
                        <button @click="remove(toast.id)"
                                class="shrink-0 ml-1 opacity-75 hover:opacity-100 focus:outline-none"
                                aria-label="Dismiss">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>
                </template>
            </div>

            <!-- Toast bootstrap: expose window.toast(), auto-show flash messages -->
            <script>
            function toastManager() {
                return {
                    toasts: [],
                    _counter: 0,
                    init() {
                        // Expose global window.toast(message, type) function
                        window.toast = (message, type = 'info') => this.add(message, type);

                        // Auto-show Laravel flash session messages
                        @if(session('success'))
                            this.$nextTick(() => this.add(@json(session('success')), 'success'));
                        @endif
                        @if(session('error'))
                            this.$nextTick(() => this.add(@json(session('error')), 'error'));
                        @endif
                        @if(session('warning'))
                            this.$nextTick(() => this.add(@json(session('warning')), 'warning'));
                        @endif
                        @if(session('info'))
                            this.$nextTick(() => this.add(@json(session('info')), 'info'));
                        @endif
                        @if($errors->any() && !session('error'))
                            this.$nextTick(() => this.add(@json($errors->first()), 'error'));
                        @endif
                    },
                    add(message, type = 'info') {
                        const id = ++this._counter;
                        this.toasts.push({ id, message, type, visible: true });
                        setTimeout(() => this.remove(id), 4000);
                    },
                    remove(id) {
                        const t = this.toasts.find(t => t.id === id);
                        if (t) {
                            t.visible = false;
                            setTimeout(() => {
                                this.toasts = this.toasts.filter(t => t.id !== id);
                            }, 300);
                        }
                    }
                };
            }
            </script>

            <!-- Footer -->
            <footer class="bg-white border-t border-gray-200 py-4 px-4 sm:px-6 lg:px-8 dark:bg-gray-900 dark:border-gray-800">
                <div class="flex flex-col sm:flex-row items-center justify-between gap-2 text-sm text-gray-600 dark:text-gray-400">
                    <p>&copy; {{ date('Y') }} {{ config('app.name') }}. All rights reserved.</p>
                    <x-powered-by class="inline-flex flex-wrap items-center gap-1 text-gray-600 dark:text-gray-400"
                                  link-class="font-medium text-gray-700 underline underline-offset-2 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white transition" />
                </div>
            </footer>
        </div>

        <!-- Mobile Sidebar Overlay -->
        <div x-show="sidebarOpen"
             @click="sidebarOpen = false"
             x-transition:enter="transition-opacity ease-linear duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition-opacity ease-linear duration-300"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             class="fixed inset-0 bg-gray-900 bg-opacity-50 z-40 lg:hidden"
             style="display: none;">
        </div>

        <!-- Calendar Modal -->
        <x-modal name="calendar-modal" maxWidth="lg">
            <div x-data="calendarModal()" x-init="init()">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-lg font-semibold text-gray-800 dark:text-white">{{ __('holiday.title') }}</h3>
                        <button @click="$dispatch('close-modal', 'calendar-modal')"
                                class="p-1 rounded-md text-gray-500 hover:text-gray-700 hover:bg-gray-100 dark:text-gray-400 dark:hover:text-white dark:hover:bg-gray-700 transition"
                                aria-label="Close">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>
                    <div id="calendar-modal-content" class="min-h-[300px]">
                        <div class="flex items-center justify-center py-8">
                            <svg class="animate-spin h-8 w-8 text-blue-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                        </div>
                    </div>
                </div>
            </div>
        </x-modal>
    </div>

    <!-- Quill WYSIWYG: auto-init on any textarea with .wysiwyg -->
    <script src="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (typeof Quill === 'undefined') return;
            document.querySelectorAll('textarea.wysiwyg').forEach(function (ta) {
                var holder = document.createElement('div');
                holder.classList.add('wysiwyg-container', 'bg-white', 'rounded-md', 'border', 'border-gray-300');
                ta.parentNode.insertBefore(holder, ta);
                var form = ta.closest('form');

                var quill = new Quill(holder, {
                    theme: 'snow',
                    placeholder: 'Tulis konten di sini...'
                });

                // Load existing HTML content
                if (ta.value) {
                    try {
                        quill.clipboard.dangerouslyPasteHTML(0, ta.value);
                    } catch (e) { /* keep empty */ }
                }

                // Keep hidden textarea in sync. getSemanticHTML() (Quill 2)
                // emits clean <h2>/<ul>/<ol> markup; root.innerHTML would leak
                // Quill's internal list markup (li[data-list] + ql-ui spans)
                // that the sanitizer strips, losing bullet/ordered semantics.
                function sync() {
                    ta.value = typeof quill.getSemanticHTML === 'function'
                        ? quill.getSemanticHTML()
                        : quill.root.innerHTML;
                }
                quill.on('text-change', sync);
                if (form) form.addEventListener('submit', sync);
                ta.style.display = 'none';
            });
        });
    </script>

    <!-- Scroll to top (managed by app.js initScrollTop) -->
    <button data-scroll-top
            class="hidden fixed bottom-6 right-6 z-50 w-11 h-11 rounded-full shadow-lg items-center justify-center text-white hover:opacity-90 transition bg-blue-600"
            aria-label="Scroll to top">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"/></svg>
    </button>

    <!-- Calendar Modal JavaScript -->
    <script>
        function calendarModal() {
            return {
                currentMonth: null,
                loading: false,
                init() {
                    // Listen for modal open event
                    window.addEventListener('open-modal', (e) => {
                        if (e.detail === 'calendar-modal') {
                            this.loadCalendar();
                        }
                    });

                    // Listen for calendar navigation events from AJAX partial
                    window.addEventListener('calendar-navigate', (e) => {
                        if (e.detail) {
                            this.loadCalendar(e.detail);
                        }
                    });
                },
                async loadCalendar(month = null) {
                    this.loading = true;
                    const contentEl = document.getElementById('calendar-modal-content');
                    if (!contentEl) return;

                    const url = new URL('{{ route('admin.dashboard.calendar') }}', window.location.origin);
                    if (month) {
                        url.searchParams.set('month', month);
                    }

                    try {
                        const response = await fetch(url, {
                            headers: {
                                'Accept': 'text/html',
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        });
                        if (!response.ok) throw new Error('Failed to load calendar');
                        const html = await response.text();
                        contentEl.innerHTML = html;
                        this.currentMonth = month;
                        this.loading = false;
                    } catch (error) {
                        console.error('Calendar load error:', error);
                        contentEl.innerHTML = '<div class="text-center py-8 text-red-600">Gagal memuat kalender</div>';
                        this.loading = false;
                    }
                },
                navigateMonth(month) {
                    this.loadCalendar(month);
                }
            };
        }
    </script>

    @stack('scripts')

    <script>
        // Lucide is deferred now — run after the deferred script has executed.
        document.addEventListener('DOMContentLoaded', function () {
            if (typeof lucide !== 'undefined') lucide.createIcons();
        });
    </script>
</body>
</html>
