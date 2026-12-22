<?php

namespace App\Services\Seo;

final class SeoPage
{
    public function __construct(
        public string $path,
        public string $title,
        public string $description,
        public string $h1,
        public int $status = 200,
        public bool $index = true,
        public ?string $lead = null,
        public ?string $image = null,
        public string $type = 'website',
        public array $breadcrumbs = [],
        public array $sections = [],
        public ?string $bodyHtml = null,
        public array $facts = [],
        public array $schema = [],
        public ?string $publishedAt = null,
        public ?string $modifiedAt = null,
    ) {
    }
}
