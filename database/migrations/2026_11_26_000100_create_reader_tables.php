<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 — Audira Reader (Excel add-in).
 *
 *  reader_pairings      A sign-in request started in the Excel task pane and approved by the user in
 *                       the browser (after password + MFA). Bound to a PKCE verifier held by the pane.
 *                       firm_id is null until approved; only trusted system code reads this table.
 *  reader_tokens        Short-lived bearer tokens for /api/reader. Only a SHA-256 hash is stored.
 *  document_checkouts   An exclusive edit lock on a workbook while someone works on it in Excel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reader_pairings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('firm_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->char('code_challenge', 43); // base64url(SHA-256(verifier)), no padding
            $table->string('user_code', 9);      // shown in the pane and on the approval page, e.g. "KQ7M-4TZP"
            $table->string('status', 20)->default('pending'); // pending | approved | denied | consumed
            $table->string('device_label', 120)->nullable();
            $table->ipAddress('requested_ip')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE reader_pairings ADD CONSTRAINT reader_pairings_status CHECK (status IN ('pending','approved','denied','consumed'))");
        DB::statement("ALTER TABLE reader_pairings ADD CONSTRAINT reader_pairings_owner CHECK (status IN ('pending','denied') OR (user_id IS NOT NULL AND firm_id IS NOT NULL))");

        Schema::create('reader_tokens', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('firm_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('reader_pairing_id')->nullable()->constrained()->nullOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('device_label', 120)->nullable();
            $table->ipAddress('created_ip')->nullable();
            $table->ipAddress('last_used_ip')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 60)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'revoked_at']);
        });

        Schema::create('document_checkouts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('firm_id')->constrained()->restrictOnDelete();
            $table->foreignId('document_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('base_version_id')->constrained('document_versions')->restrictOnDelete();
            $table->string('channel', 20)->default('excel');
            $table->timestamp('checked_out_at');
            $table->timestamp('expires_at');
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 30)->nullable(); // saved | released | expired | forced
            $table->foreignId('released_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['document_id', 'released_at']);
        });
        // One open checkout per document (expired ones are closed before a new checkout is taken).
        DB::statement('CREATE UNIQUE INDEX document_checkouts_one_open ON document_checkouts (document_id) WHERE released_at IS NULL');

        $cond = "current_setting('app.bypass_rls', true) = 'on' OR firm_id = NULLIF(current_setting('app.firm_id', true), '')::bigint";
        foreach (['reader_pairings', 'reader_tokens', 'document_checkouts'] as $t) {
            DB::statement("ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$t} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation ON {$t} USING ({$cond}) WITH CHECK ({$cond})");
        }
    }

    public function down(): void
    {
        foreach (['document_checkouts', 'reader_tokens', 'reader_pairings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
