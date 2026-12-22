<?php

namespace App\Services\Seo;

class SeoRenderer
{
    public function __construct(private readonly SeoResolver $resolver)
    {
    }

    public function payload(SeoPage $page, bool $withHtml = true): array
    {
        $canonical = $page->status === 200 ? $this->resolver->url($page->path) : null;
        $title = $page->path === '/' ? $page->title . config('seo.title_suffix') : $page->title . config('seo.title_suffix');
        $image = $page->image ?: config('seo.default_image');

        $schema = $page->schema;
        if ($page->index && in_array($page->path, ['/', '/contact', '/about-us'], true)) {
            array_unshift($schema, $this->resolver->organizationSchema());
        }
        if ($page->index && count($page->breadcrumbs)) {
            $schema[] = $this->resolver->breadcrumbSchema($page->breadcrumbs);
        }

        $meta = array_values(array_filter([
            ['name' => 'description', 'content' => $page->description],
            ['name' => 'robots', 'content' => $page->index ? 'index, follow, max-image-preview:large' : 'noindex, follow'],
            ['property' => 'og:type', 'content' => $page->type === 'article' ? 'article' : 'website'],
            ['property' => 'og:site_name', 'content' => config('seo.site_name')],
            ['property' => 'og:locale', 'content' => config('seo.locale')],
            ['property' => 'og:title', 'content' => $page->title],
            ['property' => 'og:description', 'content' => $page->description],
            $canonical ? ['property' => 'og:url', 'content' => $canonical] : null,
            $image ? ['property' => 'og:image', 'content' => $image] : null,
            ['name' => 'twitter:card', 'content' => $image ? 'summary_large_image' : 'summary'],
            $page->publishedAt ? ['property' => 'article:published_time', 'content' => $page->publishedAt] : null,
            $page->modifiedAt && $page->type === 'article' ? ['property' => 'article:modified_time', 'content' => $page->modifiedAt] : null,
        ]));

        $payload = [
            'path' => $page->path,
            'status' => $page->status,
            'title' => $title,
            'canonical' => $canonical,
            'meta' => $meta,
            'json_ld' => $page->index ? $schema : [],
        ];

        if ($withHtml) {
            $payload['head'] = $this->head($payload);
            $payload['html'] = $page->index ? $this->snapshot($page) : '';
        }

        return $payload;
    }

    public function head(array $payload): string
    {
        $tags = ['<title>' . e($payload['title']) . '</title>'];
        foreach ($payload['meta'] as $meta) {
            $key = isset($meta['property']) ? 'property' : 'name';
            $tags[] = sprintf('<meta data-seo %s="%s" content="%s">', $key, e($meta[$key]), e($meta['content']));
        }
        if ($payload['canonical']) {
            $tags[] = '<link data-seo rel="canonical" href="' . e($payload['canonical']) . '">';
        }
        foreach ($payload['json_ld'] as $schema) {
            $json = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
            $tags[] = '<script data-seo type="application/ld+json">' . $json . '</script>';
        }
        $tags[] = '<meta data-seo name="seo-path" content="' . e($payload['path']) . '">';

        return implode("\n    ", $tags);
    }

    private function snapshot(SeoPage $page): string
    {
        return view('seo.snapshot', [
            'page' => $page,
            'siteName' => config('seo.site_name'),
            'navigation' => config('seo.navigation'),
            'org' => config('seo.organization'),
        ])->render();
    }
}
