<?php

namespace Tests\Feature\Reader;

use App\Enums\FirmRole;
use App\Models\ActivityLog;
use App\Models\ReaderPairing;
use App\Models\ReaderToken;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 14 — Audira Reader sign-in (ADR-053). */
class ReaderAuthTest extends TestCase
{
    use ReaderTestHelpers;

    public function test_full_pairing_flow_issues_a_hashed_single_use_token(): void
    {
        [$firm] = $this->makeFirm();
        $senior = $this->staff($firm, FirmRole::Senior);
        [$verifier, $challenge] = $this->pkce();

        $res = $this->postJson('/api/reader/pairings', ['code_challenge' => $challenge, 'device_label' => 'Excel (PC)'])->assertCreated();
        $pairing = $res->json('pairing');
        $code = $res->json('user_code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);

        // Not approved yet.
        $this->postJson('/api/reader/token', ['pairing' => $pairing, 'code_verifier' => $verifier])
            ->assertStatus(428)->assertJson(['error' => 'authorization_pending']);

        // The signed-in user sees the same code and approves it.
        $this->actingAs($senior)->get($res->json('approve_url'))->assertOk()->assertSee($code)
            ->assertHeaderMissing('X-Frame-Options');
        $this->actingAs($senior)->post("/reader/connect/{$pairing}", ['decision' => 'approve'])
            ->assertRedirect(route('reader.connected', ['result' => 'approved']));

        // Someone holding only the pairing id (no verifier) gets nothing.
        [$otherVerifier] = $this->pkce();
        $this->postJson('/api/reader/token', ['pairing' => $pairing, 'code_verifier' => $otherVerifier])
            ->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $token = $this->postJson('/api/reader/token', ['pairing' => $pairing, 'code_verifier' => $verifier])
            ->assertOk()->assertJsonPath('user.name', $senior->name)->json('token');
        $this->assertStringStartsWith('ar_', $token);

        // Stored hashed only; single use.
        $this->assertSame(0, ReaderToken::where('token_hash', $token)->count());
        $this->assertSame(1, ReaderToken::where('token_hash', hash('sha256', $token))->count());
        $this->postJson('/api/reader/token', ['pairing' => $pairing, 'code_verifier' => $verifier])->assertStatus(400);

        $this->withHeaders($this->bearer($token))->getJson('/api/reader/me')->assertOk()->assertJsonPath('user.email', $senior->email);
        $this->assertTrue(ActivityLog::where('event', 'reader.token_issued')->where('firm_id', $firm->id)->exists());
    }

    public function test_denied_and_expired_pairings_never_yield_tokens(): void
    {
        [$firm] = $this->makeFirm();
        $staff = $this->staff($firm);

        [$v1, $c1] = $this->pkce();
        $p1 = $this->postJson('/api/reader/pairings', ['code_challenge' => $c1])->json('pairing');
        $this->actingAs($staff)->post("/reader/connect/{$p1}", ['decision' => 'deny'])->assertRedirect();
        $this->postJson('/api/reader/token', ['pairing' => $p1, 'code_verifier' => $v1])->assertStatus(400)->assertJson(['error' => 'access_denied']);

        [$v2, $c2] = $this->pkce();
        $p2 = $this->postJson('/api/reader/pairings', ['code_challenge' => $c2])->json('pairing');
        ReaderPairing::where('uuid', $p2)->update(['expires_at' => now()->subMinute()]);
        $this->actingAs($staff)->post("/reader/connect/{$p2}", ['decision' => 'approve'])->assertSessionHasErrors('pairing');
        $this->postJson('/api/reader/token', ['pairing' => $p2, 'code_verifier' => $v2])->assertStatus(400)->assertJson(['error' => 'expired_token']);

        $this->assertSame(0, ReaderToken::count());
    }

    public function test_pairing_input_is_validated(): void
    {
        $this->postJson('/api/reader/pairings', ['code_challenge' => str_repeat('!', 43)])->assertStatus(422);
        $this->postJson('/api/reader/pairings', [])->assertStatus(422);
        $this->postJson('/api/reader/token', ['pairing' => 'not-a-uuid', 'code_verifier' => str_repeat('a', 43)])->assertStatus(400);
    }

    public function test_approval_page_requires_sign_in_and_mfa(): void
    {
        config(['audira.mfa.enforced' => true]);
        [, $partner] = $this->makeFirm();
        [, $challenge] = $this->pkce();
        $pairing = $this->postJson('/api/reader/pairings', ['code_challenge' => $challenge])->json('pairing');

        $this->get("/reader/connect/{$pairing}")->assertRedirect('/login');
        // Partners must have MFA: no approval without it.
        $this->actingAs($partner)->get("/reader/connect/{$pairing}")->assertRedirect(route('mfa.setup'));
        $this->actingAs($partner)->post("/reader/connect/{$pairing}", ['decision' => 'approve'])->assertRedirect(route('mfa.setup'));
        $this->assertSame(ReaderPairing::PENDING, ReaderPairing::where('uuid', $pairing)->value('status'));
    }

    public function test_api_rejects_missing_revoked_expired_and_deactivated_tokens(): void
    {
        [$firm] = $this->makeFirm();
        $staff = $this->staff($firm);

        $this->getJson('/api/reader/me')->assertUnauthorized();
        $this->withHeaders($this->bearer('ar_'.str_repeat('x', 48)))->getJson('/api/reader/me')->assertUnauthorized();

        $t1 = $this->readerToken($staff);
        $this->withHeaders($this->bearer($t1))->deleteJson('/api/reader/token')->assertOk();
        $this->withHeaders($this->bearer($t1))->getJson('/api/reader/me')->assertUnauthorized();

        $t2 = $this->readerToken($staff);
        ReaderToken::where('token_hash', hash('sha256', $t2))->update(['expires_at' => now()->subSecond()]);
        $this->withHeaders($this->bearer($t2))->getJson('/api/reader/me')->assertUnauthorized();

        $t3 = $this->readerToken($staff);
        $staff->forceFill(['status' => \App\Enums\UserStatus::Deactivated])->save();
        $this->withHeaders($this->bearer($t3))->getJson('/api/reader/me')->assertUnauthorized();
    }

    public function test_password_change_and_account_page_end_excel_sessions(): void
    {
        [$firm] = $this->makeFirm();
        $staff = $this->staff($firm, FirmRole::Associate, ['password' => 'Old-Passw0rd!x']);
        $other = $this->staff($firm);
        $token = $this->readerToken($staff);
        $otherToken = $this->readerToken($other);

        // Listed on the account page; another user's session can't be revoked by uuid.
        $this->actingAs($staff)->get('/account')->assertOk()->assertSee('Excel (PC)');
        $otherUuid = ReaderToken::where('user_id', $other->id)->value('uuid');
        $this->actingAs($staff)->delete("/account/reader-sessions/{$otherUuid}")->assertNotFound();

        $mine = ReaderToken::where('user_id', $staff->id)->value('uuid');
        $this->actingAs($staff)->delete("/account/reader-sessions/{$mine}")->assertRedirect();
        $this->withHeaders($this->bearer($token))->getJson('/api/reader/me')->assertUnauthorized();
        $this->withHeaders($this->bearer($otherToken))->getJson('/api/reader/me')->assertOk();

        $token2 = $this->readerToken($staff);
        $this->actingAs($staff)->put('/account/password', [
            'current_password' => 'Old-Passw0rd!x', 'password' => 'New-Passw0rd!xyz', 'password_confirmation' => 'New-Passw0rd!xyz',
        ])->assertSessionHasNoErrors();
        $this->withHeaders($this->bearer($token2))->getJson('/api/reader/me')->assertUnauthorized();
    }

    public function test_client_portal_users_cannot_approve_excel_sign_in(): void
    {
        [$firm, $partner] = $this->makeFirm();
        $client = $this->client($partner);
        $portalUser = \App\Models\User::forceCreate([
            'firm_id' => $firm->id, 'client_id' => $client->id, 'type' => \App\Enums\UserType::Client,
            'name' => 'Farah', 'email' => 'fd@client.test', 'password' => 'x', 'status' => 'active',
        ]);
        [, $challenge] = $this->pkce();
        $pairing = $this->postJson('/api/reader/pairings', ['code_challenge' => $challenge])->json('pairing');

        // Portal users never reach firm routes, so the approval page is closed to them.
        $this->actingAs($portalUser)->post("/reader/connect/{$pairing}", ['decision' => 'approve'])->assertRedirect(route('portal.dashboard'));
        $this->assertSame(ReaderPairing::PENDING, ReaderPairing::where('uuid', $pairing)->value('status'));
    }

    public function test_tokens_are_tenant_isolated_by_row_level_security(): void
    {
        [$firmA] = $this->makeFirm();
        [$firmB, $partnerB] = $this->makeFirm();
        $this->readerToken($this->staff($firmA));
        $this->readerToken($this->staff($firmB));

        $visible = $this->tenant()->runForFirm($firmB->id, fn () => DB::table('reader_tokens')->pluck('firm_id')->unique()->all());
        $this->assertSame([$firmB->id], $visible);
    }

    public function test_taskpane_and_manifest_are_served_for_office(): void
    {
        config(['app.url' => 'https://audira.example.my']);

        $this->get('/reader/taskpane')->assertOk()
            ->assertHeaderMissing('X-Frame-Options')
            ->assertHeader('Content-Security-Policy')
            ->assertSee('appsforoffice.microsoft.com/lib/1/hosted/office.js', false);
        $csp = $this->get('/reader/taskpane')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('frame-ancestors', $csp);
        $this->assertStringContainsString('officeapps.live.com', $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);

        $xml = $this->get('/reader/manifest.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent();
        $doc = simplexml_load_string($xml);
        $this->assertNotFalse($doc, 'Manifest must be well-formed XML');
        $this->assertSame(config('audira.reader.addin_id'), (string) $doc->Id);
        $this->assertStringContainsString('https://audira.example.my/reader/taskpane', $xml);

        // AUDIRA ribbon tab (ADR-057): shared runtime, custom tab, and every button's function is
        // registered by the task-pane script; every control id is known to the pane's ribbon logic.
        $this->assertStringContainsString('<CustomTab id="Audira.Tab">', $xml);
        $this->assertStringContainsString('Name="SharedRuntime"', $xml);
        preg_match_all('#<FunctionName>([A-Za-z]+)</FunctionName>#', $xml, $fns);
        $this->assertNotEmpty($fns[1]);
        $paneJs = file_get_contents(public_path('reader/js/app.js'));
        foreach ($fns[1] as $fn) {
            $this->assertStringContainsString("ribbonCommand('{$fn}'", $paneJs, "Ribbon function {$fn} is not registered in app.js");
        }
        $libJs = file_get_contents(public_path('reader/js/lib.js'));
        preg_match_all('#<Control xsi:type="Button" id="(Audira\.[A-Za-z]+)">#', $xml, $controls);
        foreach (array_diff($controls[1], ['Audira.OpenPane', 'Audira.Panel', 'Audira.Account']) as $id) {
            $this->assertStringContainsString("'{$id}'", $libJs, "Ribbon control {$id} has no enable/disable rule");
        }
        foreach (['prepared', 'reviewed', 'final', 'return', 'note', 'coach', 'save', 'unlock', 'panel', 'account'] as $icon) {
            $this->assertFileExists(public_path("reader/icons/{$icon}-32.png"));
        }

        // Normal pages keep their frame protection.
        $this->get('/login')->assertHeader('X-Frame-Options', 'DENY');
    }
}
