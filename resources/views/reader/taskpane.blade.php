<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Audira Reader</title>
    {{-- Office.js must come from Microsoft's CDN (required for add-ins). Everything else is served from AUDIRA. --}}
    <script src="https://appsforoffice.microsoft.com/lib/1/hosted/office.js"></script>
    <link rel="stylesheet" href="{{ asset('reader/reader.css') }}?v={{ config('audira.reader.version') }}">
</head>
<body>
    <main id="app" aria-live="polite"></main>
    <noscript><p class="pad">Audira Reader needs JavaScript, which Excel normally provides.</p></noscript>
    <script src="{{ asset('reader/js/lib.js') }}?v={{ config('audira.reader.version') }}"></script>
    <script src="{{ asset('reader/js/app.js') }}?v={{ config('audira.reader.version') }}"></script>
</body>
</html>
