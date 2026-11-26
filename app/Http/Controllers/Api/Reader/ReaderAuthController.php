<?php

namespace App\Http\Controllers\Api\Reader;

use App\Http\Controllers\Controller;
use App\Services\Reader\ReaderAuthException;
use App\Services\Reader\ReaderAuthService;
use App\Services\Reader\ReaderPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sign-in endpoints for the Excel add-in (ADR-053). pairings/token are the only unauthenticated API routes. */
class ReaderAuthController extends Controller
{
    public function __construct(private ReaderAuthService $auth) {}

    public function pairing(Request $request): JsonResponse
    {
        abort_unless(config('audira.reader.enabled'), 404);
        $data = $request->validate([
            'code_challenge' => ['required', 'string', 'size:43'],
            'device_label' => ['nullable', 'string', 'max:120'],
        ]);
        $pairing = $this->auth->startPairing($data['code_challenge'], $data['device_label'] ?? null, $request->ip());

        return response()->json([
            'pairing' => $pairing->uuid,
            'user_code' => $pairing->user_code,
            'approve_url' => route('reader.connect', $pairing),
            'expires_at' => $pairing->expires_at->toIso8601String(),
            'interval' => 3,
        ], 201);
    }

    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pairing' => ['required', 'string', 'max:64'],
            'code_verifier' => ['required', 'string', 'max:128'],
        ]);

        try {
            [$plain, $token] = $this->auth->exchange($data['pairing'], $data['code_verifier'], $request->ip());
        } catch (ReaderAuthException $e) {
            return response()->json(['error' => $e->error], $e->error === 'authorization_pending' ? 428 : 400);
        }

        return response()->json([
            'token' => $plain,
            'token_type' => 'Bearer',
            'expires_at' => $token->expires_at->toIso8601String(),
            'user' => ReaderPresenter::user($token->user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $token = $request->attributes->get('reader_token');

        return response()->json(['user' => ReaderPresenter::user($request->user()), 'expires_at' => $token->expires_at->toIso8601String()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->revoke($request->attributes->get('reader_token'), $request->user(), 'signed_out');

        return response()->json(['ok' => true]);
    }
}
