<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "this was not me" freeze link (R12, component `website/freeze`): GET asks, POST (CSRF) freezes. The token is
 * in the URL by design (it is the link); the page never echoes it back except as the form's own POST URL, and
 * `Referrer-Policy: no-referrer` keeps it out of the address a next page or file is told it was opened from.
 */
final class FreezeController
{
    public function show(Request $request, string $token, FreezeFromLink $freeze): Response
    {
        return $freeze->isValid($token) ? self::page($request, 'confirm', '/freeze/'.$token) : self::page($request, 'invalid');
    }

    public function freeze(Request $request, string $token, FreezeFromLink $freeze): Response
    {
        try {
            $freeze->handle($token);
        } catch (CodeProblem) {
            return self::page($request, 'invalid');
        }

        return self::page($request, 'done');
    }

    private static function page(Request $request, string $state, ?string $confirm = null): Response
    {
        $page = AuthPages::render('website/freeze', ['state' => $state, 'actions' => ['confirm' => $confirm, 'home' => '/']])->toResponse($request);
        $page->headers->set('Referrer-Policy', 'no-referrer');

        return $page;
    }
}
