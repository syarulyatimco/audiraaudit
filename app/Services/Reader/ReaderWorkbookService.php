<?php

namespace App\Services\Reader;

use App\Models\Document;
use App\Models\User;
use App\Support\Audit\ActivityLogger;
use App\Support\Spreadsheets\WorkbookStamp;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Produces the stamped copy of a workbook that the add-in opens in Excel (ADR-054). */
class ReaderWorkbookService
{
    public function __construct(private WorkbookStamp $stamp, private ActivityLogger $logger) {}

    /** @return array{bytes: string, name: string, version: \App\Models\DocumentVersion} */
    public function openCopy(Document $document, User $actor, bool $forEdit): array
    {
        $document->loadMissing(['currentVersion', 'engagement']);
        $version = $document->currentVersion;
        if (! $version || ! $document->isWorkbook()) {
            throw ValidationException::withMessages(['document' => 'Only .xlsx workbooks can be opened in Excel.']);
        }
        if (! $version->isDownloadable()) {
            abort(423, 'This workbook is not available until the malware scan has passed.');
        }

        $bytes = Storage::disk($version->disk)->get($version->path);
        if ($bytes === null || hash('sha256', $bytes) !== $version->sha256) {
            // Integrity failure: never hand Excel a file that differs from the recorded evidence.
            abort(409, 'The stored file does not match its recorded hash. Contact your firm administrator.');
        }

        $stamped = $this->stamp->stamp($bytes, [
            'AudiraHost' => rtrim((string) config('app.url'), '/'),
            'AudiraEngagement' => $document->engagement->uuid,
            'AudiraDocument' => $document->uuid,
            'AudiraVersion' => $version->uuid,
            'AudiraVersionNo' => (string) $version->version_no,
            'AudiraTitle' => mb_substr($document->title, 0, 200),
        ]);

        $this->logger->log('document.downloaded', "Opened {$document->title} v{$version->version_no} in Excel".($forEdit ? ' for editing' : ' (read-only)'), $document,
            ['version' => $version->version_no, 'channel' => 'excel', 'mode' => $forEdit ? 'edit' : 'read'], $actor);

        return ['bytes' => $stamped, 'name' => $version->original_name, 'version' => $version];
    }
}
