<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Support\ConsentDue;
use App\Modules\Doctors\Support\OwnDoctor;
use Illuminate\Support\Facades\DB;

/** The props of the page about the own fee (`FeeOffersPageProps`; plan-WP-11 decision 30), for an applicant and for a doctor. */
final class FeeOffersPage
{
    public function __construct(
        private readonly FeeOfferThreads $threads,
        private readonly FeeBounds $bounds,
        private readonly OwnDoctor $own,
        private readonly ConsentDue $consent,
    ) {}

    /** @return array<string, mixed> */
    public function props(User $reader): array
    {
        $doctor = $this->own->get($reader);
        $open = $this->threads->open($doctor->id);
        $mayOffer = in_array($doctor->status, OfferRows::MAY_OFFER, true);
        $speciality = DB::table('doctor_specialities as l')->join('specialities as s', 's.id', '=', 'l.speciality_id')
            ->where('l.doctor_id', $doctor->id)->where('l.is_primary', true)->first(['s.name_bn', 's.name_en']);

        return [
            'consentDueUrl' => $this->consent->addressWhenDue($doctor),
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
}
