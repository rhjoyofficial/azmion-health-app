<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Directory\DoctorCard;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\InvalidListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Actions\Referrals\BookReferral;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Http\Requests\FindDoctors;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Http\Support\BookingWay;
use App\Modules\Booking\Http\Support\ChosenPerson;
use App\Modules\Booking\Http\Support\DangerQuestions;
use App\Modules\Booking\Http\Support\ReferralPages;
use App\Modules\Booking\Http\Support\TimesOnOffer;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Booking\Support\ReferralAccess;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\Doctors\Support\FreeSlots;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\EmergencyHelp;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * From "is my area served" to a free time (plan-WP-12 decisions 7 to 13). Every page asks BookingAccess::side(): the middleware
 * also lets in somebody the bookings are only shared with, and they book nothing. The pages only show; BookConsult asks everything
 * again.
 */
final class BookController
{
    private const int DOCTORS_A_PAGE = 20;

    /** The button on the public page of a doctor names no person: on to the one who was picked last, else to the own first page. */
    public function doctor(Request $request, ChosenPerson $chosen, string $doctor): RedirectResponse
    {
        return redirect(BookingWay::start($chosen->idFor($request, AccountPages::user($request)), strtolower($doctor)));
    }

    public function start(
        Request $request, BookingAccess $access, BookingParts $parts, PaymentDoor $payments, DangerGate $gate, BookingWay $way, DangerQuestions $questions, EmergencyHelp $help, ConsentStatus $consents,
    ): Response {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $basis = $access->side($user, $personId);
        $area = $way->area($personId);
        $doctorId = $way->doctorId($request->query('doctor'));
        $to = $request->query('to') === BookingWay::TO_INSTANT ? BookingWay::TO_INSTANT : null;
        $clear = $gate->clearCheck($personId, $user->id);
        $list = $questions->forPerson($personId);
        $termsWait = ! $consents->isCurrentFor($personId);
        // Only the person and the family manager agree to the terms: a caregiver hears who can, and gets no link that would refuse them.
        $mayAgree = in_array($basis, [PersonBasis::Own, PersonBasis::FamilyManager], true);

        return AuthPages::render('patient/booking/start', [
            'barName' => $parts->nameInBar($basis, $personId),
            'bookingOpen' => $payments->isOpen(),
            'coverage' => $area,
            'outsideText' => $area === 'not_covered' ? $way->outsideText() : null,
            'profileUrl' => $way->profileUrl($user, $personId, $basis),
            'consentUrl' => $termsWait && $mayAgree ? "/app/people/{$personId}/consents/renew" : null,
            'consentWaits' => $termsWait && ! $mayAgree ? Words::get('booking.consent_waits') : null,
            'dangerList' => $list,
            'clearUntil' => $clear === null ? null : $gate->countsUntil($clear)->toIso8601ZuluString(),
            'checkUrl' => "/app/people/{$personId}/danger-checks",
            // Nobody can be asked now, and a sign was ticked for this person a moment ago: there is no way on.
            'nextUrl' => $list === null && $gate->isDue($personId, $user->id) ? null : $way->next($personId, $doctorId, $to),
            'doctorId' => $doctorId,
            'to' => $to,
            'emergencyUrl' => $parts->emergencyUrl($personId),
            'help' => $help->handle($access->homeArea($user, $personId)),
        ]);
    }

    public function doctors(Request $request, BookingAccess $access, BookingParts $parts, PaymentDoor $payments, DangerGate $gate, PublicDoctorDirectory $directory): Response
    {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $basis = $access->side($user, $personId);
        $asked = FindDoctors::from($request);
        try {
            $page = $directory->list($asked->filters, App::getLocale(), $asked->cursor, self::DOCTORS_A_PAGE);
        } catch (InvalidListQuery) {
            $page = $directory->list($asked->filters, App::getLocale(), null, self::DOCTORS_A_PAGE);
        }
        $next = $page->nextCursor === null ? null : FindDoctors::seal($page->nextCursor);

        return AuthPages::render('patient/booking/doctors', [
            'barName' => $parts->nameInBar($basis, $personId),
            'doctors' => [
                'data' => array_map(fn (DoctorCard $doctor): array => ['doctor' => $doctor->toArray(), 'timesUrl' => BookingWay::times($personId, $doctor->id)], $page->items),
                'meta' => ['limit' => self::DOCTORS_A_PAGE, 'has_more' => $next !== null, 'next_cursor' => $next],
                'links' => ['next' => $next === null ? null : $asked->next(BookingWay::doctors($personId), $next)],
            ],
            'specialities' => $directory->options(App::getLocale())->specialities,
            'bookingOpen' => $payments->isOpen(),
            'checkUrl' => $gate->isDue($personId, $user->id) ? BookingWay::start($personId) : null,
            'emergencyUrl' => $parts->emergencyUrl($personId),
        ]);
    }

