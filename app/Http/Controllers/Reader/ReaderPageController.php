<?php

namespace App\Http\Controllers\Reader;

use App\Http\Controllers\Controller;
use App\Models\ReaderToken;
use App\Services\Reader\ReaderAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Browser-side pages of Audira Reader (ADR-052/052): the task pane shell Excel loads, the add-in
 * manifest firm admins deploy, and the approval page where a signed-in user (password + MFA)
 * confirms the sign-in code shown in Excel.
 */
class ReaderPageController extends Controller
{
    public function __construct(private ReaderAuthService $auth) {}

    /** Static shell: no data is rendered server-side; the pane calls /api/reader with its token. */
    public function taskpane(): Response
    {
        abort_unless(config('audira.reader.enabled'), 404);

        return response()->view('reader.taskpane')->header('Content-Security-Policy', $this->officeCsp());
    }

    public function manifest(): Response
    {
        abort_unless(config('audira.reader.enabled'), 404);
        $base = rtrim((string) config('app.url'), '/');

        return response()->view('reader.manifest', [
            'base' => $base,
            'host' => parse_url($base, PHP_URL_HOST) ?: 'localhost',
            'id' => config('audira.reader.addin_id'),
            'version' => config('audira.reader.version'),
        ])->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="audira-reader-manifest.xml"');
    }

    /** Firm-side install instructions with the manifest download (linked from the account page). */
    public function install(): View
    {
        return view('reader.install', ['manifestUrl' => route('reader.manifest')]);
    }

    public function connect(Request $request, string $pairing): Response
    {
        $p = $this->auth->findPairing($pairing);
        $state = match (true) {
            $p === null => 'missing',
            $p->isPending() => 'pending',
            default => 'used',
        };

        return response()->view('reader.connect', [
            'pairing' => $p, 'state' => $state, 'user' => $request->user(),
            'allowed' => $this->auth->userMayUseReader($request->user()),
        ])->header('Content-Security-Policy', $this->officeCsp(framed: false));
    }

    public function decide(Request $request, string $pairing): RedirectResponse
    {
        $p = $this->auth->findPairing($pairing);
        abort_if($p === null, 404);
        $decision = $request->validate(['decision' => ['required', 'in:approve,deny']])['decision'];

        $decision === 'approve' ? $this->auth->approve($p, $request->user()) : $this->auth->deny($p, $request->user());

        return redirect()->route('reader.connected', ['result' => $decision === 'approve' ? 'approved' : 'denied']);
    }

    public function connected(Request $request): Response
    {
        $result = $request->query('result') === 'approved' ? 'approved' : 'denied';

        return response()->view('reader.connected', ['result' => $result])->header('Content-Security-Policy', $this->officeCsp(framed: false));
    }

    /** "Sign out" an Excel session from the account page. */
    public function revoke(Request $request, ReaderToken $token): RedirectResponse
    {
        abort_unless($token->user_id === $request->user()->id, 404);
        $this->auth->revoke($token, $request->user(), 'revoked_by_user');

        return back()->with('status', 'Excel session signed out.');
    }

    private function officeCsp(bool $framed = true): string
    {
        $ancestors = $framed ? implode(' ', ["'self'", ...config('audira.reader.frame_ancestors')]) : "'none'";

        return "default-src 'self'; script-src 'self' https://appsforoffice.microsoft.com; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-src 'self' https://appsforoffice.microsoft.com; frame-ancestors {$ancestors}; form-action 'self'; base-uri 'self'; object-src 'none'";
    }
}
