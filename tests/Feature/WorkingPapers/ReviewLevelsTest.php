<?php

namespace Tests\Feature\WorkingPapers;

use App\Enums\EngagementRole;
use App\Enums\FirmRole;
use App\Enums\WorkingPaperStatus;
use App\Models\ActivityLog;
use App\Models\CoachingNote;
use App\Models\ReviewNote;
use App\Models\WorkingPaper;
use App\Services\Completion\CompletionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 15 — final review, returning papers, per-engagement sign-off hierarchy, coaching notes (ADR-055, ADR-056). */
class ReviewLevelsTest extends TestCase
{
    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        [$firm, $partner] = $this->makeFirm();
        $manager = $this->staff($firm, FirmRole::Manager);
        $senior = $this->staff($firm, FirmRole::Senior);
        $staff = $this->staff($firm);
        $eqr = $this->staff($firm, FirmRole::Partner);
        $engagement = $this->engagement($this->client($partner), $partner, [
            [$manager, EngagementRole::Manager], [$senior, EngagementRole::Senior], [$staff, EngagementRole::Staff], [$eqr, EngagementRole::EqrReviewer],
        ]);
        $this->ctx = compact('firm', 'partner', 'manager', 'senior', 'staff', 'eqr', 'engagement');
    }

    private function url(string $suffix = ''): string
    {
        return "/engagements/{$this->ctx['engagement']->uuid}/working-papers".$suffix;
    }

    private function paper(string $ref = 'f1'): WorkingPaper
    {
        $staff = $this->ctx['staff'];
        $this->actingAs($staff)->post($this->url(), ['reference' => $ref, 'title' => 'Revenue cut-off', 'section' => 'fieldwork'])->assertRedirect();
        $wp = WorkingPaper::where('reference', strtoupper($ref))->sole();
        $this->actingAs($staff)->put($this->url("/{$wp->uuid}"), ['title' => 'Revenue cut-off', 'work_performed' => 'Tested 25 invoices.', 'conclusion' => 'Cut-off is appropriate.'])->assertSessionHasNoErrors();

        return $wp->fresh();
    }

    private function sign(WorkingPaper $wp, $user, string $role)
    {
        return $this->actingAs($user)->post($this->url("/{$wp->uuid}/signoff"), ['role' => $role]);
    }

    public function test_three_levels_with_three_different_people(): void
    {
        ['staff' => $staff, 'manager' => $manager, 'partner' => $partner] = $this->ctx;
        $wp = $this->paper();

        $this->sign($wp, $partner, 'final_reviewer')->assertSessionHasErrors('signoff'); // not reviewed yet
        $this->sign($wp, $staff, 'preparer')->assertSessionHasNoErrors();
        $this->sign($wp, $manager, 'reviewer')->assertSessionHasNoErrors();
        $this->sign($wp, $manager, 'final_reviewer')->assertForbidden(); // managers are not in the default final-review level
        $this->sign($wp, $partner, 'final_reviewer')->assertSessionHasNoErrors();

        $wp->refresh();
        $this->assertSame(WorkingPaperStatus::FinalReviewed, $wp->status);
        $this->assertEqualsCanonicalizing(['preparer', 'reviewer', 'final_reviewer'], $wp->activeSignoffs()->pluck('role')->all());
        $this->assertTrue(ActivityLog::where('event', 'wp.final_reviewed')->exists());

        // Any content change sends the paper back to draft and withdraws all three.
        $this->actingAs($staff)->put($this->url("/{$wp->uuid}"), ['title' => 'Revenue cut-off', 'work_performed' => 'Tested 30 invoices.', 'conclusion' => 'Cut-off is appropriate.']);
        $this->assertSame(WorkingPaperStatus::Draft, $wp->fresh()->status);
        $this->assertSame(0, $wp->fresh()->activeSignoffs()->count());
    }

    public function test_the_reviewer_cannot_also_do_the_final_review(): void
    {
        ['staff' => $staff, 'partner' => $partner, 'manager' => $manager] = $this->ctx;
        $wp = $this->paper();
        $this->sign($wp, $staff, 'preparer');
        $this->sign($wp, $partner, 'reviewer')->assertSessionHasNoErrors(); // partners may review by default
        $this->sign($wp, $partner, 'final_reviewer')->assertForbidden();
        $this->assertSame(WorkingPaperStatus::Reviewed, $wp->fresh()->status);
    }

    public function test_engagement_hierarchy_decides_who_signs_each_level(): void
    {
        ['senior' => $senior, 'staff' => $staff, 'manager' => $manager, 'partner' => $partner, 'engagement' => $e] = $this->ctx;

        // Staff cannot change it; the manager (who manages the team) can.
        $this->actingAs($staff)->put("/engagements/{$e->uuid}/signoff-hierarchy", ['hierarchy' => ['prepare' => ['staff'], 'review' => ['senior'], 'final_review' => ['manager']]])->assertForbidden();
        $this->actingAs($manager)->put("/engagements/{$e->uuid}/signoff-hierarchy", ['hierarchy' => ['prepare' => ['staff'], 'review' => ['senior'], 'final_review' => []]])
            ->assertSessionHasErrors('hierarchy.final_review');
        $this->actingAs($manager)->put("/engagements/{$e->uuid}/signoff-hierarchy", ['hierarchy' => ['prepare' => ['staff'], 'review' => ['senior'], 'final_review' => ['manager', 'eqr_reviewer']]])
            ->assertSessionHasErrors();
        $this->actingAs($manager)->put("/engagements/{$e->uuid}/signoff-hierarchy", ['hierarchy' => ['prepare' => ['staff'], 'review' => ['senior'], 'final_review' => ['manager']]])
            ->assertSessionHasNoErrors();
        $this->assertTrue(ActivityLog::where('event', 'engagement.signoff_hierarchy_changed')->exists());
        $this->actingAs($manager)->get("/engagements/{$e->uuid}")->assertOk()->assertSee('Working-paper sign-off')->assertSee('Set for this engagement.');

        $wp = $this->paper();
        $this->sign($wp, $senior, 'preparer')->assertForbidden();   // only staff prepare now
        $this->sign($wp, $staff, 'preparer')->assertSessionHasNoErrors();
        $this->sign($wp, $manager, 'reviewer')->assertForbidden();  // only seniors review now
        $this->sign($wp, $senior, 'reviewer')->assertSessionHasNoErrors();
        $this->sign($wp, $partner, 'final_reviewer')->assertForbidden();
        $this->sign($wp, $manager, 'final_reviewer')->assertSessionHasNoErrors();
        $this->assertSame(WorkingPaperStatus::FinalReviewed, $wp->fresh()->status);
    }

    public function test_return_to_preparer_withdraws_signoffs_and_records_the_reason(): void
    {
        ['staff' => $staff, 'manager' => $manager, 'partner' => $partner, 'senior' => $senior] = $this->ctx;
        $wp = $this->paper();
        $this->sign($wp, $staff, 'preparer');
        $this->sign($wp, $manager, 'reviewer');

        $this->actingAs($senior)->post($this->url("/{$wp->uuid}/return"), ['reason' => 'x'])->assertForbidden(); // seniors don't review by default
        $this->actingAs($staff)->post($this->url("/{$wp->uuid}/return"), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($partner)->post($this->url("/{$wp->uuid}/return"), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($partner)->post($this->url("/{$wp->uuid}/return"), ['reason' => 'Agree export balances to confirmations.'])->assertSessionHasNoErrors();

        $wp->refresh();
        $this->assertSame(WorkingPaperStatus::Draft, $wp->status);
        $this->assertSame(0, $wp->activeSignoffs()->count());
        $note = ReviewNote::where('working_paper_id', $wp->id)->sole();
        $this->assertTrue($note->is_return);
        $this->assertSame('Agree export balances to confirmations.', $note->body);
        $this->actingAs($partner)->post($this->url("/{$wp->uuid}/return"), ['reason' => 'again'])->assertSessionHasErrors('return'); // already draft

        // The preparer answers and re-signs; review is blocked until the reviewer clears the note.
        $this->sign($wp, $staff, 'preparer')->assertSessionHasNoErrors();
        $this->sign($wp, $manager, 'reviewer')->assertSessionHasErrors('signoff');
        $this->actingAs($staff)->post($this->url("/{$wp->uuid}/notes/{$note->uuid}/respond"), ['response' => 'Agreed, see F2/5.'])->assertSessionHasNoErrors();
        $this->actingAs($partner)->post($this->url("/{$wp->uuid}/notes/{$note->uuid}/clear"))->assertSessionHasNoErrors();
        $this->sign($wp, $manager, 'reviewer')->assertSessionHasNoErrors();
    }

    public function test_review_note_after_final_review_reopens_the_review(): void
    {
        ['staff' => $staff, 'manager' => $manager, 'partner' => $partner] = $this->ctx;
        $wp = $this->paper();
        $this->sign($wp, $staff, 'preparer');
        $this->sign($wp, $manager, 'reviewer');
        $this->sign($wp, $partner, 'final_reviewer');

        $this->actingAs($partner)->post($this->url("/{$wp->uuid}/notes"), ['body' => 'Explain the credit notes after year end.'])->assertSessionHasNoErrors();
        $wp->refresh();
        $this->assertSame(WorkingPaperStatus::Prepared, $wp->status);
        $this->assertSame(['preparer'], $wp->activeSignoffs()->pluck('role')->all());
    }

    public function test_completion_requires_every_paper_final_reviewed(): void
    {
        ['staff' => $staff, 'manager' => $manager, 'partner' => $partner, 'engagement' => $e] = $this->ctx;
        $wp = $this->paper();
        $this->sign($wp, $staff, 'preparer');
        $this->sign($wp, $manager, 'reviewer');
        $gates = app(CompletionService::class)->completionGates($e->fresh());
        $this->assertFalse($gates['working_papers']['ok']);
        $this->assertStringContainsString('final reviewed', $gates['working_papers']['detail']);

        $this->sign($wp, $partner, 'final_reviewer');
        $this->assertTrue(app(CompletionService::class)->completionGates($e->fresh())['working_papers']['ok']);
    }

    public function test_coaching_notes_are_kept_visible_and_do_not_block_signoff(): void
    {
        ['staff' => $staff, 'manager' => $manager, 'senior' => $senior, 'partner' => $partner] = $this->ctx;
        $wp = $this->paper();
        $this->sign($wp, $staff, 'preparer');
        $hash = $wp->fresh()->content_hash;

        $this->actingAs($staff)->post($this->url("/{$wp->uuid}/coaching-notes"), ['body' => 'x'])->assertForbidden(); // staff don't coach
        $this->actingAs($manager)->post($this->url("/{$wp->uuid}/coaching-notes"), ['body' => 'Record the date each confirmation came back.', 'coachee' => $staff->id])->assertSessionHasNoErrors();
        $note = CoachingNote::sole();

        // Doesn't touch status, sign-offs or the signed hash; review can proceed.
        $this->assertSame(WorkingPaperStatus::Prepared, $wp->fresh()->status);
        $this->assertSame($hash, $wp->fresh()->content_hash);
        $this->sign($wp, $manager, 'reviewer')->assertSessionHasNoErrors();

        // Visible to the whole team (including people who are not the coachee).
        $this->actingAs($senior)->get($this->url("/{$wp->uuid}"))->assertOk()->assertSee('Record the date each confirmation came back.');

        // Only the coachee marks it read.
        $this->actingAs($senior)->post($this->url("/{$wp->uuid}/coaching-notes/{$note->uuid}/read"))->assertForbidden();
        $this->actingAs($staff)->post($this->url("/{$wp->uuid}/coaching-notes/{$note->uuid}/read"))->assertSessionHasNoErrors();
        $this->assertNotNull($note->fresh()->acknowledged_at);

        // Kept in the file: the database refuses edits and deletes.
        $this->expectException(QueryException::class);
        DB::table('coaching_notes')->where('id', $note->id)->update(['body' => 'rewritten']);
    }

    public function test_coaching_notes_cannot_be_deleted_and_coachee_must_be_on_the_team(): void
    {
        ['manager' => $manager, 'firm' => $firm] = $this->ctx;
        $wp = $this->paper();
        $outsider = $this->staff($firm);
        $this->actingAs($manager)->post($this->url("/{$wp->uuid}/coaching-notes"), ['body' => 'Tip', 'coachee' => $outsider->id])->assertNotFound();
        $this->actingAs($manager)->post($this->url("/{$wp->uuid}/coaching-notes"), ['body' => 'Tip for everyone'])->assertSessionHasNoErrors();

        $this->expectException(QueryException::class);
        DB::table('coaching_notes')->delete();
    }
}
