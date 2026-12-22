<?php

namespace App\Services\Seo;

use App\Models\Course;
use App\Models\Document;
use App\Models\DocumentSubcategory;
use App\Models\ManagerHelp;
use App\Models\News;

class SitemapBuilder
{
    public function __construct(private readonly SeoResolver $resolver)
    {
    }

    public function entries(): array
    {
        $entries = collect(config('seo.pages'))->map(fn ($page, $path) => [
            'loc' => $path,
            'lastmod' => null,
            'changefreq' => $page['changefreq'] ?? 'monthly',
            'priority' => $page['priority'] ?? '0.5',
        ])->values();

        $dynamic = [
            [Course::where('is_published', true)->get(['id', 'updated_at']), fn ($m) => "/courses/{$m->id}", 'weekly', '0.8'],
            [DocumentSubcategory::where('is_active', true)->whereHas('documents', fn ($q) => $q->where('is_active', true))->get(['id', 'slug', 'updated_at']), fn ($m) => "/documents/{$m->slug}", 'weekly', '0.8'],
            [Document::where('is_active', true)->get(['id', 'updated_at']), fn ($m) => "/documents/view/{$m->id}", 'monthly', '0.6'],
            [News::where('is_published', true)->get(['id', 'updated_at']), fn ($m) => "/news/{$m->id}", 'monthly', '0.5'],
            [ManagerHelp::where('is_active', true)->get(['id', 'updated_at']), fn ($m) => "/manager-help/{$m->id}", 'monthly', '0.6'],
        ];

        foreach ($dynamic as [$models, $path, $freq, $priority]) {
            foreach ($models as $model) {
                $entries->push([
                    'loc' => $path($model),
                    'lastmod' => $model->updated_at?->toDateString(),
                    'changefreq' => $freq,
                    'priority' => $priority,
                ]);
            }
        }

        return $entries->all();
    }

    public function xml(): string
    {
        $lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'];
        foreach ($this->entries() as $entry) {
            $lines[] = '  <url>';
            $lines[] = '    <loc>' . e($this->resolver->url($entry['loc'])) . '</loc>';
            if ($entry['lastmod']) {
                $lines[] = '    <lastmod>' . $entry['lastmod'] . '</lastmod>';
            }
            $lines[] = '    <changefreq>' . $entry['changefreq'] . '</changefreq>';
            $lines[] = '    <priority>' . $entry['priority'] . '</priority>';
            $lines[] = '  </url>';
        }
        $lines[] = '</urlset>';

        return implode("\n", $lines) . "\n";
    }
}
