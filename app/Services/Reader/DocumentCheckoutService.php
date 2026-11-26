<?php

namespace App\Services\Reader;

use App\Models\Document;
use App\Models\DocumentCheckout;
use App\Models\DocumentVersion;
use App\Models\User;
use App\Services\Documents\DocumentService;
use App\Support\Audit\ActivityLogger;
use App\Support\Authorization\Permissions;
use App\Support\EngagementGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edit locks for workbooks opened in Excel (ADR-054).
 *
 * - One open checkout per document (DB partial unique index); an expired lock is closed before a new
 *   one is taken, so a forgotten laptop never blocks the team for longer than checkout_hours.
 * - A save must name the version it was based on. If anyone has added a version since, the save is
 *   refused (409) rather than silently replacing their work.
 * - Saving goes through DocumentService::addVersion, so hashing, the malware scan and sign-off
 *   invalidation of linked working papers apply exactly as for a browser upload.
 */
class DocumentCheckoutService
{
    public function __construct(private DocumentService $documents, private ActivityLogger $logger) {}

    public function checkout(Document $document, User $actor): DocumentCheckout
    {
        $this->assertEditableWorkbook($document, $actor);

        return DB::transaction(function () use ($document, $actor) {
            Document::whereKey($document->id)->lockForUpdate()->first();
            $this->closeExpired($document);

            $open = DocumentCheckout::where('document_id', $document->id)->whereNull('released_at')->with('user')->first();
            if ($open && $open->user_id !== $actor->id) {
                throw new CheckoutConflict('checked_out', "{$open->user?->name} is editing this workbook in Excel (since {$open->checked_out_at->format('j M Y H:i')}).", [
                    'holder' => $open->user?->name, 'since' => $open->checked_out_at->toIso8601String(), 'expires_at' => $open->expires_at->toIso8601String(),
                ]);
            }

            $current = $document->currentVersion()->first();
            if ($open) { // same user re-opening: extend and re-base on the current version
                $open->forceFill(['expires_at' => $this->expiry(), 'base_version_id' => $current->id])->save();

                return $open->fresh(['user', 'baseVersion']);
            }

            $checkout = new DocumentCheckout([
                'document_id' => $document->id, 'user_id' => $actor->id, 'base_version_id' => $current->id,
                'channel' => 'excel', 'checked_out_at' => now(), 'expires_at' => $this->expiry(),
            ]);
            $checkout->firm_id = $document->firm_id;
            $checkout->save();

            $this->logger->log('document.checked_out', "Checked out {$document->title} for editing in Excel", $document,
                ['version' => $current->version_no, 'checkout' => $checkout->uuid], $actor);

            return $checkout->fresh(['user', 'baseVersion']);
        });
    }

    /**
     * Upload the workbook from Excel as a new version.
     *
     * @return array{version: DocumentVersion, checkout: ?DocumentCheckout}
     */
    public function save(Document $document, UploadedFile $file, string $baseVersionUuid, bool $keepCheckedOut, User $actor): array
    {
        $this->assertEditableWorkbook($document, $actor);

        return DB::transaction(function () use ($document, $file, $baseVersionUuid, $keepCheckedOut, $actor) {
            $doc = Document::whereKey($document->id)->lockForUpdate()->first();
            $checkout = DocumentCheckout::where('document_id', $doc->id)->open()->first();

            if (! $checkout || $checkout->user_id !== $actor->id) {
                throw new CheckoutConflict('not_checked_out', 'Check the workbook out before saving it to AUDIRA. Your edit lock may have expired or been released.');
            }
            $current = DocumentVersion::find($doc->current_version_id);
            if ($current?->uuid !== $baseVersionUuid) {
                throw new CheckoutConflict('stale_version', "A newer version (v{$current?->version_no}) was added to AUDIRA after you opened this workbook. Save your copy locally and reconcile the changes before uploading.", [
                    'current_version' => $current?->version_no,
                ]);
            }

            $version = $this->documents->addVersion($doc, $file, $actor);

            if ($keepCheckedOut) {
                $checkout->forceFill(['base_version_id' => $version->id, 'expires_at' => $this->expiry()])->save();
            } else {
                $this->close($checkout, $actor, 'saved');
            }

            return ['version' => $version, 'checkout' => $keepCheckedOut ? $checkout->fresh(['user', 'baseVersion']) : null];
        });
    }

    /** Release a lock: the holder may always release; partners/managers may force-release (logged). */
    public function release(Document $document, User $actor): void
    {
        DB::transaction(function () use ($document, $actor) {
            $checkout = DocumentCheckout::where('document_id', $document->id)->whereNull('released_at')->lockForUpdate()->first();
            if (! $checkout) {
                return;
            }
            if ($checkout->user_id === $actor->id) {
                $this->close($checkout, $actor, 'released');

                return;
            }
            if (! Permissions::allowsOnEngagement($actor, $document->engagement, 'engagement.release_checkouts')) {
                throw new AuthorizationException('Only the person editing the workbook, the manager or the engagement partner can release it.');
            }
            $this->close($checkout, $actor, 'forced');
        });
    }

    private function close(DocumentCheckout $checkout, User $actor, string $reason): void
    {
        $checkout->forceFill(['released_at' => now(), 'release_reason' => $reason, 'released_by' => $actor->id])->save();
        $title = $checkout->document?->title ?? 'workbook';
        $this->logger->log('document.checkout_released', "Excel edit lock on {$title} ended ({$reason})", $checkout->document,
            ['checkout' => $checkout->uuid, 'reason' => $reason, 'holder' => $checkout->user_id], $actor);
    }

    private function closeExpired(Document $document): void
    {
        DocumentCheckout::where('document_id', $document->id)->whereNull('released_at')->where('expires_at', '<=', now())
            ->update(['released_at' => DB::raw('expires_at'), 'release_reason' => 'expired', 'updated_at' => now()]);
    }

    private function assertEditableWorkbook(Document $document, User $actor): void
    {
        $engagement = $document->engagement;
        EngagementGuard::assertEditable($engagement);
        if (! Permissions::allowsOnEngagement($actor, $engagement, 'engagement.upload_documents')) {
            throw new AuthorizationException('You can open this workbook read-only, but your engagement role cannot edit documents.');
        }
        if ($document->archived_at) {
            throw ValidationException::withMessages(['document' => 'Archived documents cannot be edited.']);
        }
        if (! $document->loadMissing('currentVersion')->isWorkbook()) {
            throw ValidationException::withMessages(['document' => 'Only .xlsx workbooks can be edited in Excel.']);
        }
    }

    private function expiry(): \Illuminate\Support\Carbon
    {
        return now()->addHours((int) config('audira.reader.checkout_hours', 8));
    }
}
