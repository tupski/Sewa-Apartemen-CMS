@extends('layouts.frontend')

@section('content')
    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-8">
                <h1 class="text-3xl font-bold text-gray-900 dark:text-white">Artikel oleh {{ $author->name }}</h1>
                <p class="mt-2 text-gray-600 dark:text-gray-300 max-w-3xl">
                    {{ __('seo.author', ['count' => $posts->total(), 'name' => $author->name, 'site' => $seo['site_name']]) }}
                </p>
                @if ($topics->isNotEmpty())
                    <ul class="mt-3 flex flex-wrap gap-3">
                        @foreach ($topics as $topic)
                            <li><a class="underline" href="{{ route('blog.category', $topic->slug) }}">{{ $topic->name }}</a></li>
                        @endforeach
                    </ul>
                @endif
            </div>

            @if ($posts->count() > 0)
                <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                    @foreach ($posts as $post)
                        <a href="{{ route('blog.show', $post->slug) }}" class="group bg-white dark:bg-gray-800 rounded-2xl overflow-hidden shadow-sm hover:shadow-md transition">
                            <div class="p-6">
                                @if ($post->category)
                                    <span class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $post->category->name }}</span>
                                @endif
                                <h2 class="text-lg font-semibold text-gray-900 dark:text-white group-hover:opacity-80 transition leading-snug mt-1">{{ $post->title }}</h2>
                                @if ($post->published_at)
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-2">{{ $post->published_at->format('M d, Y') }}</p>
                                @endif
                                @if ($post->excerpt)
                                    <p class="text-sm text-gray-600 dark:text-gray-400 mt-2 leading-relaxed">{{ \Illuminate\Support\Str::limit(strip_tags($post->excerpt), 110) }}</p>
                                @endif
                            </div>
                        </a>
                    @endforeach
                </div>
                <div class="mt-8">{{ $posts->links() }}</div>
            @else
                <p class="text-gray-600 dark:text-gray-300">Belum ada artikel terbit dari penulis ini.</p>
            @endif
        </div>
    </div>
@endsection
