<?php

namespace App\Http\Controllers\Api\Reader;

use App\Enums\DocumentCategory;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\Engagement;
use App\Rules\ContentMatchesExtension;
use App\Services\Documents\DocumentService;
use App\Services\Reader\DocumentCheckoutService;
use App\Services\Reader\ReaderPresenter;
use App\Services\Reader\ReaderWorkbookService;
use App\Services\WorkingPapers\WorkingPaperService;
use App\Support\Authorization\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ReaderDocumentController extends Controller
{
    public function __construct(private DocumentCheckoutService $checkouts, private ReaderWorkbookService $workbooks) {}

    /** Status used by the pane before saving: current version, lock and which sign-offs a save would invalidate. */
    public function show(Request $request, Engagement $engagement, Document $document): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $document->load(['currentVersion', 'workingPapers.activeSignoffs.user']);

        return response()->json([
            'document' => ReaderPresenter::document($document),
            'engagement' => ReaderPresenter::engagement($engagement),
            'permissions' => ReaderPresenter::permissions($request, $engagement),
            'linked_papers' => $document->workingPapers->map(fn ($wp) => [
                'id' => $wp->uuid, 'reference' => $wp->reference, 'title' => $wp->title, 'status' => $wp->status->value,
                'active_signoffs' => $wp->activeSignoffs->map(fn ($s) => ['role' => $s->role, 'by' => $s->user?->name])->values(),
            ])->values(),
        ]);
    }

    public function workbook(Request $request, Engagement $engagement, Document $document): Response
    {
        Gate::authorize('view', $engagement);
        $mode = $request->validate(['mode' => ['nullable', 'in:read,edit']])['mode'] ?? 'read';
        $copy = $this->workbooks->openCopy($document, $request->user(), $mode === 'edit');

        return response($copy['bytes'], 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.(Str::ascii($copy['name']) ?: 'workbook.xlsx').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Audira-Version' => $copy['version']->uuid,
        ]);
    }

    public function checkout(Request $request, Engagement $engagement, Document $document): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $checkout = $this->checkouts->checkout($document, $request->user());

        return response()->json(['checkout' => ReaderPresenter::checkout($checkout)], 201);
    }

    public function release(Request $request, Engagement $engagement, Document $document): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $this->checkouts->release($document, $request->user());

        return response()->json(['ok' => true]);
    }

    public function save(Request $request, Engagement $engagement, Document $document): JsonResponse
    {
        Gate::authorize('view', $engagement);
        $data = $request->validate([
            'file' => $this->fileRules(),
            'base_version' => ['required', 'uuid'],
            'keep_checked_out' => ['nullable', 'boolean'],
        ]);

        // Papers whose sign-offs this save will void (reported back so the pane can say so).
        $signedPapers = $document->workingPapers()->whereHas('activeSignoffs')->orderBy('reference')->pluck('reference')->values();
        $result = $this->checkouts->save($document, $request->file('file'), $data['base_version'], (bool) ($data['keep_checked_out'] ?? false), $request->user());
        $document->refresh()->load('currentVersion');

        return response()->json([
            'document' => ReaderPresenter::document($document),
            'version' => ['id' => $result['version']->uuid, 'number' => $result['version']->version_no, 'scan_status' => $result['version']->fresh()->scan_status->value],
            'checkout' => $result['checkout'] ? ReaderPresenter::checkout($result['checkout']) : null,
            'invalidated_papers' => $signedPapers,
        ], 201);
    }

    /** Save the open workbook to AUDIRA as a new document, optionally linked to a working paper. */
    public function store(Request $request, Engagement $engagement, DocumentService $documents, WorkingPaperService $papers): JsonResponse
    {
        Gate::authorize('view', $engagement);
        abort_unless(! $engagement->status->isLocked() && Permissions::allowsOnEngagement($request->user(), $engagement, 'engagement.upload_documents'), 403);
        $data = $request->validate([
            'file' => $this->fileRules(),
            'title' => ['required', 'string', 'max:200'],
            'working_paper' => ['nullable', 'uuid'],
        ]);
        $wp = isset($data['working_paper']) ? $engagement->workingPapers()->where('uuid', $data['working_paper'])->firstOrFail() : null;

        $document = DB::transaction(function () use ($documents, $papers, $engagement, $data, $request, $wp) {
            $document = $documents->upload($engagement, $request->file('file'), $data['title'], DocumentCategory::Evidence, 'Saved from Excel (Audira Reader).', $request->user());
            if ($wp) {
                $papers->linkDocument($wp, $document, $request->user());
            }

            return $document;
        });

        return response()->json(['document' => ReaderPresenter::document($document->fresh('currentVersion'))], 201);
    }

    /** @return list<mixed> */
    private function fileRules(): array
    {
        return ['required', 'file', 'max:'.config('audira.documents.max_kb'), 'extensions:'.implode(',', config('audira.reader.extensions')), new ContentMatchesExtension];
    }
}
