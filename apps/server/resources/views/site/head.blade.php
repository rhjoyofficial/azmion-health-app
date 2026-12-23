{{-- The head of a website page (plan-WP-10 decision 11), from its prop `seo` (SiteSeo), so the first HTML and the page can
     never differ. Every value is escaped; the structured data is JSON without "<" (Seo checks it). The browser half
     (serverHead in app.tsx) makes the same tags with the same data-inertia marks: change both together. --}}
<title data-inertia="title">{{ $seo['title'] }} - {{ $brand }}</title>
<meta name="description" content="{{ $seo['description'] }}" data-inertia="description">
<meta name="robots" content="{{ $seo['robots'] }}" data-inertia="robots">
@if ($seo['canonical'] !== null)
<link rel="canonical" href="{{ $seo['canonical'] }}" data-inertia="canonical">
<meta property="og:url" content="{{ $seo['canonical'] }}" data-inertia="og:url">
@endif
@foreach ($seo['alternates'] as $alternate)
<link rel="alternate" hreflang="{{ $alternate['locale'] }}" href="{{ $alternate['href'] }}" data-inertia="alternate-{{ $alternate['locale'] }}">
@endforeach
<meta property="og:title" content="{{ $seo['title'] }}" data-inertia="og:title">
<meta property="og:description" content="{{ $seo['description'] }}" data-inertia="og:description">
<meta property="og:type" content="{{ $seo['ogType'] }}" data-inertia="og:type">
<meta property="og:image" content="{{ $seo['ogImage'] }}" data-inertia="og:image">
<meta property="og:site_name" content="{{ $brand }}" data-inertia="og:site_name">
@if ($seo['structuredData'] !== null)
<script type="application/ld+json" data-inertia="ld">{!! $seo['structuredData'] !!}</script>
@endif
