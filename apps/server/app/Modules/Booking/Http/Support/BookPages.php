<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Areas\AreaTree;
use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorNow;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\InvalidListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Booking\Actions\Danger\LeaveEmergency;
use App\Modules\Booking\Actions\Referrals\BookReferral;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Http\Requests\FindDoctors;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Booking\Support\InstantDesk;
use App\Modules\Booking\Support\ReferralAccess;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\Doctors\Support\FreeSlots;
use App\Modules\Support\Actions\EmergencyHelp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the pages from "is my area served" to a free time show (plan-WP-12 decisions 7 to 13), for whoever books: the patient's side on the
 * pages of the patient, and a health worker beside the patient on the pages of a session ($isHelped), who learns less of them.
 */
final readonly class BookPages
{
    private const int DOCTORS_A_PAGE = 20;

    public function __construct(
        private BookingAccess $access,
        private BookingParts $parts,
        private PaymentDoor $payments,
        private DangerGate $gate,
        private BookingWay $way,
        private DangerQuestions $questions,
        private EmergencyHelp $help,
        private ConsentStatus $consents,
        private PublicDoctorDirectory $directory,
        private TimesOnOffer $offer,
        private FreeSlots $slots,
        private UpcomingBookings $upcoming,
        private SettingsService $settings,
        private DoctorOfOwnSide $ownSide,
        private BookReferral $referrals,
        private ReferralPages $referralPages,
        private Clock $clock,
        private AreaTree $areas,
        private LeaveEmergency $leave,
        private InstantDesk $desk,
        private DoctorNow $doctorNow,
        private PersonNames $names,
    ) {}

    /** @return array<string, mixed> BookingStartPage */
    public function start(Request $request, User $user, string $personId, bool $isHelped = false): array
    {
        $basis = $this->access->side($user, $personId);
        $area = $this->way->area($personId);
        $doctorId = $this->way->doctorId($request->query('doctor'));
        $to = ! $isHelped && $request->query('to') === BookingWay::TO_INSTANT ? BookingWay::TO_INSTANT : null;
        $clear = $this->gate->clearCheck($personId, $user->id);
        $list = $this->questions->forPerson($personId);
        $termsWait = ! $this->consents->isCurrentFor($personId);
        // Only the person and the family manager agree to the terms: a caregiver hears who can, and gets no link that would refuse them.
        // Beside a health worker the terms are agreed to on the phone of the patient.
        $mayAgree = ! $isHelped && in_array($basis, [PersonBasis::Own, PersonBasis::FamilyManager], true);

        return [
            'barName' => $this->bar($basis, $personId, $isHelped),
            'bookingOpen' => $this->payments->isOpen(),
            'coverage' => $area,
            'outsideText' => $area === 'not_covered' ? $this->way->outsideText() : null,
            'profileUrl' => $isHelped ? null : $this->way->profileUrl($user, $personId, $basis),
            'consentUrl' => $termsWait && $mayAgree ? "/app/people/{$personId}/consents/renew" : null,
            'consentWaits' => $termsWait && ! $mayAgree ? Words::get('booking.consent_waits') : null,
            'dangerList' => $list,
            'clearUntil' => $clear === null ? null : $this->gate->countsUntil($clear)->toIso8601ZuluString(),
            'checkUrl' => "/app/people/{$personId}/danger-checks",
            // Nobody can be asked now, and a sign was ticked for this person a moment ago: there is no way on.
            'nextUrl' => $list === null && $this->gate->isDue($personId, $user->id) ? null : $this->way->next($personId, $doctorId, $to),
            'doctorId' => $doctorId,
            'to' => $to,
            'emergencyUrl' => $this->parts->emergencyUrl($personId),
            'help' => $this->help->handle($isHelped ? null : $this->access->homeArea($user, $personId)),
        ];
    }

    /** @return array<string, mixed> BookingDoctorsPage */
    public function doctors(Request $request, User $user, string $personId, bool $isHelped = false): array
    {
        $basis = $this->access->side($user, $personId);
        // A referral says something about their health: nobody who helps is told of it, and the address holds its id alone.
        $referral = ! $isHelped && ReferralAccess::mayAnswer($basis) ? $this->referralPages->field($personId, $request->query('referral')) : null;
        $asked = FindDoctors::from($request, $referral['speciality'] ?? null);
        try {
            $page = $this->directory->list($asked->filters, App::getLocale(), $asked->cursor, self::DOCTORS_A_PAGE);
        } catch (InvalidListQuery) {
            $page = $this->directory->list($asked->filters, App::getLocale(), null, self::DOCTORS_A_PAGE);
        }
        $next = $page->nextCursor === null ? null : FindDoctors::seal($page->nextCursor);

        return [
            'barName' => $this->bar($basis, $personId, $isHelped),
            'doctors' => [
                'data' => array_map(fn (DoctorCard $doctor): array => ['doctor' => $doctor->toArray(), 'timesUrl' => BookingWay::times($personId, $doctor->id)], $page->items),
                'meta' => ['limit' => self::DOCTORS_A_PAGE, 'has_more' => $next !== null, 'next_cursor' => $next],
                'links' => ['next' => $next === null ? null : $asked->next(BookingWay::doctors($personId), $next)],
            ],
            'specialities' => $this->directory->options(App::getLocale())->specialities,
            'referral' => $referral,
            'bookingOpen' => $this->payments->isOpen(),
            'checkUrl' => $this->gate->isDue($personId, $user->id) ? BookingWay::start($personId) : null,
            'emergencyUrl' => $this->parts->emergencyUrl($personId),
        ];
    }

    /** @return array<string, mixed> BookingTimesPage */
    public function times(Request $request, User $user, string $personId, string $doctor, bool $isHelped = false): array
    {
        $basis = $this->access->side($user, $personId);
        $card = ($this->directory->find(strtolower($doctor), App::getLocale()) ?? throw new NotFoundHttpException)->card;

        $now = $this->clock->now();
        $ownDoctor = $this->ownSide->words($card->id, $personId, $user);
        $byDay = $ownDoctor === null ? self::byDay($this->offer->of($card->id, $now, $this->slots->lastDayEnds($now))) : [];
        $days = self::days($now, $this->settings->int('booking.max_days_ahead'));
        $asked = $request->query('day');
        $day = is_string($asked) && in_array($asked, $days, true) ? $asked : (array_key_first($byDay) ?? $days[0]);
        $check = $this->gate->clearCheck($personId, $user->id);
        $mayBook = $ownDoctor === null && $this->payments->isOpen() && $this->way->area($personId) === 'covered' && $this->consents->isCurrentFor($personId)
            && ! $this->gate->isDue($personId, $user->id);
        // The browser never names a kind: whoever agreed to a referral to this doctor books it here, at the same price.
        // A referral says something about their health, so nobody who helps is told of it.
        $referral = $mayBook && ! $isHelped && ReferralAccess::mayAnswer($basis) ? $this->referrals->waitingFor($personId, $card->id) : null;
        // Too many unpaid bookings are counted for the login, so the one to pay may be of another person of the family.
        $unpaid = $this->upcoming->personOfUnpaid($user->id);

        return [
            'barName' => $this->bar($basis, $personId, $isHelped),
            'doctor' => $card->toArray(),
            'day' => $day,
            'days' => array_map(fn (string $one): array => ['day' => $one, 'free' => count($byDay[$one] ?? [])], $days),
            'times' => $byDay[$day] ?? [],
            'holdMinutes' => $this->settings->int('booking.hold_minutes'),
            'ownDoctor' => $ownDoctor,
            'referral' => $this->referralPages->note($referral),
            'bookUrl' => match (true) {
                ! $mayBook => null,
                $referral !== null => ReferralPages::bookUrl($personId, $referral),
                default => "/app/people/{$personId}/bookings",
            },
            'dangerCheckId' => $check?->id,
            'bookingsUrl' => $isHelped ? '/app' : '/app/people/'.($unpaid !== null && $this->access->isSide($user, $unpaid) ? $unpaid : $personId).'/bookings',
            'startUrl' => BookingWay::start($personId, $card->id),
            'doctorsUrl' => BookingWay::doctors($personId),
            'emergencyUrl' => $this->parts->emergencyUrl($personId),
        ];
    }

    /**
     * @param  string|null  $checkId  the check that was answered with a tick a moment ago
     * @return array<string, mixed> EmergencyPage
     */
    public function emergency(Request $request, User $user, string $personId, ?string $checkId, bool $isHelped = false): array
    {
        $basis = $this->access->side($user, $personId);

        $asked = $request->query('upazila');
        $place = is_string($asked) ? $this->areas->findUpazila(strtolower($asked)) : null;
        // The page is for where they are now. Where the patient lives is not for whoever helps them: they pick the place.
        if ($place === null && ! $isHelped) {
            $home = $this->access->homeArea($user, $personId);
            $place = $home === null ? null : $this->areas->findUpazila($home);
        }

        return [
            'barName' => $this->bar($basis, $personId, $isHelped),
            'help' => $this->help->handle($place?->upazila->id),
            'place' => $place === null ? null : ['id' => $place->upazila->id, 'nameBn' => $place->upazila->nameBn, 'nameEn' => $place->upazila->nameEn],
            // Whoever ticked the sign may still want a doctor of ours: they go first (plan-WP-12 decision 40). 999 stays above it.
            'doctorNowUrl' => ! $isHelped && $this->gate->urgentCheck($personId, $user->id) !== null && $this->doctorNow->isOffered() && $this->desk->state(InstantDesk::DANGER, $user->id, $personId)->isOpen() ? BookingWay::instant($personId) : null,
            'areasUrl' => '/api/v1/emergency-help/areas',
            'leftUrl' => $checkId !== null && $this->leave->isOpen($user, $personId, $checkId) ? "/app/people/{$personId}/danger-checks/{$checkId}/left" : null,
            'homeUrl' => '/app',
        ];
    }

    /** Whoever helps somebody always sees whom. */
    private function bar(PersonBasis $basis, string $personId, bool $isHelped): ?string
    {
        return $isHelped ? $this->names->ofPerson($personId) : $this->parts->nameInBar($basis, $personId);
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
