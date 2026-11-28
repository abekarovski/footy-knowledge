<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if (app()->isLocal())
    <meta name="dev-kit" content="1">
    @endif
    <title>Footy Knowledge</title>
    @vite('resources/js/app.ts')
</head>
<body>
    <div id="app"></div>
</body>
</html>
