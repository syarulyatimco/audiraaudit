<?php

namespace Tests\Feature\Reader;

use App\Enums\EngagementRole;
use App\Enums\EngagementStatus;
use App\Enums\FirmRole;
use App\Enums\WorkingPaperStatus;
use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\DocumentCheckout;
use App\Models\WorkingPaper;
use App\Support\Spreadsheets\WorkbookStamp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 14 — opening, editing and saving workbooks from Excel (ADR-052, ADR-054). */
class ReaderWorkbookTest extends TestCase
{
    use ReaderTestHelpers;

    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        [$firm, $partner] = $this->makeFirm();
        $manager = $this->staff($firm, FirmRole::Manager);
        $senior = $this->staff($firm, FirmRole::Senior);
        $staff = $this->staff($firm);
        $eqr = $this->staff($firm, FirmRole::Partner);
        $outsider = $this->staff($firm);
        $engagement = $this->engagement($this->client($partner), $partner, [
            [$manager, EngagementRole::Manager], [$senior, EngagementRole::Senior], [$staff, EngagementRole::Staff], [$eqr, EngagementRole::EqrReviewer],
        ]);
        $this->ctx = compact('firm', 'partner', 'manager', 'senior', 'staff', 'eqr', 'outsider', 'engagement');
    }

    private function e(): string
    {
        return '/api/reader/engagements/'.$this->ctx['engagement']->uuid;
    }

    /** A signed-off working paper (prepared by staff, reviewed by manager) with a linked workbook. */
    private function reviewedPaperWithWorkbook(): array
    {
        ['staff' => $staff, 'manager' => $manager, 'engagement' => $eng] = $this->ctx;
        $base = "/engagements/{$eng->uuid}";
        $this->actingAs($staff)->post("{$base}/documents", ['file' => $this->xlsx(), 'category' => 'evidence', 'title' => 'Receivables lead'])->assertSessionHasNoErrors();
        $doc = Document::where('title', 'Receivables lead')->sole();
        $this->actingAs($staff)->post("{$base}/working-papers", ['reference' => 'f2', 'title' => 'Trade receivables', 'section' => 'fieldwork'])->assertRedirect();
        $wp = WorkingPaper::where('reference', 'F2')->sole();
        $this->actingAs($staff)->put("{$base}/working-papers/{$wp->uuid}", ['title' => 'Trade receivables', 'work_performed' => 'Agreed balances to confirmations.', 'conclusion' => 'Receivables are fairly stated.'])->assertSessionHasNoErrors();
        $this->actingAs($staff)->post("{$base}/working-papers/{$wp->uuid}/documents", ['document_id' => $doc->id])->assertSessionHasNoErrors();
        $this->actingAs($staff)->post("{$base}/working-papers/{$wp->uuid}/signoff", ['role' => 'preparer'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->post("{$base}/working-papers/{$wp->uuid}/signoff", ['role' => 'reviewer'])->assertSessionHasNoErrors();
        $this->assertSame(WorkingPaperStatus::Reviewed, $wp->fresh()->status);

        return [$wp->fresh(), $doc->fresh('currentVersion')];
    }

    public function test_engagement_list_is_limited_to_membership_and_tenant(): void
    {
        ['staff' => $staff, 'outsider' => $outsider, 'engagement' => $eng] = $this->ctx;
        [$otherFirm, $otherPartner] = $this->makeFirm();
        $foreign = $this->engagement($this->client($otherPartner), $otherPartner);

        $this->withHeaders($this->bearer($this->readerToken($staff)))->getJson('/api/reader/engagements')
            ->assertOk()->assertJsonCount(1, 'engagements')->assertJsonPath('engagements.0.id', $eng->uuid);

        $outsiderToken = $this->readerToken($outsider);
        $this->withHeaders($this->bearer($outsiderToken))->getJson('/api/reader/engagements')->assertOk()->assertJsonCount(0, 'engagements');
        $this->withHeaders($this->bearer($outsiderToken))->getJson($this->e())->assertForbidden();

        // Another firm's engagement does not exist as far as this token is concerned.
        $this->withHeaders($this->bearer($this->readerToken($staff)))->getJson('/api/reader/engagements/'.$foreign->uuid)->assertNotFound();
    }

    public function test_engagement_view_lists_papers_with_linked_workbooks(): void
    {
        [$wp, $doc] = $this->reviewedPaperWithWorkbook();
        $this->withHeaders($this->bearer($this->readerToken($this->ctx['senior'])))->getJson($this->e())
            ->assertOk()
            ->assertJsonPath('working_papers.0.reference', 'F2')
            ->assertJsonPath('working_papers.0.status', 'reviewed')
            ->assertJsonPath('working_papers.0.workbooks.0.id', $doc->uuid)
            ->assertJsonPath('working_papers.0.workbooks.0.version.available', true)
            ->assertJsonPath('permissions.canEditWorkbooks', true);
    }

    public function test_workbook_copy_is_stamped_logged_and_stored_evidence_is_unchanged(): void
    {
        [, $doc] = $this->reviewedPaperWithWorkbook();
        $v = $doc->currentVersion;
        $res = $this->withHeaders($this->bearer($this->readerToken($this->ctx['senior'])))
            ->get($this->e()."/documents/{$doc->uuid}/workbook?mode=read")
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Audira-Version', $v->uuid);

        $props = (new WorkbookStamp)->read($res->getContent());
        $this->assertSame($doc->uuid, $props['AudiraDocument']);
        $this->assertSame($v->uuid, $props['AudiraVersion']);
        $this->assertSame($this->ctx['engagement']->uuid, $props['AudiraEngagement']);

        // The stored version is the original upload, byte for byte.
        $this->assertSame($v->sha256, hash('sha256', Storage::disk('documents')->get($v->path)));
        $this->assertTrue(ActivityLog::where('event', 'document.downloaded')->where('properties->channel', 'excel')->exists());
    }

    public function test_non_workbooks_cannot_be_opened_or_checked_out(): void
    {
        ['staff' => $staff, 'engagement' => $eng] = $this->ctx;
        $pdf = UploadedFile::fake()->createWithContent('confirm.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->actingAs($staff)->post("/engagements/{$eng->uuid}/documents", ['file' => $pdf, 'category' => 'evidence', 'title' => 'Bank'])->assertSessionHasNoErrors();
        $doc = Document::sole();
        $token = $this->readerToken($staff);

        $this->withHeaders($this->bearer($token))->getJson($this->e()."/documents/{$doc->uuid}/workbook")->assertStatus(422);
        $this->withHeaders($this->bearer($token))->postJson($this->e()."/documents/{$doc->uuid}/checkout")->assertStatus(422);
    }

    public function test_checkout_save_cycle_invalidates_signoffs_and_releases_lock(): void
    {
        [$wp, $doc] = $this->reviewedPaperWithWorkbook();
        ['senior' => $senior, 'staff' => $staff, 'engagement' => $eng] = $this->ctx;
        $seniorToken = $this->readerToken($senior);
        $base = $doc->currentVersion->uuid;

        $this->withHeaders($this->bearer($seniorToken))->postJson($this->e()."/documents/{$doc->uuid}/checkout")
            ->assertCreated()->assertJsonPath('checkout.mine', true)->assertJsonPath('checkout.base_version', $base);

        // Pre-save status shows the sign-offs that a save would invalidate.
        $this->withHeaders($this->bearer($seniorToken))->getJson($this->e()."/documents/{$doc->uuid}")
            ->assertOk()->assertJsonCount(2, 'linked_papers.0.active_signoffs');

        // Nobody else can check out, upload from Excel or upload in the browser meanwhile.
        $staffToken = $this->readerToken($staff);
        $this->withHeaders($this->bearer($staffToken))->postJson($this->e()."/documents/{$doc->uuid}/checkout")
            ->assertStatus(409)->assertJson(['error' => 'checked_out', 'holder' => $senior->name]);
        $this->withHeaders($this->bearer($staffToken))->post($this->e()."/documents/{$doc->uuid}/versions", ['file' => $this->xlsx(), 'base_version' => $base])
            ->assertStatus(409)->assertJson(['error' => 'not_checked_out']);
        $this->actingAs($staff)->post("/engagements/{$eng->uuid}/documents/{$doc->uuid}/versions", ['file' => $this->xlsx()])->assertSessionHasErrors('file');

        // The holder saves from Excel.
        $this->withHeaders($this->bearer($seniorToken))->post($this->e()."/documents/{$doc->uuid}/versions", [
            'file' => $this->xlsx('lead-schedule.xlsx', 'Trade receivables (adjusted)'), 'base_version' => $base,
        ])->assertCreated()->assertJsonPath('version.number', 2)->assertJsonPath('checkout', null)->assertJsonPath('invalidated_papers.0', 'F2');

        $this->assertSame(2, $doc->fresh()->currentVersion->version_no);
        $this->assertSame(WorkingPaperStatus::Draft, $wp->fresh()->status);
        $this->assertSame(0, $wp->fresh()->activeSignoffs()->count());
        $this->assertNull($doc->fresh()->openCheckout());
        $this->assertSame('saved', DocumentCheckout::sole()->release_reason);

        // Saving again on the old base is refused even after a fresh checkout.
        $this->withHeaders($this->bearer($seniorToken))->postJson($this->e()."/documents/{$doc->uuid}/checkout")->assertCreated();
        $this->withHeaders($this->bearer($seniorToken))->post($this->e()."/documents/{$doc->uuid}/versions", ['file' => $this->xlsx(), 'base_version' => $base])
            ->assertStatus(409)->assertJson(['error' => 'stale_version', 'current_version' => 2]);
    }

    public function test_keep_checked_out_rebases_the_lock(): void
    {
        [, $doc] = $this->reviewedPaperWithWorkbook();
        $token = $this->readerToken($this->ctx['senior']);
        $this->withHeaders($this->bearer($token))->postJson($this->e()."/documents/{$doc->uuid}/checkout")->assertCreated();

        $v2 = $this->withHeaders($this->bearer($token))->post($this->e()."/documents/{$doc->uuid}/versions", [
            'file' => $this->xlsx(), 'base_version' => $doc->currentVersion->uuid, 'keep_checked_out' => '1',
        ])->assertCreated()->json('version.id');

        $this->withHeaders($this->bearer($token))->post($this->e()."/documents/{$doc->uuid}/versions", ['file' => $this->xlsx(), 'base_version' => $v2])
            ->assertCreated()->assertJsonPath('version.number', 3);
    }

    public function test_expired_locks_do_not_block_and_only_managers_force_release(): void
    {
        [, $doc] = $this->reviewedPaperWithWorkbook();
        ['senior' => $senior, 'staff' => $staff, 'manager' => $manager, 'engagement' => $eng] = $this->ctx;
        $this->withHeaders($this->bearer($this->readerToken($senior)))->postJson($this->e()."/documents/{$doc->uuid}/checkout")->assertCreated();

        // Staff cannot break the senior's lock; the manager can, from the browser.
        $this->withHeaders($this->bearer($this->readerToken($staff)))->deleteJson($this->e()."/documents/{$doc->uuid}/checkout")->assertForbidden();
        $this->actingAs($manager)->get("/engagements/{$eng->uuid}/documents/{$doc->uuid}")->assertOk()->assertSee('is editing this workbook in Excel');
        $this->actingAs($manager)->delete("/engagements/{$eng->uuid}/documents/{$doc->uuid}/checkout")->assertRedirect();
        $this->assertSame('forced', DocumentCheckout::sole()->release_reason);

        // An expired lock is closed automatically when someone else checks out.
        $this->withHeaders($this->bearer($this->readerToken($senior)))->postJson($this->e()."/documents/{$doc->uuid}/checkout")->assertCreated();
        DocumentCheckout::whereNull('released_at')->update(['expires_at' => now()->subMinute()]);
        $this->withHeaders($this->bearer($this->readerToken($staff)))->postJson($this->e()."/documents/{$doc->uuid}/checkout")
            ->assertCreated()->assertJsonPath('checkout.holder', $staff->name);
        $this->assertSame(1, DocumentCheckout::where('release_reason', 'expired')->count());
    }

    public function test_read_only_roles_and_locked_engagements_cannot_check_out(): void
    {
        [, $doc] = $this->reviewedPaperWithWorkbook();
        ['eqr' => $eqr, 'senior' => $senior, 'engagement' => $eng] = $this->ctx;

        $eqrToken = $this->readerToken($eqr);
        $this->withHeaders($this->bearer($eqrToken))->get($this->e()."/documents/{$doc->uuid}/workbook")->assertOk(); // may read
        $this->withHeaders($this->bearer($eqrToken))->postJson($this->e()."/documents/{$doc->uuid}/checkout")->assertForbidden();

        $eng->forceFill(['status' => EngagementStatus::Archived])->save();
        $this->withHeaders($this->bearer($this->readerToken($senior)))->postJson($this->e()."/documents/{$doc->uuid}/checkout")->assertStatus(422);
        $this->withHeaders($this->bearer($this->readerToken($senior)))->getJson($this->e())->assertJsonPath('engagement.locked', true)
            ->assertJsonPath('permissions.canEditWorkbooks', false);
    }

    public function test_new_workbook_from_excel_is_scanned_and_linked_to_a_paper(): void
    {
        [$wp] = $this->reviewedPaperWithWorkbook();
        $token = $this->readerToken($this->ctx['staff']);

        $id = $this->withHeaders($this->bearer($token))->post($this->e().'/workbooks', [
            'file' => $this->xlsx('ageing.xlsx'), 'title' => 'Receivables ageing', 'working_paper' => $wp->uuid,
        ])->assertCreated()->assertJsonPath('document.version.scan_status', 'clean')->json('document.id');

        $this->assertTrue($wp->fresh()->documents()->where('uuid', $id)->exists());
        $this->assertSame(WorkingPaperStatus::Draft, $wp->fresh()->status, 'Linking new evidence reopens the paper');

        // Disguised content is rejected exactly like a browser upload.
        $this->withHeaders($this->bearer($token))->post($this->e().'/workbooks', [
            'file' => UploadedFile::fake()->createWithContent('evil.xlsx', 'MZ this is not a workbook'), 'title' => 'x',
        ])->assertStatus(422);
    }

    public function test_signoffs_and_review_notes_from_excel_keep_segregation(): void
    {
        ['staff' => $staff, 'manager' => $manager, 'engagement' => $eng] = $this->ctx;
        $base = "/engagements/{$eng->uuid}";
        $this->actingAs($staff)->post("{$base}/working-papers", ['reference' => 'f9', 'title' => 'Cash', 'section' => 'fieldwork']);
        $wp = WorkingPaper::where('reference', 'F9')->sole();
        $this->actingAs($staff)->put("{$base}/working-papers/{$wp->uuid}", ['title' => 'Cash', 'work_performed' => 'Bank confirmations agreed.', 'conclusion' => 'Cash is fairly stated.']);
        $url = $this->e()."/working-papers/{$wp->uuid}";

        $staffToken = $this->readerToken($staff);
        $this->withHeaders($this->bearer($staffToken))->postJson("{$url}/signoff", ['role' => 'reviewer'])->assertForbidden();
        $this->withHeaders($this->bearer($staffToken))->postJson("{$url}/signoff", ['role' => 'preparer'])->assertOk()->assertJsonPath('working_paper.status', 'prepared');

        $managerToken = $this->readerToken($manager);
        $note = $this->withHeaders($this->bearer($managerToken))->postJson("{$url}/notes", ['body' => 'Please attach the bank reconciliation.'])
            ->assertCreated()->json('working_paper.notes.0.id');
        $this->withHeaders($this->bearer($staffToken))->postJson("{$url}/notes/{$note}/respond", ['response' => 'Attached.'])->assertOk();
        $this->withHeaders($this->bearer($staffToken))->postJson("{$url}/notes/{$note}/clear")->assertForbidden();
        $this->withHeaders($this->bearer($managerToken))->postJson("{$url}/notes/{$note}/clear")->assertOk()->assertJsonPath('working_paper.notes.0.status', 'cleared');
        $this->withHeaders($this->bearer($managerToken))->postJson("{$url}/signoff", ['role' => 'reviewer'])->assertOk()->assertJsonPath('working_paper.status', 'reviewed');
    }

    public function test_final_review_return_and_coaching_from_excel(): void
    {
        ['staff' => $staff, 'manager' => $manager, 'partner' => $partner, 'engagement' => $eng] = $this->ctx;
        $base = "/engagements/{$eng->uuid}";
        $this->actingAs($staff)->post("{$base}/working-papers", ['reference' => 'f7', 'title' => 'Payables', 'section' => 'fieldwork']);
        $wp = WorkingPaper::where('reference', 'F7')->sole();
        $this->actingAs($staff)->put("{$base}/working-papers/{$wp->uuid}", ['title' => 'Payables', 'work_performed' => 'Searched for unrecorded liabilities.', 'conclusion' => 'Payables are complete.']);
        $url = $this->e()."/working-papers/{$wp->uuid}";
        $staffT = $this->readerToken($staff);
        $managerT = $this->readerToken($manager);
        $partnerT = $this->readerToken($partner);

        $this->withHeaders($this->bearer($staffT))->postJson("{$url}/signoff", ['role' => 'preparer'])->assertOk();
        $this->withHeaders($this->bearer($managerT))->getJson($url)->assertOk()
            ->assertJsonPath('permissions.canReview', true)->assertJsonPath('permissions.canFinalReview', false)
            ->assertJsonPath('working_paper.hierarchy.final_review', 'Engagement partner');

        // Manager returns it with a reason; it comes back as a return note.
        $this->withHeaders($this->bearer($managerT))->postJson("{$url}/return", ['reason' => 'Add the post year-end payments search.'])
            ->assertOk()->assertJsonPath('working_paper.status', 'draft')->assertJsonPath('working_paper.notes.0.is_return', true);
        $note = $wp->reviewNotes()->sole();
        $this->withHeaders($this->bearer($staffT))->postJson("{$url}/notes/{$note->uuid}/respond", ['response' => 'Added at F7/3.'])->assertOk();
        $this->withHeaders($this->bearer($managerT))->postJson("{$url}/notes/{$note->uuid}/clear")->assertOk();

        $this->withHeaders($this->bearer($staffT))->postJson("{$url}/signoff", ['role' => 'preparer'])->assertOk();
        $this->withHeaders($this->bearer($managerT))->postJson("{$url}/signoff", ['role' => 'reviewer'])->assertOk();
        $this->withHeaders($this->bearer($managerT))->postJson("{$url}/signoff", ['role' => 'final_reviewer'])->assertForbidden();
        $this->withHeaders($this->bearer($partnerT))->postJson("{$url}/signoff", ['role' => 'final_reviewer'])->assertOk()
            ->assertJsonPath('working_paper.status', 'final_reviewed')->assertJsonCount(3, 'working_paper.signoffs');

        // Coaching note for the preparer; only they can mark it read.
        $res = $this->withHeaders($this->bearer($managerT))->postJson("{$url}/coaching-notes", ['body' => 'Start the liabilities search earlier.', 'coachee' => $staff->uuid])
            ->assertCreated()->assertJsonPath('working_paper.coaching_notes.0.coachee', $staff->name);
        $c = $res->json('working_paper.coaching_notes.0.id');
        $this->assertSame('final_reviewed', $wp->fresh()->status->value, 'Coaching never reopens a paper');
        $this->withHeaders($this->bearer($partnerT))->postJson("{$url}/coaching-notes/{$c}/read")->assertForbidden();
        $this->withHeaders($this->bearer($staffT))->getJson($url)->assertJsonPath('working_paper.coaching_notes.0.can_mark_read', true);
        $this->withHeaders($this->bearer($staffT))->postJson("{$url}/coaching-notes/{$c}/read")->assertOk()->assertJsonPath('working_paper.coaching_notes.0.read', true);
    }
}
