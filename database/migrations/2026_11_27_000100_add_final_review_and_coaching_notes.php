<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 15 — three-level working-paper sign-off and coaching notes (ADR-055, ADR-056).
 *
 *  - working_papers.status gains 'final_reviewed'; wp_signoffs.role gains 'final_reviewer'.
 *  - engagements.signoff_hierarchy: which engagement roles may prepare, review and final-review
 *    (null = firm default from config/audira.php).
 *  - review_notes.is_return marks the note created when a paper is returned to its preparer.
 *  - coaching_notes: developmental notes kept in the audit file. Never edited or deleted; the only
 *    change allowed is recording that the coachee has read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE working_papers DROP CONSTRAINT working_papers_status_check');
        DB::statement("ALTER TABLE working_papers ADD CONSTRAINT working_papers_status_check CHECK (status IN ('draft','prepared','reviewed','final_reviewed'))");
        DB::statement('ALTER TABLE wp_signoffs DROP CONSTRAINT wp_signoffs_role_check');
        DB::statement("ALTER TABLE wp_signoffs ADD CONSTRAINT wp_signoffs_role_check CHECK (role IN ('preparer','reviewer','final_reviewer'))");

        Schema::table('engagements', function (Blueprint $table) {
            $table->jsonb('signoff_hierarchy')->nullable();
        });
        Schema::table('review_notes', function (Blueprint $table) {
            $table->boolean('is_return')->default(false);
        });

        Schema::create('coaching_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('firm_id')->constrained()->restrictOnDelete();
            $table->foreignId('working_paper_id')->constrained()->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('coachee_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['working_paper_id', 'created_at']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION coaching_notes_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'coaching notes are part of the audit file and cannot be deleted';
                END IF;
                IF NEW.body IS DISTINCT FROM OLD.body OR NEW.author_id IS DISTINCT FROM OLD.author_id
                   OR NEW.coachee_id IS DISTINCT FROM OLD.coachee_id OR NEW.working_paper_id IS DISTINCT FROM OLD.working_paper_id
                   OR NEW.firm_id IS DISTINCT FROM OLD.firm_id OR NEW.created_at IS DISTINCT FROM OLD.created_at
                   OR (OLD.acknowledged_at IS NOT NULL AND NEW.acknowledged_at IS DISTINCT FROM OLD.acknowledged_at) THEN
                    RAISE EXCEPTION 'coaching notes cannot be changed once written';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS coaching_notes_guard ON coaching_notes;
            CREATE TRIGGER coaching_notes_guard BEFORE UPDATE OR DELETE ON coaching_notes FOR EACH ROW EXECUTE FUNCTION coaching_notes_guard();
        SQL);

        $cond = "current_setting('app.bypass_rls', true) = 'on' OR firm_id = NULLIF(current_setting('app.firm_id', true), '')::bigint";
        DB::statement('ALTER TABLE coaching_notes ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE coaching_notes FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY tenant_isolation ON coaching_notes USING ({$cond}) WITH CHECK ({$cond})");
    }

    public function down(): void
    {
        Schema::dropIfExists('coaching_notes');
        DB::unprepared('DROP FUNCTION IF EXISTS coaching_notes_guard()');
        Schema::table('review_notes', fn (Blueprint $t) => $t->dropColumn('is_return'));
        Schema::table('engagements', fn (Blueprint $t) => $t->dropColumn('signoff_hierarchy'));
        DB::statement("UPDATE working_papers SET status = 'reviewed' WHERE status = 'final_reviewed'");
        DB::statement('ALTER TABLE working_papers DROP CONSTRAINT working_papers_status_check');
        DB::statement("ALTER TABLE working_papers ADD CONSTRAINT working_papers_status_check CHECK (status IN ('draft','prepared','reviewed'))");
        DB::statement("UPDATE wp_signoffs SET invalidated_at = COALESCE(invalidated_at, now()) WHERE role = 'final_reviewer'");
        DB::statement('ALTER TABLE wp_signoffs DROP CONSTRAINT wp_signoffs_role_check');
        DB::statement("DELETE FROM wp_signoffs WHERE role = 'final_reviewer'");
        DB::statement("ALTER TABLE wp_signoffs ADD CONSTRAINT wp_signoffs_role_check CHECK (role IN ('preparer','reviewer'))");
    }
};
