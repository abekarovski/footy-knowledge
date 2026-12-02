<title>{{ $seo->title }}</title>
    <meta name="description" content="{{ $seo->description }}">
@if ($seo->indexable)
    <link rel="canonical" href="{{ $seo->url }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ \App\Seo\SitePages::SITE_NAME }}">
    <meta property="og:title" content="{{ $seo->title }}">
    <meta property="og:description" content="{{ $seo->description }}">
    <meta property="og:url" content="{{ $seo->url }}">
    <meta property="og:image" content="{{ $seo->image }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $seo->title }}">
    <meta name="twitter:description" content="{{ $seo->description }}">
    <meta name="twitter:image" content="{{ $seo->image }}">
@else
    <meta name="robots" content="noindex">
@endif
@if ($seo->jsonLd !== null)
    <script type="application/ld+json">{!! json_encode($seo->jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) !!}</script>
@endif
{{-- The head of a page ($seo, an App\Seo\SeoPage, built from config and constants only): the public pages get the
     canonical, Open Graph and the Twitter card, the others the noindex meta. --}}
