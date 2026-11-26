<?php

namespace App\Http\Middleware;

use App\Models\ReaderToken;
use App\Services\Reader\ReaderAuthService;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates /api/reader requests by bearer token (ADR-053) and binds the token owner's firm as the
 * tenant (PHP scope + PostgreSQL RLS), exactly as SetTenantContext does for browser sessions. Every
 * request re-checks that the user is active, a firm user and that the firm is not suspended, so a
 * deactivation takes effect immediately even for unexpired tokens.
 */
class AuthenticateReader
{
    public function __construct(private ReaderAuthService $auth, private TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->bearerToken();
        $token = $plain !== '' ? $this->auth->resolve($plain) : null;
        $user = $token?->user;

        if (! $token || ! $user || ! $this->auth->userMayUseReader($user) || $user->firm_id !== $token->firm_id) {
            return response()->json(['error' => 'unauthenticated', 'message' => 'Sign in to AUDIRA again from the Audira Reader panel.'], 401)
                ->header('WWW-Authenticate', 'Bearer realm="audira-reader"');
        }

        $snapshot = $this->tenant->snapshot();
        $this->tenant->set($user->firm_id);
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('reader_token', $token);

        try {
            $this->touch($token, $request);

            return $next($request);
        } finally {
            $this->tenant->restore($snapshot);
        }
    }

    private function touch(ReaderToken $token, Request $request): void
    {
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            ReaderToken::whereKey($token->id)->update(['last_used_at' => now(), 'last_used_ip' => $request->ip()]);
        }
    }
}
