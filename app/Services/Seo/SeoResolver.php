<?php

namespace App\Services\Seo;

use App\Models\Course;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentSubcategory;
use App\Models\Faq;
use App\Models\ManagerHelp;
use App\Models\News;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SeoResolver
{
    private const COURSE_FORMATS = [
        'online' => ['label' => 'Онлайн в Zoom', 'mode' => 'online'],
        'offline' => ['label' => 'Очно в Алматы', 'mode' => 'onsite'],
        'self_learning' => ['label' => 'Дистанционно', 'mode' => 'online'],
    ];

    public function resolve(string $path): SeoPage
    {
        $path = $this->normalize($path);

        if ($this->isNoindex($path)) {
            return new SeoPage($path, 'Личный кабинет', config('seo.organization.description'), 'Личный кабинет', index: false);
        }

        $static = config("seo.pages.{$path}");
        $page = match (true) {
            $path === '/' => $this->home($static),
            in_array($path, ['/courses', '/courses/online', '/courses/offline', '/courses/self-education'], true) => $this->courses($path, $static),
            $path === '/documents' => $this->documents($static),
            $path === '/news' => $this->newsList($static),
            $path === '/manager-help' => $this->managerHelpList($static),
            is_array($static) => $this->staticPage($path, $static),
            (bool) preg_match('#^/courses/(\d+)$#', $path, $m) => $this->course((int) $m[1]),
            (bool) preg_match('#^/documents/view/(\d+)$#', $path, $m) => $this->document((int) $m[1]),
            (bool) preg_match('#^/documents/([a-z0-9-]+)$#', $path, $m) => $this->subcategory($m[1]),
            (bool) preg_match('#^/news/(\d+)$#', $path, $m) => $this->newsItem((int) $m[1]),
            (bool) preg_match('#^/manager-help/(\d+)$#', $path, $m) => $this->managerHelpItem((int) $m[1]),
            default => null,
        };

        return $page ?? $this->notFound($path);
    }

    public function normalize(string $path): string
    {
        $path = '/' . trim(parse_url($path, PHP_URL_PATH) ?: '/', '/');

        return rawurldecode($path);
    }

    public function isNoindex(string $path): bool
    {
        foreach (config('seo.noindex_prefixes', []) as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    private function home(array $config): SeoPage
    {
        $org = config('seo.organization');
        $courses = Course::select('id', 'title', 'description', 'price')->where('is_published', true)->latest()->limit(6)->get();
        $categories = DocumentCategory::select('id', 'name')
            ->withCount(['documents' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('name')->get()->where('documents_count', '>', 0);
        $news = News::select('id', 'title', 'description', 'created_at')->where('is_published', true)->latest()->limit(3)->get();
        $faqs = Faq::select('id', 'question', 'answer')->whereNull('parent_id')->where('is_active', true)
            ->whereNotNull('answer')->where('answer', '!=', '')->orderBy('sort_order')->limit(10)->get();

        $sections = [
            [
                'title' => 'Услуги по стандартам ISO',
                'items' => collect(['/consultation/development', '/consultation/audit', '/consultation/improvement', '/consultation/efqm'])
                    ->map(fn ($p) => ['title' => config("seo.pages.{$p}.h1"), 'url' => $p, 'text' => config("seo.pages.{$p}.description")])->all(),
            ],
            [
                'title' => 'Курсы и повышение квалификации',
                'items' => $courses->map(fn ($c) => [
                    'title' => $c->title, 'url' => "/courses/{$c->id}", 'text' => $this->excerpt($c->description, 160), 'meta' => $this->price($c->price),
                ])->all(),
            ],
            [
                'title' => 'Готовые документы по стандартам',
                'items' => $categories->map(fn ($c) => [
                    'title' => "Документы {$c->name}", 'url' => '/documents?category=' . rawurlencode($c->name), 'meta' => $c->documents_count . ' ' . $this->plural($c->documents_count, ['документ', 'документа', 'документов']),
                ])->values()->all(),
            ],
            [
                'title' => 'Новости',
                'items' => $news->map(fn ($n) => ['title' => $n->title, 'url' => "/news/{$n->id}", 'text' => $this->excerpt($n->description, 160)])->all(),
            ],
            [
                'title' => 'Частые вопросы',
                'items' => $faqs->map(fn ($f) => ['title' => $f->question, 'text' => $this->excerpt($f->answer, 600)])->all(),
            ],
        ];

        $schema = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => config('seo.site_name'),
                'alternateName' => $org['legal_name'],
                'url' => $this->url('/'),
                'inLanguage' => 'ru',
            ],
        ];
        if ($faqs->isNotEmpty()) {
            $schema[] = [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => $faqs->map(fn ($f) => [
                    '@type' => 'Question',
                    'name' => $f->question,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $this->excerpt($f->answer, 1000)],
                ])->all(),
            ];
        }

        return new SeoPage('/', $config['title'], $config['description'], $config['h1'], lead: $config['lead'], sections: $sections, schema: $schema);
    }

    private function staticPage(string $path, array $config): SeoPage
    {
        return new SeoPage(
            $path,
            $config['title'],
            $config['description'],
            $config['h1'],
            lead: $config['lead'] ?? null,
            breadcrumbs: [['title' => $config['h1'], 'url' => $path]],
        );
    }

    private function courses(string $path, array $config): SeoPage
    {
        $type = $config['course_type'] ?? null;
        $courses = Course::select('id', 'title', 'description', 'price', 'type')
            ->with('category:id,name')
            ->where('is_published', true)
            ->when($type, fn ($q) => $q->whereJsonContains('type', $type))
            ->latest()->limit(100)->get();

        $items = $courses->map(fn ($c) => [
            'title' => $c->title,
            'url' => "/courses/{$c->id}",
            'text' => $this->excerpt($c->description, 200),
            'meta' => trim(implode(' · ', array_filter([$c->category?->name, $this->formats($c->type), $this->price($c->price)]))),
        ])->all();

        $crumbs = [['title' => 'Обучение', 'url' => '/courses']];
        if ($path !== '/courses') {
            $crumbs[] = ['title' => $config['h1'], 'url' => $path];
        }

        return new SeoPage(
            $path, $config['title'], $config['description'], $config['h1'],
            lead: $config['lead'], breadcrumbs: $crumbs,
            sections: [['title' => 'Программы обучения', 'items' => $items]],
            schema: [$this->itemList($items)],
        );
    }

    private function course(int $id): ?SeoPage
    {
        $course = Course::with('category:id,name')->where('is_published', true)->find($id);
        if (!$course) {
            return null;
        }

        $formats = collect($course->type ?? [])->filter(fn ($t) => isset(self::COURSE_FORMATS[$t]));
        $description = $this->excerpt($course->description ?: $course->content, 160)
            ?: "Курс «{$course->title}» в учебном центре Q-Manager, Алматы.";
        $path = "/courses/{$course->id}";
        $image = $this->storage($course->featured_image);

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Course',
            'name' => $course->title,
            'description' => $description,
            'url' => $this->url($path),
            'inLanguage' => 'ru',
            'provider' => $this->organizationRef(),
            'offers' => [
                '@type' => 'Offer',
                'price' => (string) (float) $course->price,
                'priceCurrency' => 'KZT',
                'availability' => 'https://schema.org/InStock',
                'url' => $this->url($path),
                'category' => (float) $course->price > 0 ? 'Paid' : 'Free',
            ],
            'hasCourseInstance' => $formats->map(fn ($t) => self::COURSE_FORMATS[$t]['mode'])->unique()->map(fn ($mode) => array_filter([
                '@type' => 'CourseInstance',
                'courseMode' => $mode,
                'location' => $mode === 'onsite' ? $this->postalPlace() : null,
            ]))->values()->all(),
        ];
        if ($image) {
            $schema['image'] = $image;
        }
        if ($course->category) {
            $schema['about'] = $course->category->name;
        }

        return new SeoPage(
            $path,
            Str::limit("{$course->title} — курс" . ($course->category ? " {$course->category->name}" : '') . $this->formatSuffix($formats->all()), 120, ''),
            $description,
            $course->title,
            lead: $this->excerpt($course->description, 400),
            image: $image,
            type: 'product',
            breadcrumbs: [['title' => 'Обучение', 'url' => '/courses'], ['title' => $course->title, 'url' => $path]],
            bodyHtml: $this->cleanHtml($course->content),
            facts: array_filter([
                'Стандарт' => $course->category?->name,
                'Форматы' => $formats->map(fn ($t) => self::COURSE_FORMATS[$t]['label'])->implode(', ') ?: null,
                'Стоимость' => $this->price($course->price),
                'Документ' => 'Именной сертификат',
            ]),
            schema: [$schema],
            modifiedAt: $course->updated_at?->toAtomString(),
        );
    }

    private function documents(array $config): SeoPage
    {
        $subcategories = DocumentSubcategory::select('id', 'name', 'slug', 'description', 'category_id')
            ->with('category:id,name')
            ->where('is_active', true)
            ->withCount(['documents' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('sort_order')->orderBy('name')->get()
            ->where('documents_count', '>', 0)
            ->groupBy(fn ($s) => $s->category?->name ?? 'Другие стандарты');

        $sections = $subcategories->map(fn ($group, $standard) => [
            'title' => "Документы {$standard}",
            'items' => $group->map(fn ($s) => [
                'title' => $s->name,
                'url' => "/documents/{$s->slug}",
                'text' => $this->excerpt($s->description, 200),
                'meta' => $s->documents_count . ' ' . $this->plural($s->documents_count, ['документ', 'документа', 'документов']),
            ])->values()->all(),
        ])->values()->all();

        return new SeoPage(
            '/documents', $config['title'], $config['description'], $config['h1'],
            lead: $config['lead'], breadcrumbs: [['title' => 'База документов', 'url' => '/documents']],
            sections: $sections,
        );
    }

    private function subcategory(string $slug): ?SeoPage
    {
        $subcategory = DocumentSubcategory::with('category:id,name')->where('slug', $slug)->where('is_active', true)->first();
        if (!$subcategory) {
            return null;
        }

        $documents = Document::select('id', 'title', 'description', 'price', 'document_type')
            ->where('is_active', true)->where('subcategory_id', $subcategory->id)
            ->orderBy('document_type')->orderBy('title')->limit(200)->get();
        $standard = $subcategory->category?->name;
        $path = "/documents/{$subcategory->slug}";

        $items = $documents->map(fn ($d) => [
            'title' => $d->title,
            'url' => "/documents/view/{$d->id}",
            'text' => $this->excerpt($d->description, 160),
            'meta' => trim(implode(' · ', array_filter([$d->document_type, $this->price($d->price)]))),
        ])->all();

        return new SeoPage(
            $path,
            Str::limit("{$subcategory->name} — комплект документов" . ($standard ? " {$standard}" : ' СМК'), 120, ''),
            $this->excerpt($subcategory->description, 160)
                ?: "Готовый комплект документов системы менеджмента" . ($standard ? " {$standard}" : '') . " «{$subcategory->name}»: {$documents->count()} " . $this->plural($documents->count(), ['документ', 'документа', 'документов']) . ' — руководства, процедуры, карты процессов. Образец перед покупкой.',
            $subcategory->name,
            lead: $subcategory->description,
            breadcrumbs: [['title' => 'База документов', 'url' => '/documents'], ['title' => $subcategory->name, 'url' => $path]],
            sections: [['title' => 'Документы комплекта', 'items' => $items]],
            schema: [$this->itemList($items)],
        );
    }

    private function document(int $id): ?SeoPage
    {
        $document = Document::with(['category:id,name', 'subcategory:id,name,slug'])->where('is_active', true)->find($id);
        if (!$document) {
            return null;
        }

        $path = "/documents/view/{$document->id}";
        $standard = $document->category?->name;
        $description = $this->excerpt($document->description, 160)
            ?: "{$document->title}" . ($standard ? " для системы менеджмента {$standard}" : '') . '. Готовый документ для внедрения и сертификации, образец перед покупкой.';

        $crumbs = [['title' => 'База документов', 'url' => '/documents']];
        if ($document->subcategory) {
            $crumbs[] = ['title' => $document->subcategory->name, 'url' => "/documents/{$document->subcategory->slug}"];
        }
        $crumbs[] = ['title' => $document->title, 'url' => $path];

        return new SeoPage(
            $path,
            Str::limit($document->title . ($standard ? " — {$standard}" : ''), 120, ''),
            $description,
            $document->title,
            lead: $document->description,
            type: 'product',
            breadcrumbs: $crumbs,
            facts: array_filter([
                'Стандарт' => $standard,
                'Комплект' => $document->subcategory?->name,
                'Тип документа' => $document->document_type,
                'Формат' => $document->file_type ? Str::upper(Str::afterLast($document->file_name ?? '', '.')) ?: null : null,
                'Стоимость' => $this->price($document->price),
            ]),
            schema: [[
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                'name' => $document->title,
                'description' => $description,
                'category' => $document->document_type ?: 'Документация системы менеджмента',
                'brand' => ['@type' => 'Brand', 'name' => config('seo.site_name')],
                'url' => $this->url($path),
                'offers' => [
                    '@type' => 'Offer',
                    'price' => (string) (float) $document->price,
                    'priceCurrency' => 'KZT',
                    'availability' => 'https://schema.org/InStock',
                    'url' => $this->url($path),
                    'seller' => $this->organizationRef(),
                ],
            ]],
            modifiedAt: $document->updated_at?->toAtomString(),
        );
    }

    private function newsList(array $config): SeoPage
    {
        $news = News::select('id', 'title', 'description', 'created_at')->where('is_published', true)->latest()->limit(50)->get();
        $items = $news->map(fn ($n) => [
            'title' => $n->title, 'url' => "/news/{$n->id}", 'text' => $this->excerpt($n->description, 200), 'meta' => $n->created_at?->format('d.m.Y'),
        ])->all();

        return new SeoPage(
            '/news', $config['title'], $config['description'], $config['h1'],
            lead: $config['lead'], breadcrumbs: [['title' => 'Новости', 'url' => '/news']],
            sections: [['title' => 'Последние новости', 'items' => $items]],
        );
    }

    private function newsItem(int $id): ?SeoPage
    {
        $news = News::with('category:id,name')->where('is_published', true)->find($id);
        if (!$news) {
            return null;
        }

        $path = "/news/{$news->id}";
        $image = $this->storage($news->featured_image ?: $news->image_path);
        $published = ($news->published_at ?? $news->created_at)?->toAtomString();
        $description = $this->excerpt($news->description ?: $news->content, 160);

        return new SeoPage(
            $path,
            Str::limit($news->title, 110, ''),
            $description ?: $news->title,
            $news->title,
            lead: $this->excerpt($news->description, 400),
            image: $image,
            type: 'article',
            breadcrumbs: [['title' => 'Новости', 'url' => '/news'], ['title' => $news->title, 'url' => $path]],
            bodyHtml: $this->cleanHtml($news->content),
            schema: [array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'NewsArticle',
                'headline' => Str::limit($news->title, 110, ''),
                'description' => $description,
                'image' => $image ? [$image] : null,
                'datePublished' => $published,
                'dateModified' => $news->updated_at?->toAtomString(),
                'mainEntityOfPage' => $this->url($path),
                'author' => $this->organizationRef(),
                'publisher' => $this->organizationRef(),
                'articleSection' => $news->category?->name,
            ])],
            publishedAt: $published,
            modifiedAt: $news->updated_at?->toAtomString(),
        );
    }

    private function managerHelpList(array $config): SeoPage
    {
        $items = ManagerHelp::select('id', 'title', 'description', 'category_id')
            ->with('category:id,name')->where('is_active', true)->latest()->limit(100)->get()
            ->map(fn ($h) => [
                'title' => $h->title, 'url' => "/manager-help/{$h->id}", 'text' => $this->excerpt($h->description, 200), 'meta' => $h->category?->name,
            ])->all();

        return new SeoPage(
            '/manager-help', $config['title'], $config['description'], $config['h1'],
            lead: $config['lead'], breadcrumbs: [['title' => 'В помощь менеджеру', 'url' => '/manager-help']],
            sections: [['title' => 'Материалы', 'items' => $items]],
        );
    }

    private function managerHelpItem(int $id): ?SeoPage
    {
        $help = ManagerHelp::with('category:id,name')->where('is_active', true)->find($id);
        if (!$help) {
            return null;
        }

        $path = "/manager-help/{$help->id}";
        $description = $this->excerpt($help->description, 160) ?: $help->title;

        return new SeoPage(
            $path,
            Str::limit($help->title, 110, ''),
            $description,
            $help->title,
            type: 'article',
            breadcrumbs: [['title' => 'В помощь менеджеру', 'url' => '/manager-help'], ['title' => $help->title, 'url' => $path]],
            bodyHtml: $this->cleanHtml(nl2br(e(strip_tags((string) $help->description)), false)),
            schema: [array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'Article',
                'headline' => Str::limit($help->title, 110, ''),
                'description' => $description,
                'datePublished' => $help->created_at?->toAtomString(),
                'dateModified' => $help->updated_at?->toAtomString(),
                'mainEntityOfPage' => $this->url($path),
                'author' => $this->organizationRef(),
                'publisher' => $this->organizationRef(),
                'articleSection' => $help->category?->name,
            ])],
            publishedAt: $help->created_at?->toAtomString(),
            modifiedAt: $help->updated_at?->toAtomString(),
        );
    }

    private function notFound(string $path): SeoPage
    {
        return new SeoPage($path, 'Страница не найдена', 'Запрошенная страница не существует или была удалена.', 'Страница не найдена', status: 404, index: false);
    }

    public function organizationSchema(): array
    {
        $org = config('seo.organization');

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'ProfessionalService',
            '@id' => $this->url('/#organization'),
            'name' => $org['name'],
            'legalName' => $org['legal_name'],
            'description' => $org['description'],
            'url' => $this->url('/'),
            'logo' => $this->url($org['logo']),
            'image' => $this->url($org['logo']),
            'telephone' => $org['phone'],
            'email' => $org['email'],
            'address' => $this->postalAddress(),
            'areaServed' => array_map(fn ($area) => ['@type' => 'Place', 'name' => $area], $org['area_served']),
            'priceRange' => '₸₸',
            'sameAs' => $org['same_as'] ?: null,
        ]);
    }

    public function breadcrumbSchema(array $crumbs): array
    {
        $items = array_merge([['title' => 'Главная', 'url' => '/']], $crumbs);

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn ($crumb, $i) => [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $crumb['title'],
                'item' => $this->url($crumb['url']),
            ], $items, array_keys($items)),
        ];
    }

    public function url(string $path): string
    {
        return config('seo.site_url') . ($path === '/' ? '/' : '/' . ltrim($path, '/'));
    }

    private function organizationRef(): array
    {
        return ['@type' => 'Organization', '@id' => $this->url('/#organization'), 'name' => config('seo.organization.legal_name'), 'url' => $this->url('/')];
    }

    private function postalAddress(): array
    {
        $org = config('seo.organization');

        return [
            '@type' => 'PostalAddress',
            'streetAddress' => $org['street'],
            'addressLocality' => $org['locality'],
            'addressRegion' => $org['region'],
            'postalCode' => $org['postal_code'],
            'addressCountry' => $org['country'],
        ];
    }

    private function postalPlace(): array
    {
        return ['@type' => 'Place', 'name' => 'Учебный центр Q-Manager', 'address' => $this->postalAddress()];
    }

    private function itemList(array $items): array
    {
        $linked = array_values(array_filter($items, fn ($item) => !empty($item['url'])));

        return [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'numberOfItems' => count($linked),
            'itemListElement' => array_map(fn ($item, $i) => [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $item['title'],
                'url' => $this->url($item['url']),
            ], array_slice($linked, 0, 50), array_keys(array_slice($linked, 0, 50))),
        ];
    }

    private function storage(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        return Str::startsWith($path, ['http://', 'https://']) ? $path : Storage::disk('public')->url($path);
    }

    private function formatSuffix(array $types): string
    {
        $places = array_filter([
            in_array('offline', $types, true) ? 'в Алматы' : null,
            in_array('online', $types, true) || in_array('self_learning', $types, true) ? 'онлайн' : null,
        ]);

        return $places ? ' ' . implode(' и ', $places) : '';
    }

    private function formats(?array $types): ?string
    {
        $labels = collect($types ?? [])->map(fn ($t) => self::COURSE_FORMATS[$t]['label'] ?? null)->filter()->implode(', ');

        return $labels ?: null;
    }

    private function price($price): string
    {
        $value = (float) $price;

        return $value > 0 ? number_format($value, 0, '.', ' ') . ' ₸' : 'Бесплатно';
    }

    public function excerpt(?string $html, int $length): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], [' <br', ' </p>', ' </li>'], (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1), " ,.;:-") . '…' : $text;
    }

    private function cleanHtml(?string $html): ?string
    {
        if (!$html || trim(strip_tags($html)) === '') {
            return null;
        }

        $allowed = '<p><br><h2><h3><h4><ul><ol><li><strong><b><em><i><a><blockquote><table><thead><tbody><tr><th><td>';
        $clean = strip_tags(preg_replace('#<(script|style|iframe)[^>]*>.*?</\1>#is', '', $html), $allowed);

        return preg_replace('/\s(on\w+|style|class|id)="[^"]*"/i', '', $clean);
    }

    private function plural(int $n, array $forms): string
    {
        $n = abs($n) % 100;
        $n1 = $n % 10;

        return match (true) {
            $n > 10 && $n < 20 => $forms[2],
            $n1 > 1 && $n1 < 5 => $forms[1],
            $n1 === 1 => $forms[0],
            default => $forms[2],
        };
    }
}
