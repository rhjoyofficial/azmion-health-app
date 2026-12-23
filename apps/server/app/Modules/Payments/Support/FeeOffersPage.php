<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorRows;
use Illuminate\Support\Facades\DB;

/** The props of the page about the own fee (`FeeOffersPageProps`; plan-WP-11 decision 30), for an applicant and for a doctor. */
final class FeeOffersPage
{
    public function __construct(
        private readonly FeeOfferThreads $threads,
        private readonly FeeBounds $bounds,
        private readonly DoctorConsentStatus $consent,
    ) {}

    /** @return array<string, mixed> */
    public function props(User $reader): array
    {
        $doctor = DB::table('doctors')->whereIn('id', DoctorRows::ownIds($reader))->first(['id', 'status']);
        abort_if($doctor === null, 404);
        $open = $this->threads->open($doctor->id);
        $mayOffer = in_array($doctor->status, OfferRows::MAY_OFFER, true);
        $speciality = DB::table('doctor_specialities as l')->join('specialities as s', 's.id', '=', 'l.speciality_id')
            ->where('l.doctor_id', $doctor->id)->where('l.is_primary', true)->first(['s.name_bn', 's.name_en']);

        return [
            'consentDueUrl' => $this->isConsentDue($doctor->id, $doctor->status) ? PublicUrl::to('/console/consent/doctor') : null,
            'threads' => $this->threads->of($doctor->id),
            'speciality' => $speciality === null ? null : ['bn' => $speciality->name_bn, 'en' => $speciality->name_en],
            // None while the status lets nobody name an amount: then an open offer can be declined and not countered.
            'modes' => $mayOffer ? FeeKey::MODES : [],
            'bounds' => $this->bounds->forPage(),
            'canAccept' => $doctor->status === DoctorStatus::Approved->value,
            'actions' => [
                'propose' => $open === null && $mayOffer ? PublicUrl::to('/console/fee-offers') : null,
                'answer' => $open?->made_by_side === OfferSide::Admin->value ? PublicUrl::to("/console/fee-offers/{$open->id}/answer") : null,
                'withdraw' => $open?->made_by_side === OfferSide::Doctor->value ? PublicUrl::to("/console/fee-offers/{$open->id}") : null,
            ],
        ];
    }

    /** The same rule as the other pages of the console (decision 46): only a doctor who works here is asked again. */
    private function isConsentDue(string $doctorId, string $status): bool
    {
        return in_array($status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true)
            && $this->consent->currentVersion() !== null && ! $this->consent->isCurrent($doctorId);
    }
}
