<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Modules\Admin\Actions\ReadLiveCms;
use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale}/blog (site.blog) and /{locale}/blog/{slug} (site.blog.post). Stub of round 1: which post is live, no data yet. */
final class BlogController
{
    public function __construct(private readonly ReadLiveCms $reader) {}

    public function index(string $locale): Response
    {
        return Inertia::render('website/blog');
    }

    public function show(string $locale, string $slug): Response
    {
        $this->reader->post($slug, $locale) ?? abort(404);

        return Inertia::render('website/post');
    }
}
