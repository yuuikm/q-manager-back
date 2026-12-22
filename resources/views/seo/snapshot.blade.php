<div class="seo-snapshot">
<header>
<a href="/">{{ $siteName }}</a>
<nav aria-label="Основное меню">
<ul>
@foreach ($navigation as $link)
<li><a href="{{ $link['path'] }}">{{ $link['title'] }}</a></li>
@endforeach
</ul>
</nav>
</header>
<main>
@if (count($page->breadcrumbs))
<nav aria-label="Навигационная цепочка">
<ol>
<li><a href="/">Главная</a></li>
@foreach ($page->breadcrumbs as $crumb)
<li>@if ($loop->last)<span>{{ $crumb['title'] }}</span>@else<a href="{{ $crumb['url'] }}">{{ $crumb['title'] }}</a>@endif</li>
@endforeach
</ol>
</nav>
@endif
<article>
<h1>{{ $page->h1 }}</h1>
@if ($page->lead)
<p>{{ $page->lead }}</p>
@endif
@if (count($page->facts))
<dl>
@foreach ($page->facts as $label => $value)
<dt>{{ $label }}</dt><dd>{{ $value }}</dd>
@endforeach
</dl>
@endif
@if ($page->bodyHtml)
<div>{!! $page->bodyHtml !!}</div>
@endif
@foreach ($page->sections as $section)
@if (count($section['items']))
<section>
<h2>{{ $section['title'] }}</h2>
<ul>
@foreach ($section['items'] as $item)
<li>
@if (!empty($item['url']))<h3><a href="{{ $item['url'] }}">{{ $item['title'] }}</a></h3>@else<h3>{{ $item['title'] }}</h3>@endif
@if (!empty($item['meta']))<p>{{ $item['meta'] }}</p>@endif
@if (!empty($item['text']))<p>{{ $item['text'] }}</p>@endif
</li>
@endforeach
</ul>
</section>
@endif
@endforeach
</article>
</main>
<footer>
<p>{{ $org['legal_name'] }}</p>
<address>{{ $org['postal_code'] }}, г. {{ $org['locality'] }}, {{ $org['street'] }}. Телефон: <a href="tel:{{ $org['phone'] }}">{{ $org['phone_display'] }}</a>. Email: <a href="mailto:{{ $org['email'] }}">{{ $org['email'] }}</a></address>
</footer>
</div>
