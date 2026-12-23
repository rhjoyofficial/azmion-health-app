<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Own;

use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\UploadCredential;
use App\Modules\Doctors\Http\Requests\Own\CredentialRequest;
use App\Modules\Doctors\Http\Support\ConsentDue;
use App\Modules\Doctors\Http\Support\OwnDocuments;
use App\Modules\Doctors\Http\Support\OwnLimits;
use App\Modules\Doctors\Support\OwnDoctor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** DC-26, the own documents after the approval: what is accepted and until when, renewals, what is missing (decisions 16, 20). */
final class OwnCredentialsController
{
    public function index(Request $request, OwnDoctor $own, OwnDocuments $documents, SettingsService $settings, ConsentDue $consent): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);
        $doctor = $own->get($user);
        abort_unless(OwnDoctor::isPractising($doctor), 404);

        return Inertia::render('console/credentials/index', [
            'consentDueUrl' => $consent->addressWhenDue($doctor),
            'credentials' => $documents->credentialsToRenew($user, $doctor),
            'missingDocuments' => $documents->missing($doctor),
            'documentTypes' => $documents->types($doctor),
            'limits' => OwnLimits::upload($settings),
            'actions' => ['upload' => PublicUrl::to('/console/credentials')],
        ]);
    }

    public function store(CredentialRequest $request, UploadCredential $upload): RedirectResponse
    {
        $upload->toProfile($request->owner(), $request->upload(isRenewal: true));
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('doctors.toast.renewal_sent')]);

        return back(303);
    }
}
