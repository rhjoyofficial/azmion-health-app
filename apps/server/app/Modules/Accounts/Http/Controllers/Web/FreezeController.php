<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Support\CodeProblem;
use Inertia\Response;

/**
 * The "this was not me" freeze link (R12, component `website/freeze`): GET asks, POST (CSRF) freezes. The token is
 * in the URL by design (it is the link); the page never echoes it back except as the form's own POST URL.
 */
final class FreezeController
{
    public function show(string $token, FreezeFromLink $freeze): Response
    {
        $valid = $freeze->isValid($token);

        return AuthPages::render('website/freeze', [
            'state' => $valid ? 'confirm' : 'invalid',
            'actions' => ['confirm' => $valid ? '/freeze/'.$token : null, 'home' => '/'],
        ]);
    }

    public function freeze(string $token, FreezeFromLink $freeze): Response
    {
        try {
            $freeze->handle($token);
        } catch (CodeProblem) {
            return AuthPages::render('website/freeze', ['state' => 'invalid', 'actions' => ['confirm' => null, 'home' => '/']]);
        }

        return AuthPages::render('website/freeze', ['state' => 'done', 'actions' => ['confirm' => null, 'home' => '/']]);
    }
}
