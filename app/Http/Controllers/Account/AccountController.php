<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Support\Audit\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user();

        return view('account.edit', [
            'user' => $user,
            // Excel (Audira Reader) sessions: tenant-scoped through BelongsToFirm.
            'readerSessions' => $user->isFirmUser()
                ? \App\Models\ReaderToken::where('user_id', $user->id)->usable()->latest()->get()
                : collect(),
        ]);
    }

    public function updatePassword(Request $request, ActivityLogger $logger): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $request->user();
        $user->password = $request->input('password');
        $user->save();
        $logger->log('auth.password_changed', "{$user->name} changed their password", $user, [], $user, $user->firm_id);
        // A password change ends every Excel session (ADR-053).
        app(\App\Services\Reader\ReaderAuthService::class)->revokeAllFor($user, 'password_changed');

        return back()->with('status', 'Password updated.');
    }
}
