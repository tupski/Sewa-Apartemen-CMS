@props(['result'])

@php
    $percent = $result['percent'] ?? 0;
    $classes = $percent >= 80
        ? 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300'
        : ($percent >= 50
            ? 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-300'
            : 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-300');
    $title = empty($result['missing'])
        ? 'SEO lengkap'
        : 'Kurang: '.implode(', ', $result['missing']);
@endphp

<span class="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-semibold {{ $classes }}"
      title="{{ $title }}">
    SEO {{ $result['score'] }}/{{ $result['total'] }}
</span>
@if(!empty($result['missing']))
    <span class="mt-1 block max-w-[12rem] whitespace-normal text-[11px] leading-snug text-gray-500 dark:text-gray-400">
        Kurang: {{ implode(', ', $result['missing']) }}
    </span>
@endif
