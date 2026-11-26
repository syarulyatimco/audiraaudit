{{-- Coaching notes (ADR-056): kept in the file, visible to the team, never block sign-off. --}}
@php $coachable = $engagement->members->reject(fn ($m) => $m->user_id === auth()->id() || $m->role === \App\Enums\EngagementRole::EqrReviewer); @endphp
<div class="card">
    <div class="card-header"><h2 class="card-title">Coaching notes</h2><span class="text-xs text-ink-500">Don't block sign-off</span></div>
    <div class="card-body space-y-3">
        @forelse ($wp->coachingNotes as $c)
            <div class="rounded-md border border-teal-100 bg-teal-50/40 px-3 py-2.5">
                <div class="flex flex-wrap items-center gap-2 text-xs text-ink-500">
                    <span class="font-medium text-navy-900">{{ $c->author->name }}</span>
                    <span>→ {{ $c->coachee?->name ?? 'Team' }}</span>
                    <span>· {{ local_time($c->created_at) }}</span>
                    @if ($c->acknowledged_at)<span class="badge badge-success">Read{{ $c->acknowledger ? ' by '.$c->acknowledger->name : '' }}</span>@endif
                </div>
                <p class="mt-1 whitespace-pre-line text-sm text-ink-700">{{ $c->body }}</p>
                @php $mine = $c->coachee_id ? $c->coachee_id === auth()->id() : ($c->author_id !== auth()->id() && $engagement->roleOf(auth()->user())); @endphp
                @if (! $c->acknowledged_at && $mine)
                    <form method="POST" action="{{ route('working-papers.coaching.read', [$engagement, $wp, $c]) }}" class="mt-2">@csrf<button class="btn-secondary btn-sm">Mark as read</button></form>
                @endif
            </div>
        @empty
            <p class="text-sm text-ink-500">No coaching notes yet.</p>
        @endforelse

        @if ($canCoach ?? false)
            <form method="POST" action="{{ route('working-papers.coaching.store', [$engagement, $wp]) }}" class="space-y-2 border-t border-navy-50 pt-3">
                @csrf
                <label for="coach-body" class="label">Add a coaching note</label>
                <textarea id="coach-body" name="body" rows="3" maxlength="5000" class="input" required placeholder="Tips for next time — e.g. how to set up the confirmation tracker."></textarea>
                @error('body')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                <div class="flex items-end gap-2">
                    <div class="flex-1">
                        <label for="coach-who" class="label">For</label>
                        <select id="coach-who" name="coachee" class="input">
                            <option value="">Whole team</option>
                            @foreach ($coachable as $m)
                                <option value="{{ $m->user_id }}" @selected($m->user_id === $preparerId)>{{ $m->user->name }} ({{ $m->role->label() }})</option>
                            @endforeach
                        </select>
                    </div>
                    <button class="btn-primary btn-sm">Add note</button>
                </div>
                <p class="text-xs text-ink-500">Kept in the audit file and can't be edited or deleted.</p>
            </form>
        @endif
    </div>
</div>
