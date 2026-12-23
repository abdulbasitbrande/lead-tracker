{{-- Sign-in pages: the team's (pages/auth/lead-login), a client dashboard's (lead-portal/login) and password reset --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    {{-- The sign-in pages are dark: so is the phone's status bar above them --}}
    @include('layouts.partials.app-meta', ['themeColor' => '#13111C', 'statusBar' => 'black-translucent'])
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">

    <title>{{ $title ?? 'USEO Lead Tracker' }}</title>
    <link rel="icon" href="{{ \App\Support\Branding::faviconUrl() }}">
    @isset($metaDescription)<meta name="description" content="{{ $metaDescription }}">@endisset

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Scripts -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <!-- HUMYN sign-in look, the same for everyone -->
    <link rel="stylesheet" href="{{ asset('css/humyn-auth.css') }}?v={{ @filemtime(public_path('css/humyn-auth.css')) }}">

    @include('layouts.partials.keep-session-fresh')
</head>

<body class="font-sans text-gray-900 antialiased login-body humyn-auth">
    {{ $slot }}
</body>

</html>
