<?php

declare(strict_types=1);

namespace Tests\Architecture\Support\Planted;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * A planted violation, never loaded by the app: OutboundLinksTest scans this file to prove its rule catches every way
 * of building an address from the request (the address a caller chose with the Host header) instead of PublicUrl.
 */
final class OutboundLinkFromRequest
{
    /** @return list<string> */
    public function links(Request $request, string $token): array
    {
        return [
            url('/freeze/'.$token),
            route('freeze.show', ['token' => $token]),
            asset('freeze/'.$token),
            secure_url('/freeze/'.$token),
            action('FreezeController@show', ['token' => $token]),
            URL::to('/freeze/'.$token),
            URL::signedRoute('freeze.show', ['token' => $token]),
            $request->getSchemeAndHttpHost().'/freeze/'.$token,
            $request->getHttpHost().'/freeze/'.$token,
            'https://'.$request->getHost().'/freeze/'.$token,
            $request->root().'/freeze/'.$token,
            $request->fullUrl(),
            $request->url(),
            'https://'.$request->header('Host').'/freeze/'.$token,
            'https://'.$request->server('HTTP_HOST').'/freeze/'.$token,
        ];
    }
}
