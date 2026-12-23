<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Own;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\RecordDoctorConsent;
use App\Modules\Doctors\Http\Requests\Own\ConsentRequest;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\OnboardingText;
use App\Modules\Doctors\Support\OwnDoctor;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The onboarding text of an approved or suspended doctor, after a new version came (plan-WP-11 decisions 9 and 46). */
final class DoctorConsentController
{
    public function show(Request $request, OwnDoctor $own, OnboardingText $text, DoctorConsentStatus $status): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);
        $doctor = $own->get($user);
        $newest = DB::table('doctor_consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
            ->where('r.doctor_id', $doctor->id)->where('d.key', DoctorConsentStatus::DOCUMENT_KEY)
            ->orderByDesc('r.recorded_at')->orderByDesc('r.id')->first(['r.action', 'r.recorded_at', 'd.version']);

        return Inertia::render('console/consent/doctor', [
            'consent' => $text->forPage(app()->getLocale()),
            'given' => $newest === null || $newest->action !== 'given' ? null : [
                'version' => (int) $newest->version,
                'at' => CarbonImmutable::parse($newest->recorded_at)->utc()->toIso8601ZuluString(),
            ],
            'isCurrent' => $status->isCurrent($doctor->id),
            'actions' => ['give' => PublicUrl::to('/console/consent/doctor')],
        ]);
    }

    public function give(ConsentRequest $request, RecordDoctorConsent $record): RedirectResponse
    {
        $record->handle($request->owner(), $request->version());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('doctors.toast.consent_saved')]);

        return back(303);
    }
}
