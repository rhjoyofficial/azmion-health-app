<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Console;

use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Referrals\ProposeReferral;
use App\Modules\Booking\Http\Requests\ProposeReferralRequest;
use App\Modules\Booking\Http\Requests\ReferralDoctorsRequest;
use App\Modules\Booking\Support\ReferralOffer;
use App\Modules\Doctors\Actions\Catalogue\ListPublicSpecialities;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The form DC-28 of the workspace (plan-WP-19 decision 28): to whom the patient can be sent, and the sending. */
final class ConsultReferralController
{
    /** Doctors on one page of the form. */
    private const int PAGE = 10;

    public function index(ReferralDoctorsRequest $request, string $consult, ReferralOffer $offer, PublicDoctorDirectory $doctors, ListPublicSpecialities $specialities): JsonResponse
    {
        $doctor = AccountPages::user($request);
        if ($offer->of($doctor, strtolower($consult)) === null) {
            throw new NotFoundHttpException;
        }
        $locale = App::getLocale();
        $own = ApprovedDoctor::idOf($doctor);
        $page = $doctors->list(new DoctorFilters(q: $request->name()), $locale, $request->cursor(), self::PAGE);

        return self::answer([
            // Only where the patient finds a doctor.
            'specialities' => array_values(array_map(
                fn (array $one): array => ['id' => $one['id'], 'name' => $one[$locale === 'bn' ? 'name_bn' : 'name_en']],
                array_filter($specialities->handle(), fn (array $one): bool => $one['doctor_count'] > 0),
            )),
            'doctors' => [
                'data' => array_values(array_map(
                    fn (DoctorCard $one): array => ['id' => $one->id, 'name' => trim("{$one->title} {$one->name}"), 'line' => $one->qualificationLine, 'specialities' => $one->specialities],
                    array_filter($page->items, fn (DoctorCard $one): bool => $one->id !== $own),
                )),
                'nextCursor' => $page->nextCursor,
            ],
        ]);
    }

    public function store(ProposeReferralRequest $request, ProposeReferral $propose): JsonResponse
    {
        $referral = $propose->handle(AccountPages::user($request), $request->wish());

        return self::answer(['data' => ['id' => $referral->id, 'status' => $referral->status, 'expires_at' => $referral->expires_at->toIso8601ZuluString()]], 201);
    }

    /** @param  array<string, mixed>  $data */
    private static function answer(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private']);
    }
}
