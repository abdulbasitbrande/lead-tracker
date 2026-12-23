{{-- A phone treats the site as an app: the page runs under the notch and home bar (the shell pads for them, see
     "Phone app shell" in resources/css/app.css), and Add to Home Screen gives it the USEO icon and opens it without
     the browser's bars (AppManifestController). --}}
@php
    $appSlug = request()->routeIs('lead-portal.*') ? request()->route('slug') : null;
    $appIcon = 'brand/apple-touch-icon.png';
@endphp
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="{{ $themeColor ?? '#FFFFFF' }}">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Lead Tracker">
<meta name="apple-mobile-web-app-status-bar-style" content="{{ $statusBar ?? 'default' }}">
<meta name="format-detection" content="telephone=no">
<link rel="manifest" href="{{ $appSlug ? route('lead-portal.manifest', $appSlug) : route('app.manifest') }}">
<link rel="apple-touch-icon" href="{{ asset($appIcon) }}?v={{ @filemtime(public_path($appIcon)) }}">
