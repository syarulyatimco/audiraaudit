<?php

namespace App\Services\Reader;

use App\Models\ReaderPairing;
use App\Models\ReaderToken;
use App\Models\User;
use App\Support\Audit\ActivityLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sign-in for the Excel add-in (ADR-053), modelled on the OAuth device authorisation grant with PKCE:
 *
 *  1. The task pane creates a pairing with code_challenge = base64url(SHA-256(verifier)).
 *  2. The user opens the approval page in a browser/dialog, signs in with password + MFA, compares the
 *     short code shown in Excel and approves.
 *  3. The pane exchanges pairing + verifier for a short-lived bearer token. Only the pane that started
 *     the pairing holds the verifier, so a leaked pairing link is useless on its own.
 *
 * Pairing rows exist before any tenant is known, so every read/write here runs in system mode. This
 * class is the only call site (docs/SECURITY.md §runAsSystem call sites).
 */
class ReaderAuthService
{
    /** Code alphabet without look-alike characters (0/O, 1/I/L). */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private TenantContext $tenant, private ActivityLogger $logger) {}

    public function startPairing(string $codeChallenge, ?string $deviceLabel, ?string $ip): ReaderPairing
    {
        if (! preg_match('/^[A-Za-z0-9_-]{43}$/', $codeChallenge)) {
            throw ValidationException::withMessages(['code_challenge' => 'Invalid code challenge.']);
        }

        return $this->tenant->runAsSystem(fn () => ReaderPairing::create([
            'code_challenge' => $codeChallenge,
            'user_code' => $this->userCode(),
            'device_label' => $deviceLabel !== null ? Str::limit(strip_tags($deviceLabel), 120, '') : null,
            'requested_ip' => $ip,
            'expires_at' => now()->addMinutes((int) config('audira.reader.pairing_minutes', 10)),
        ]));
    }

    public function findPairing(string $uuid): ?ReaderPairing
    {
        if (! Str::isUuid($uuid)) {
            return null;
        }

        return $this->tenant->runAsSystem(fn () => ReaderPairing::where('uuid', $uuid)->first());
    }

    public function approve(ReaderPairing $pairing, User $user): void
    {
        $this->assertCanUseReader($user);
        $this->decide($pairing, $user, ReaderPairing::APPROVED);
        $this->logger->log('reader.pairing_approved', "{$user->name} approved an Audira Reader sign-in", $user,
            ['pairing' => $pairing->uuid, 'device' => $pairing->device_label, 'ip' => $pairing->requested_ip], $user, $user->firm_id);
    }

    public function deny(ReaderPairing $pairing, User $user): void
    {
        $this->decide($pairing, $user, ReaderPairing::DENIED);
        $this->logger->log('reader.pairing_denied', "{$user->name} denied an Audira Reader sign-in", $user,
            ['pairing' => $pairing->uuid, 'ip' => $pairing->requested_ip], $user, $user->firm_id);
    }

    /**
     * Exchange an approved pairing for a token.
     *
     * @return array{0: string, 1: ReaderToken} plain-text token (shown once) and the stored token
     *
     * @throws ReaderAuthException with an OAuth-style error code
     */
    public function exchange(string $pairingUuid, string $verifier, ?string $ip): array
    {
        if (! Str::isUuid($pairingUuid) || ! preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
            throw new ReaderAuthException('invalid_grant');
        }

        return $this->tenant->runAsSystem(function () use ($pairingUuid, $verifier, $ip) {
            return DB::transaction(function () use ($pairingUuid, $verifier, $ip) {
                $pairing = ReaderPairing::where('uuid', $pairingUuid)->lockForUpdate()->first();

                // Verify possession of the verifier before revealing anything about the pairing.
                $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
                if (! $pairing || ! hash_equals($pairing->code_challenge, $challenge)) {
                    throw new ReaderAuthException('invalid_grant');
                }
                if ($pairing->status === ReaderPairing::CONSUMED) {
                    throw new ReaderAuthException('invalid_grant');
                }
                if ($pairing->isExpired()) {
                    throw new ReaderAuthException('expired_token');
                }
                if ($pairing->status === ReaderPairing::DENIED) {
                    throw new ReaderAuthException('access_denied');
                }
                if ($pairing->status === ReaderPairing::PENDING) {
                    throw new ReaderAuthException('authorization_pending');
                }

                $user = User::find($pairing->user_id);
                if (! $user || ! $this->userMayUseReader($user)) {
                    throw new ReaderAuthException('access_denied');
                }

                $pairing->forceFill(['status' => ReaderPairing::CONSUMED, 'consumed_at' => now()])->save();

                return $this->issueToken($user, $pairing, $ip);
            });
        });
    }

    /** @return array{0: string, 1: ReaderToken} */
    private function issueToken(User $user, ReaderPairing $pairing, ?string $ip): array
    {
        $plain = 'ar_'.Str::random(48);
        $token = new ReaderToken([
            'user_id' => $user->id,
            'reader_pairing_id' => $pairing->id,
            'token_hash' => hash('sha256', $plain),
            'device_label' => $pairing->device_label,
            'created_ip' => $ip,
            'expires_at' => now()->addHours((int) config('audira.reader.token_hours', 12)),
        ]);
        $token->firm_id = $user->firm_id;
        $token->save();
        // Loaded here (system mode) so callers outside the tenant need no further user/firm queries.
        $token->setRelation('user', $user->loadMissing('firm'));

        $this->logger->log('reader.token_issued', "Audira Reader signed in for {$user->name}", $user,
            ['token' => $token->uuid, 'device' => $token->device_label, 'expires_at' => $token->expires_at->toIso8601String()], $user, $user->firm_id);

        return [$plain, $token];
    }

    /** Look up a bearer token. Returns null for unknown, revoked or expired tokens. */
    public function resolve(string $plain): ?ReaderToken
    {
        if (! str_starts_with($plain, 'ar_') || strlen($plain) !== 51) {
            return null;
        }
        $hash = hash('sha256', $plain);

        $token = $this->tenant->runAsSystem(fn () => ReaderToken::with('user.firm')->where('token_hash', $hash)->first());

        return $token && $token->isUsable() ? $token : null;
    }

    public function revoke(ReaderToken $token, User $actor, string $reason = 'signed_out'): void
    {
        if ($token->revoked_at !== null) {
            return;
        }
        DB::transaction(function () use ($token, $actor, $reason) {
            $token->forceFill(['revoked_at' => now(), 'revoked_reason' => $reason])->save();
            $this->logger->log('reader.token_revoked', "Audira Reader session ended ({$reason})", $token->user ?? $actor,
                ['token' => $token->uuid, 'reason' => $reason], $actor, $token->firm_id);
        });
    }

    /** End every Excel session of a user (password change, deactivation). */
    public function revokeAllFor(User $user, string $reason): int
    {
        if ($user->firm_id === null) {
            return 0;
        }

        return $this->tenant->runForFirm($user->firm_id, fn () => ReaderToken::where('user_id', $user->id)->usable()
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason, 'updated_at' => now()]));
    }

    public function userMayUseReader(User $user): bool
    {
        return (bool) config('audira.reader.enabled', true)
            && $user->isFirmUser() && $user->isActive()
            && ! ($user->firm?->isSuspended() ?? true);
    }

    private function assertCanUseReader(User $user): void
    {
        if (! $this->userMayUseReader($user)) {
            throw ValidationException::withMessages(['pairing' => 'Your account cannot use Audira Reader.']);
        }
    }

    private function decide(ReaderPairing $pairing, User $user, string $status): void
    {
        $this->tenant->runAsSystem(function () use ($pairing, $user, $status) {
            DB::transaction(function () use ($pairing, $user, $status) {
                $fresh = ReaderPairing::whereKey($pairing->id)->lockForUpdate()->first();
                if (! $fresh || ! $fresh->isPending()) {
                    throw ValidationException::withMessages(['pairing' => 'This sign-in request has expired or was already used. Start again from Excel.']);
                }
                $fresh->forceFill([
                    'status' => $status, 'decided_at' => now(),
                    'user_id' => $user->id, 'firm_id' => $user->firm_id,
                ])->save();
                $pairing->setRawAttributes($fresh->getAttributes(), true);
            });
        });
    }

    private function userCode(): string
    {
        $chars = '';
        for ($i = 0; $i < 8; $i++) {
            $chars .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return substr($chars, 0, 4).'-'.substr($chars, 4);
    }
}
