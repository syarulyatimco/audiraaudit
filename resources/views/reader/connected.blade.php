<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Audira Reader</title>
    <script src="https://appsforoffice.microsoft.com/lib/1/hosted/office.js"></script>
    <link rel="stylesheet" href="{{ asset('reader/reader.css') }}?v={{ config('audira.reader.version') }}">
</head>
<body data-result="{{ $result }}">
<main id="app">
    <header class="bar"><div class="brand"><span class="mark">A</span><span>AUDIRA <em>Reader</em></span></div></header>
    <section class="pad center">
        @if ($result === 'approved')
            <h1>You're signed in</h1>
            <p class="muted">Go back to Excel — Audira Reader will continue in a few seconds. You can close this window.</p>
        @else
            <h1>Sign-in denied</h1>
            <p class="muted">Excel was not signed in. If you didn't start this, change your password and tell your firm administrator.</p>
        @endif
    </section>
</main>
<script src="{{ asset('reader/js/dialog.js') }}?v={{ config('audira.reader.version') }}"></script>
</body>
</html>
