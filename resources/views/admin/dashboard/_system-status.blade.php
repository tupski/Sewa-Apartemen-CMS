{{-- Status sistem: versi/update, captcha, cache, storage, backup terakhir.
     Data dari SystemStatusService (baca cache/config saja, tanpa fetch). --}}
<section class="order-1 rounded-xl bg-white p-5 shadow-sm dark:bg-gray-800" aria-label="Status sistem">
    <div class="mb-4 flex items-center justify-between gap-3">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">
            <i class="fa-solid fa-heart-pulse mr-2 text-blue-600" aria-hidden="true"></i>Status Sistem
        </h3>
        @if($systemStatus['needs_attention'])
            <span class="rounded-full bg-yellow-100 px-2.5 py-1 text-xs font-semibold text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-300">Perlu perhatian</span>
        @else
            <span class="rounded-full bg-green-100 px-2.5 py-1 text-xs font-semibold text-green-800 dark:bg-green-900/30 dark:text-green-300">Sehat</span>
        @endif
    </div>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach($systemStatus['items'] as $item)
            @php $tag = $item['url'] ? 'a' : 'div'; @endphp
            <{{ $tag }} @if($item['url']) href="{{ $item['url'] }}" @endif
                class="rounded-lg border border-gray-100 p-3 dark:border-gray-700 {{ $item['url'] ? 'transition hover:border-blue-300 hover:shadow-sm dark:hover:border-blue-700' : '' }}">
                <p class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    <span class="h-2 w-2 shrink-0 rounded-full {{ $item['status'] === 'warning' ? 'bg-yellow-500' : 'bg-green-500' }}" aria-hidden="true"></span>
                    {{ $item['label'] }}
                </p>
                <p class="mt-1 truncate text-base font-bold text-gray-800 dark:text-white" title="{{ $item['value'] }}">{{ $item['value'] }}</p>
                <p class="mt-0.5 text-xs leading-snug text-gray-500 dark:text-gray-400">{{ $item['detail'] }}</p>
            </{{ $tag }}>
        @endforeach
    </div>
</section>
