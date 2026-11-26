<?php

namespace App\Http\Controllers\Api\Reader;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\Engagement;
use App\Services\Reader\ReaderPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ReaderEngagementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Engagement::class);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? null;
        $like = $q !== null ? '%'.addcslashes($q, '%_\\').'%' : null;

        $engagements = Engagement::visibleTo($request->user())->with('client')
            ->when($like, fn ($query) => $query->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('code', 'ilike', $like)
                ->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', $like))))
            ->orderByDesc('period_end')->limit(50)->get();

        return response()->json(['engagements' => $engagements->map(fn ($e) => ReaderPresenter::engagement($e))->values()]);
    }

    /** Working papers with their linked workbooks, plus workbooks not yet linked to any paper. */
    public function show(Request $request, Engagement $engagement): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $engagement->load('client');

        $papers = $engagement->workingPapers()
            ->with(['activeSignoffs.user', 'documents.currentVersion'])
            ->withCount(['reviewNotes as open_notes_count' => fn ($q) => $q->where('status', '!=', 'cleared')])
            ->orderBy('reference')->get();

        $linkedIds = $papers->flatMap(fn ($p) => $p->documents->pluck('id'))->unique();
        $unlinked = $engagement->documents()->active()->with('currentVersion')->whereNotIn('id', $linkedIds)->orderBy('title')->get()
            ->filter(fn (Document $d) => $d->isWorkbook());

        return response()->json([
            'engagement' => ReaderPresenter::engagement($engagement),
            'permissions' => ReaderPresenter::permissions($request, $engagement),
            'working_papers' => $papers->map(fn ($p) => ReaderPresenter::workingPaperSummary($p))->values(),
            'other_workbooks' => $unlinked->map(fn ($d) => ReaderPresenter::document($d))->values(),
        ]);
    }
}
