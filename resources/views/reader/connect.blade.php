<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Approve Audira Reader sign-in</title>
    <link rel="stylesheet" href="{{ asset('reader/reader.css') }}?v={{ config('audira.reader.version') }}">
</head>
<body>
<main id="app">
    <header class="bar"><div class="brand"><span class="mark">A</span><span>AUDIRA <em>Reader</em></span></div></header>
    <section class="pad center">
        @if ($state === 'pending' && $allowed)
            <h1>Sign in to Excel?</h1>
            <p class="muted">Excel is asking to use AUDIRA as <strong>{{ $user->name }}</strong> at <strong>{{ $user->firm?->name }}</strong>.</p>
            <p class="muted small">Approve only if Audira Reader in Excel shows this code:</p>
            <div class="code">{{ $pairing->user_code }}</div>
            <p class="muted small">{{ $pairing->device_label ?? 'Excel' }} · requested from {{ $pairing->requested_ip ?? 'unknown address' }}</p>
            @if ($errors->any())<div class="msg msg-error">{{ $errors->first() }}</div>@endif
            <form method="POST" action="{{ route('reader.decide', $pairing->uuid) }}" class="stack">
                @csrf
                <button class="btn btn-primary btn-block" name="decision" value="approve">Approve</button>
                <button class="btn btn-ghost" name="decision" value="deny">This wasn't me — deny</button>
            </form>
            <p class="muted small">The Excel session ends after {{ config('audira.reader.token_hours') }} hours. You can sign it out at any time from Account &amp; security.</p>
        @elseif ($state === 'pending')
            <h1>Not available</h1>
            <p class="muted">Your account cannot use Audira Reader. Ask your firm administrator.</p>
        @else
            <h1>This sign-in has ended</h1>
            <p class="muted">The code has expired or was already used. Go back to Excel and choose <strong>Sign in to AUDIRA</strong> again.</p>
        @endif
    </section>
</main>
</body>
</html>
