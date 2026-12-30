<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveCallTerms;
use App\Modules\Calls\Actions\Invite\JoinByCode;
use App\Modules\Calls\Http\Requests\JoinByCodeRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `/app/calls/code`: a guest types the code and ticks the terms (CallCodePage in calls-pages.d.ts). It never says who invited, or whether. */
final class CallCodeController
{
    private const string PAGE = '/app/calls/code';

    public function show(GiveCallTerms $give): Response
    {
        $terms = $give->text(app()->getLocale()) ?? throw new NotFoundHttpException;

        return Inertia::render('patient/calls/code', [
            'terms' => ['version' => $terms->version, 'title' => $terms->title, 'body' => $terms->body, 'locale' => $terms->locale],
            'postUrl' => self::PAGE,
        ]);
    }

    public function store(JoinByCodeRequest $request, JoinByCode $join): RedirectResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }
        $consultId = $join->handle($user, $request->code(), $request->integer('version'), $request->string('locale')->toString());

        return redirect("/app/calls/{$consultId}/call", 303);
    }
}
