{{-- Pencarian global admin (Ctrl+K / Cmd+K) --}}
<div x-data="adminGlobalSearch()" x-init="init()">
    <button type="button" @click="openSearch()"
            class="hidden items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-500 transition hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 sm:inline-flex"
            aria-label="Pencarian global (Ctrl+K)">
        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
        <span>Cari…</span>
        <kbd class="rounded border border-gray-300 px-1 text-[11px] dark:border-gray-600">Ctrl K</kbd>
    </button>
    <button type="button" @click="openSearch()"
            class="p-2 rounded-md text-gray-500 hover:text-gray-700 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:text-gray-300 dark:hover:text-white dark:hover:bg-gray-800 transition sm:hidden"
            aria-label="Pencarian global">
        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
    </button>

    <div x-show="open" x-cloak class="fixed inset-0 z-[9998] flex items-start justify-center px-4 pt-[10vh]"
         role="dialog" aria-modal="true" aria-label="Pencarian global admin">
        <div class="absolute inset-0 bg-gray-900/50" @click="close()"></div>
        <div class="relative w-full max-w-xl overflow-hidden rounded-xl bg-white shadow-2xl dark:bg-gray-800">
            <div class="flex items-center gap-3 border-b border-gray-100 px-4 dark:border-gray-700">
                <svg class="h-5 w-5 shrink-0 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
                <input x-ref="input" x-model="query" @input.debounce.250ms="search()"
                       @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)"
                       @keydown.enter.prevent="choose()" @keydown.escape.prevent="close()"
                       type="text" autocomplete="off"
                       placeholder="Cari properti, post, halaman, booking, menu…"
                       class="w-full border-0 bg-transparent py-3.5 text-sm text-gray-900 placeholder-gray-400 focus:ring-0 dark:text-white">
                <span x-show="loading" class="shrink-0 text-xs text-gray-400">Mencari…</span>
            </div>

            <ul x-show="results.length" class="max-h-[50vh] overflow-y-auto py-2" role="listbox">
                <template x-for="(result, index) in results" :key="result.type + result.url">
                    <li>
                        <a :href="result.url" @mouseenter="selected = index"
                           :class="selected === index ? 'bg-blue-50 dark:bg-blue-900/30' : ''"
                           class="flex items-center gap-3 px-4 py-2.5" role="option" :aria-selected="selected === index">
                            <span class="w-20 shrink-0 rounded-full bg-gray-100 px-2 py-0.5 text-center text-[11px] font-semibold text-gray-600 dark:bg-gray-700 dark:text-gray-300" x-text="result.type"></span>
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-medium text-gray-800 dark:text-gray-100" x-text="result.label"></span>
                                <span class="block truncate text-xs text-gray-500 dark:text-gray-400" x-text="result.sublabel"></span>
                            </span>
                        </a>
                    </li>
                </template>
            </ul>
            <p x-show="!loading && query.trim().length >= 2 && !results.length" class="px-4 py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                Tidak ada hasil untuk pencarian ini.
            </p>
            <p x-show="query.trim().length < 2" class="px-4 py-4 text-xs text-gray-400">
                Ketik minimal 2 huruf. Gunakan ↑ ↓ lalu Enter, Esc untuk menutup.
            </p>
        </div>
    </div>
</div>

<script>
function adminGlobalSearch() {
    return {
        open: false,
        query: '',
        results: [],
        selected: 0,
        loading: false,
        _abort: null,
        init() {
            document.addEventListener('keydown', (event) => {
                if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                    event.preventDefault();
                    this.openSearch();
                }
            });
        },
        openSearch() {
            this.open = true;
            this.$nextTick(() => this.$refs.input.focus());
        },
        close() {
            this.open = false;
        },
        async search() {
            const q = this.query.trim();
            if (q.length < 2) {
                this.results = [];
                return;
            }
            if (this._abort) this._abort.abort();
            this._abort = new AbortController();
            this.loading = true;
            try {
                const response = await fetch(@json(route('admin.global-search')) + '?q=' + encodeURIComponent(q), {
                    headers: { 'Accept': 'application/json' },
                    signal: this._abort.signal,
                });
                if (!response.ok) throw new Error('search failed');
                const data = await response.json();
                this.results = data.results || [];
                this.selected = 0;
            } catch (e) {
                if (e.name !== 'AbortError') this.results = [];
            } finally {
                this.loading = false;
            }
        },
        move(step) {
            if (!this.results.length) return;
            this.selected = (this.selected + step + this.results.length) % this.results.length;
        },
        choose() {
            const result = this.results[this.selected];
            if (result) window.location.href = result.url;
        },
    };
}
</script>
