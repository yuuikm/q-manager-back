<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Seo\SeoRenderer;
use App\Services\Seo\SeoResolver;
use App\Services\Seo\SitemapBuilder;
use Illuminate\Http\Request;

class SeoController extends Controller
{
    public function page(Request $request, SeoResolver $resolver, SeoRenderer $renderer)
    {
        $path = (string) $request->query('path', '/');
        $page = $resolver->resolve($path);

        return response()
            ->json($renderer->payload($page, !$request->boolean('meta_only')))
            ->header('Cache-Control', 'public, max-age=300');
    }

    public function sitemap(SitemapBuilder $builder)
    {
        return response($builder->xml(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
