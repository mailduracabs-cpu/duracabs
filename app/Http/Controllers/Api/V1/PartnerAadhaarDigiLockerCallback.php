<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Services\Identity\DigiLockerDirectClient;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * DigiLocker redirects the partner's browser here after consent.
 * The code is exchanged server-side (PKCE + client secret); the page itself confirms nothing —
 * the app still taps "Check verification", which reads the server-side result.
 */
final class PartnerAadhaarDigiLockerCallback extends Controller
{
    public function __invoke(Request $request, DigiLockerDirectClient $client)
    {
        if (config('partner_identity.provider') === 'digilocker') {
            $client->callback(
                (string) $request->query('state', ''),
                is_string($request->query('code')) ? $request->query('code') : null,
                is_string($request->query('error')) ? $request->query('error') : null,
            );
        }
        return response()->view('partner.aadhaar-return')
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
    }
}
