<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Helper;

use App\Core\Auth\Contracts\PickedPerson;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Accounts\Support\Scope;
use App\Modules\AI\Actions\Helper\StartHelper;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Prescriptions\Http\Support\PatientPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** GET /app/helper: the page of the talk (PA-75). From the menu it goes to the person who is picked. */
final class HelperPageController
{
    public function __invoke(Request $request, StartHelper $start, PickedPerson $picked, PersonGuard $guard, PersonNames $names): Response|RedirectResponse
    {
        $request->validate(['person' => ['bail', 'nullable', 'string', 'uuid']]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        if (! $request->filled('person')) {
            $personId = $picked->for($request)['personId'] ?? null;
            if ($personId === null || $guard->basisOf($user, $personId, Scope::ActFor) === null) {
                $personId = $names->personOf($user->id);
            }
            abort_if($personId === null, 404);

            return redirect()->to("/app/helper?person={$personId}");
        }
        $personId = strtolower($request->string('person')->toString());
        $shown = $start->handle($user, $personId);
        $name = $names->ofPerson($personId) ?? abort(404);
        $basis = $guard->basisOf($user, $personId, Scope::ActFor) ?? abort(404);

        return AuthPages::render('patient/helper/index', [
            'barName' => PatientPage::barName($basis, $name),
            'person' => ['id' => $personId, 'name' => $name],
            ...$shown,
            'talksUrl' => '/app/helper/talks',
            'emergencyUrl' => "/app/people/{$personId}/emergency",
            'doctorsUrl' => "/app/people/{$personId}/book/doctors",
        ]);
    }
}
