<?php

namespace App\Services\Reader;

use App\Http\Controllers\WorkingPapers\WorkingPaperController;
use App\Models\CoachingNote;
use App\Models\Document;
use App\Models\DocumentCheckout;
use App\Models\Engagement;
use App\Models\ReviewNote;
use App\Models\User;
use App\Models\WorkingPaper;
use App\Services\WorkingPapers\SignoffHierarchy;
use App\Support\Authorization\Permissions;
use Illuminate\Http\Request;

/** JSON shapes returned to the Excel add-in. Only fields the pane displays; never storage paths or hashes of secrets. */
class ReaderPresenter
{
    /** @return array<string, mixed> */
    public static function user(User $user): array
    {
        return ['name' => $user->name, 'email' => $user->email, 'firm' => $user->firm?->name, 'role' => $user->roleLabel()];
    }

    /** @return array<string, mixed> */
    public static function engagement(Engagement $e): array
    {
        return [
            'id' => $e->uuid, 'code' => $e->code, 'name' => $e->name,
            'client' => $e->client?->name,
            'period_end' => $e->period_end?->toDateString(),
            'status' => $e->status->value, 'status_label' => $e->status->label(),
            'locked' => $e->status->isLocked(),
        ];
    }

    /** @return array<string, mixed> */
    public static function permissions(Request $request, Engagement $e): array
    {
        $u = $request->user();
        $locked = $e->status->isLocked();

        return [
            ...WorkingPaperController::permissionsFor($request, $e),
            'canEditWorkbooks' => ! $locked && Permissions::allowsOnEngagement($u, $e, 'engagement.upload_documents'),
            'canReleaseCheckouts' => ! $locked && Permissions::allowsOnEngagement($u, $e, 'engagement.release_checkouts'),
        ];
    }

    /** @return array<string, mixed> */
    public static function workingPaperSummary(WorkingPaper $wp): array
    {
        return [
            'id' => $wp->uuid, 'reference' => $wp->reference, 'title' => $wp->title,
            'section' => $wp->section->value, 'section_label' => $wp->section->label(),
            'status' => $wp->status->value, 'status_label' => $wp->status->label(),
            'signoffs' => $wp->activeSignoffs->map(fn ($s) => ['role' => $s->role, 'by' => $s->user?->name, 'by_me' => $s->user_id === auth()->id(), 'at' => $s->signed_at?->toIso8601String()])->values(),
            'open_notes' => (int) ($wp->open_notes_count ?? $wp->openNotesCount()),
            'workbooks' => $wp->documents->filter(fn (Document $d) => $d->archived_at === null && $d->isWorkbook())
                ->map(fn (Document $d) => self::document($d))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public static function workingPaper(WorkingPaper $wp, User $viewer, ?Engagement $engagement = null): array
    {
        $engagement ??= $wp->engagement;
        $preparerId = $wp->signerFor('preparer') ?? $wp->created_by;

        return [
            ...self::workingPaperSummary($wp),
            'hierarchy' => collect(app(SignoffHierarchy::class)->for($engagement))->map(fn ($roles) => SignoffHierarchy::label($roles)),
            'coaching_notes' => $wp->coachingNotes->map(fn (CoachingNote $c) => [
                'id' => $c->uuid, 'body' => $c->body, 'author' => $c->author?->name, 'coachee' => $c->coachee?->name,
                'at' => $c->created_at?->toIso8601String(), 'read' => $c->acknowledged_at !== null, 'read_by' => $c->acknowledger?->name,
                'can_mark_read' => $c->acknowledged_at === null && ($c->coachee_id !== null ? $c->coachee_id === $viewer->id : ($c->author_id !== $viewer->id)),
            ])->values(),
            'team' => $engagement->members->filter(fn ($m) => $m->user_id !== $viewer->id && $m->role->value !== 'eqr_reviewer')
                ->map(fn ($m) => ['id' => $m->user->uuid, 'name' => $m->user->name, 'role' => $m->role->label(), 'is_preparer' => $m->user_id === $preparerId])->values(),
            'objective' => $wp->objective,
            'conclusion' => $wp->conclusion,
            'notes' => $wp->reviewNotes->map(fn (ReviewNote $n) => [
                'id' => $n->uuid, 'body' => $n->body, 'status' => $n->status->value,
                'raised_by' => $n->raiser?->name, 'raised_at' => $n->created_at?->toIso8601String(),
                'response' => $n->response, 'responded_by' => $n->responder?->name,
                'can_clear' => $n->raised_by === $viewer->id, 'is_return' => (bool) $n->is_return,
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public static function document(Document $d): array
    {
        $v = $d->currentVersion;
        $checkout = $d->openCheckout();

        return [
            'id' => $d->uuid, 'title' => $d->title,
            'version' => $v ? [
                'id' => $v->uuid, 'number' => $v->version_no, 'file_name' => $v->original_name,
                'size' => $v->sizeLabel(), 'uploaded_at' => $v->created_at?->toIso8601String(),
                'scan_status' => $v->scan_status->value, 'available' => $v->isDownloadable(),
            ] : null,
            'checkout' => $checkout ? self::checkout($checkout) : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function checkout(DocumentCheckout $c): array
    {
        return [
            'id' => $c->uuid, 'holder' => $c->user?->name, 'mine' => $c->user_id === auth()->id(),
            'since' => $c->checked_out_at->toIso8601String(), 'expires_at' => $c->expires_at->toIso8601String(),
            'base_version' => $c->baseVersion?->uuid,
        ];
    }
}
