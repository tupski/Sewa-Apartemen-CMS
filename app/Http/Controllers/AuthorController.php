<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\User;
use App\Services\SchemaService;
use App\Services\SeoService;
use Illuminate\Support\Str;

class AuthorController extends Controller
{
    /**
     * Public author page (target of BlogPosting author.url).
     * Slug format: {name-slug}-{id}; id is authoritative.
     */
    public function show(string $slug)
    {
        $id = (int) Str::afterLast($slug, '-');
        $author = User::findOrFail($id);

        $posts = Post::published()
            ->where('user_id', $author->id)
            ->with('category')
            ->latest('published_at')
            ->paginate(9);

        $url = route('author.show', Str::slug($author->name).'-'.$author->id);
        $seo = SeoService::forSystemPage(
            'author',
            'Artikel oleh '.$author->name,
            'Artikel yang ditulis oleh '.$author->name.'.',
            $url,
            [],
            ['jsonld' => [
                SchemaService::organization(),
                SchemaService::website(),
                [
                    '@context' => 'https://schema.org',
                    '@type' => 'ProfilePage',
                    'url' => $url,
                    'mainEntity' => [
                        '@type' => 'Person',
                        'name' => $author->name,
                        'url' => $url,
                    ],
                ],
                SchemaService::breadcrumbList([
                    'Home' => url('/'),
                    'Blog' => slug_url('slug_blog', 'blog'),
                    $author->name => $url,
                ]),
            ]],
        );

        return view('blog.author', compact('author', 'posts', 'seo'));
    }
}
