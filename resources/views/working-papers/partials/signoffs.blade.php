{{-- Sign-off panel (three levels, ADR-055): $wp, $engagement, $canPrepare, $canReview, $canFinalReview, $canReturn --}}
@php
    $S = \App\Enums\WorkingPaperStatus::class;
    $active = $wp->signoffs->whereNull('invalidated_at');
    $preparer = $active->firstWhere('role', 'preparer');
    $reviewer = $active->firstWhere('role', 'reviewer');
    $finalReviewer = $active->firstWhere('role', 'final_reviewer');
    $history = $wp->signoffs->whereNotNull('invalidated_at');
    $me = auth()->id();
    $signedByMe = in_array($me, [$preparer?->user_id, $reviewer?->user_id], true);
    $levels = [
        'preparer' => [$preparer, 'Prepared by', 'Mark as prepared', ($canPrepare ?? false) && $wp->status === $S::Draft],
        'reviewer' => [$reviewer, 'Reviewed by', 'Mark as reviewed', ($canReview ?? false) && $wp->status === $S::Prepared && $preparer?->user_id !== $me],
        'final_reviewer' => [$finalReviewer, 'Final review by', 'Sign final review', ($canFinalReview ?? false) && $wp->status === $S::Reviewed && ! $signedByMe],
    ];
    $mayReturn = ($canReturn ?? false) && $wp->status !== $S::Draft && $preparer?->user_id !== $me;
@endphp
<div class="card" x-data="{ returning: false }">
    <div class="card-header"><h2 class="card-title">Sign-off</h2><x-status :value="$wp->status" /></div>
    <div class="card-body space-y-3">
        @foreach ($levels as $role => [$s, $label, $action, $allowed])
            <div class="flex items-start justify-between gap-3 rounded-md border border-navy-50 px-3 py-2.5">
                <div>
                    <div class="text-2xs font-semibold uppercase tracking-wider text-ink-500">{{ $loop->iteration }}. {{ $label }}</div>
                    @if ($s)
                        <div class="text-sm font-medium text-navy-900">{{ $s->user->name }}</div>
                        <div class="text-xs text-ink-500">{{ local_time($s->signed_at) }}</div>
                    @else
                        <div class="text-sm text-ink-400">Not signed</div>
                    @endif
                </div>
                @if (! $s && $allowed)
                    <form method="POST" action="{{ route('working-papers.signoff', [$engagement, $wp]) }}">@csrf<input type="hidden" name="role" value="{{ $role }}"><button class="btn-accent btn-sm">{{ $action }}</button></form>
                @endif
            </div>
        @endforeach

        @if ($mayReturn)
            <div>
                <button type="button" class="btn-secondary btn-sm w-full" x-show="! returning" @click="returning = true">Return to preparer</button>
                <form method="POST" action="{{ route('working-papers.return', [$engagement, $wp]) }}" class="space-y-2" x-show="returning" x-cloak>
                    @csrf
                    <label for="return-reason" class="label">What needs to be done?</label>
                    <textarea id="return-reason" name="reason" rows="3" maxlength="5000" class="input" required placeholder="e.g. Agree the export receivables to the confirmations received after year end."></textarea>
                    @error('reason')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    <p class="text-xs text-ink-500">All sign-offs are withdrawn, the paper goes back to draft and your reason becomes a review note the preparer must answer.</p>
                    <div class="flex gap-2"><button class="btn-danger btn-sm">Return paper</button><button type="button" class="btn-ghost btn-sm" @click="returning = false">Cancel</button></div>
                </form>
            </div>
        @endif

        @if ($wp->content_hash)
            <p class="break-all font-mono text-2xs text-ink-400" title="SHA-256 of the content each sign-off attests to">Content hash {{ substr($wp->content_hash, 0, 16) }}…</p>
        @endif
        @if ($history->isNotEmpty())
            <details class="text-xs text-ink-500">
                <summary class="cursor-pointer select-none">{{ $history->count() }} superseded sign-off{{ $history->count() > 1 ? 's' : '' }}</summary>
                <ul class="mt-2 space-y-1.5">
                    @foreach ($history as $h)
                        <li><span class="font-medium text-ink-700">{{ $h->user->name }}</span> ({{ str_replace('_', ' ', $h->role) }}) {{ local_time($h->signed_at) }} — invalidated {{ local_time($h->invalidated_at) }}: {{ $h->invalidation_reason }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>
</div>
