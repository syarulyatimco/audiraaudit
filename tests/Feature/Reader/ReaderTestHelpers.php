<?php

namespace Tests\Feature\Reader;

use App\Models\User;
use App\Services\Reader\ReaderAuthService;
use App\Support\Spreadsheets\XlsxWriter;
use Illuminate\Http\UploadedFile;

/** Shared fixtures for the Audira Reader suites. */
trait ReaderTestHelpers
{
    /** PKCE pair: [verifier, challenge]. */
    protected function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [$verifier, $challenge];
    }

    /** Issue a token through the real service (approve + exchange) and return the bearer string. */
    protected function readerToken(User $user): string
    {
        $auth = app(ReaderAuthService::class);
        [$verifier, $challenge] = $this->pkce();
        $pairing = $auth->startPairing($challenge, 'Excel (PC)', '127.0.0.1');
        $auth->approve($pairing, $user);
        [$plain] = $auth->exchange($pairing->uuid, $verifier, '127.0.0.1');

        return $plain;
    }

    /** @return array<string, string> */
    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    /** A real .xlsx upload (passes the content-sniffing rule). */
    protected function xlsx(string $name = 'lead-schedule.xlsx', string $cell = 'Trade receivables'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        (new XlsxWriter)->write($path, 'Lead', ['Account', 'Balance'], [[$cell, '125000.00']]);

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
