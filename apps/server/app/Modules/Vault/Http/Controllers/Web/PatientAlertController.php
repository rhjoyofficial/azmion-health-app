<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Alerts\ShowPatientAlert;
use App\Modules\Vault\Http\Resources\AlertResource;
use App\Modules\Vault\Support\VaultAddress;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\Request;
use Inertia\Response;

/** "Open this message now" (plan-WP-18 decision 36 c): the words of the medical lead for this danger, 999, the helplines, the hospitals. */
final class PatientAlertController
{
    public function show(Request $request, ShowPatientAlert $show, AlertResource $resource): Response
    {
        $person = BindPerson::person($request);
        $shown = $show->handle(VaultPages::user($request), $person->id, strtolower((string) $request->route('alert')));
        VaultPages::logRead($request, $shown->alert);

        return VaultPages::patient('alert', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'alert' => $resource->patient($shown),
            'valuesUrl' => VaultAddress::of($person->id, 'values'),
        ]);
    }
}
