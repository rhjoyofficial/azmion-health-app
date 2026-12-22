<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\ETag;
use App\Modules\Accounts\Actions\Access\SetSharing;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\SharingRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\SharingLists;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** Privacy and sharing of one person (plan-WP-08 decisions 17 and 18, PA-91). */
final class SharingController
{
    public function show(Request $request, SharingLists $lists, Families $families): Response
    {
        $person = BindPerson::person($request);
        $own = $families->ownPerson(AccountPages::user($request));

        return AccountPages::render('sharing', [
            'tabs' => AccountPages::tabs($own),
            'person' => ['personId' => $person->id, 'name' => $person->display_name],
            ...$lists->forPage($person),
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
            'actions' => ['save' => self::page($person->id), 'back' => $person->id === $own->id ? '/app/account' : "/app/people/{$person->id}"],
        ]);
    }

    public function update(SharingRequest $request, SetSharing $set): RedirectResponse
    {
        $person = BindPerson::person($request);
        $set->handle(AccountPages::user($request), $person->id, $request->grants(), ETag::sent($request));

        return redirect()->to(self::page($person->id), 303);
    }

    private static function page(string $personId): string
    {
        return "/app/people/{$personId}/sharing";
    }
}
