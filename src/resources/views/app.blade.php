<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    @include('partials.diag')
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="theme-color" content="#0a0e1a">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/svg+xml" href="/icons/icon.svg">
    <link rel="apple-touch-icon" href="/icons/icon-192.png">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="google-enabled" content="{{ \App\Accounts\GoogleSignIn::enabled() ? '1' : '0' }}">
    @if (filled(config('broadcasting.connections.reverb.key')))
    <meta name="reverb-key" content="{{ config('broadcasting.connections.reverb.key') }}">
    @endif
    @if (filled(config('broadcasting.connections.reverb.client_port')))
    <meta name="reverb-port" content="{{ config('broadcasting.connections.reverb.client_port') }}">
    @endif
    @if (app()->isLocal())
    <meta name="dev-kit" content="1">
    @endif
    @include('partials.seo')
    @vite('resources/js/app.ts')
</head>
<body>
    <div id="app">@isset($public)@include($public)@endisset</div>
</body>
</html>