    public function times(
        Request $request, BookingAccess $access, BookingParts $parts, PaymentDoor $payments, DangerGate $gate, BookingWay $way, PublicDoctorDirectory $directory, TimesOnOffer $offer, FreeSlots $slots, ConsentStatus $consents,
        UpcomingBookings $upcoming, SettingsService $settings, DoctorOfOwnSide $ownSide, BookReferral $referrals, ReferralPages $referralPages, Clock $clock, string $person, string $doctor,
    ): Response {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $basis = $access->side($user, $personId);
        $card = ($directory->find(strtolower($doctor), App::getLocale()) ?? throw new NotFoundHttpException)->card;

        $now = $clock->now();
        $ownDoctor = $ownSide->words($card->id, $personId, $user);
        $byDay = $ownDoctor === null ? self::byDay($offer->of($card->id, $now, $slots->lastDayEnds($now))) : [];
        $days = self::days($now, $settings->int('booking.max_days_ahead'));
        $asked = $request->query('day');
        $day = is_string($asked) && in_array($asked, $days, true) ? $asked : (array_key_first($byDay) ?? $days[0]);
        $check = $gate->clearCheck($personId, $user->id);
        $mayBook = $ownDoctor === null && $payments->isOpen() && $way->area($personId) === 'covered' && $consents->isCurrentFor($personId)
            && ! $gate->isDue($personId, $user->id);
        // The browser never names a kind: whoever agreed to a referral to this doctor books it here, at the same price.
        $referral = $mayBook && ReferralAccess::mayAnswer($basis) ? $referrals->waitingFor($personId, $card->id) : null;
        // Too many unpaid bookings are counted for the login, so the one to pay may be of another person of the family.
        $unpaid = $upcoming->personOfUnpaid($user->id);

        return AuthPages::render('patient/booking/times', [
            'barName' => $parts->nameInBar($basis, $personId),
            'doctor' => $card->toArray(),
            'day' => $day,
            'days' => array_map(fn (string $one): array => ['day' => $one, 'free' => count($byDay[$one] ?? [])], $days),
            'times' => $byDay[$day] ?? [],
            'holdMinutes' => $settings->int('booking.hold_minutes'),
            'ownDoctor' => $ownDoctor,
            'referral' => $referralPages->note($referral),
            'bookUrl' => match (true) {
                ! $mayBook => null,
                $referral !== null => ReferralPages::bookUrl($personId, $referral),
                default => "/app/people/{$personId}/bookings",
            },
            'dangerCheckId' => $check?->id,
            'bookingsUrl' => '/app/people/'.($unpaid !== null && $access->isSide($user, $unpaid) ? $unpaid : $personId).'/bookings',
            'startUrl' => BookingWay::start($personId, $card->id),
            'doctorsUrl' => BookingWay::doctors($personId),
            'emergencyUrl' => $parts->emergencyUrl($personId),
        ]);
    }

    /**
     * @template T of array{startsAt: string}
     *
     * @param  list<T>  $times
     * @return array<string, list<T>> by the day in Bangladesh
     */
    private static function byDay(array $times): array
    {
        $days = [];
        foreach ($times as $time) {
            $days[DhakaTime::date(CarbonImmutable::parse($time['startsAt']))][] = $time;
        }

        return $days;
    }

    /** @return non-empty-list<string> today and as many days as can be booked */
    private static function days(CarbonImmutable $now, int $ahead): array
    {
        $today = DhakaTime::toDhaka($now)->startOfDay();

        return array_map(fn (int $after): string => $today->addDays($after)->format('Y-m-d'), range(0, max(0, $ahead)));
    }
}
