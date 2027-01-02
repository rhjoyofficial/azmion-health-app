<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Directory\DoctorNow;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomeLine;
use App\Core\Ui\HomePart;
use App\Core\Ui\HomeReads;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Actions\Booking\ListBookings;
use App\Modules\Booking\Actions\Intake\OpenForm;
use App\Modules\Booking\Actions\Queue\ReadQueue;
use App\Modules\Booking\Actions\Referrals\ListReferrals;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\InstantDesk;
use App\Modules\Booking\Support\QueuePlace;
use App\Modules\Booking\Support\RunningInstant;
use App\Modules\Calls\Support\RoomOpens;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\CannotCome;
use Carbon\CarbonImmutable;

/**
 * The consults of a person on the home page (PA-15, WP-26): help in danger, the place in the line of "a doctor now", the next consults and
 * what each still needs, and the ways to a doctor. Only for the patient's side; whoever reads it for somebody else leaves the same line in
 * the access log as the list of consults does (HomeReads).
 */
final readonly class BookingHome implements HomePart
{
    /** Three consults say what comes; the list has the rest. */
    private const int MOST = 3;

    private const array NO_CALL = ['callUrl' => null, 'callClosed' => null];

    public function __construct(
        private PersonGuard $guard,
        private BookingAccess $access,
        private ListBookings $list,
        private RunningInstant $running,
        private ReadQueue $line,
        private InstantDesk $desk,
        private DoctorNow $doctorNow,
        private ListReferrals $referrals,
        private BookingParts $parts,
        private OpenForm $form,
        private RoomOpens $opens,
        private CannotCome $cannotCome,
        private BookedWith $with,
        private HomeReads $reads,
        private Clock $clock,
    ) {}

    public function for(HomeAsk $ask): array
    {
        return [
            self::EMERGENCY => fn (): ?string => $this->isSide($ask) && $ask->viewer->can(BookingPermissions::DANGER_CHECK) ? "/app/people/{$ask->personId}/emergency" : null,
            self::NEXT => fn (): ?array => $this->isSide($ask) ? $this->next($ask) : null,
            self::DOCTOR => fn (): ?array => $this->isSide($ask) ? $this->doctor($ask) : null,
            self::WAITS => fn (): array => $this->isSide($ask) ? $this->waits($ask) : [],
        ];
    }

    private function isSide(HomeAsk $ask): bool
    {
        return in_array($this->guard->basisOf($ask->viewer, $ask->personId, Scope::Bookings), [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver], true);
    }

    /** The consult with "a doctor now" that runs for this person; two parts of the page ask for it. */
    private function running(string $personId): ?Booking
    {
        return once(fn (): ?Booking => $this->running->of($personId));
    }

    /** @return array<string, mixed>|null HomeNext; null: nothing runs and nothing comes */
    private function next(HomeAsk $ask): ?array
    {
        $basis = $this->access->side($ask->viewer, $ask->personId);
        $instant = $this->running($ask->personId);
        $instant = $instant !== null && $this->access->sees($ask->viewer, $instant) ? $instant : null;
        $found = array_values($this->list->coming($ask->viewer, $ask->personId)->orderBy('bookings.scheduled_start')->orderBy('bookings.id')->limit(self::MOST + 1)->get()->all());
        $checked = $this->parts->checkedUntilOf($instant === null ? $found : [$instant, ...$found]);
        // A time that was held and not paid is over at once, not when the clean-up has passed.
        $counts = fn (Booking $one): bool => $one->status !== BookingStatus::PendingPayment->value || isset($checked[$one->id]) || $one->pay_by?->greaterThan($this->clock->now()) === true;
        $instant = $instant !== null && $counts($instant) ? $instant : null;
        $coming = array_values(array_filter($found, $counts));
        $shown = array_slice($coming, 0, self::MOST);
        if ($instant === null && $shown === []) {
            return null;
        }
        $runs = $instant === null ? null : $this->instant($ask, $instant, $checked[$instant->id] ?? null);
        $rows = $this->rows($ask, $shown, $checked);
        if ($basis !== PersonBasis::Own) {
            $this->reads->write($ask, $instant === null ? $shown : [$instant, ...$shown], PersonAccess::accessBasis($basis));
        }

        return [
            'running' => $runs,
            'coming' => $rows,
            'hasMore' => count($coming) > self::MOST,
            'listUrl' => MyBookingPages::listUrl($ask->personId),
            'watch' => match (true) {
                $runs !== null || array_intersect(array_column($rows, 'state'), ['open', 'in_call']) !== [] => 'now',
                in_array('today', array_column($rows, 'day'), true) => 'day',
                default => null,
            },
        ];
    }

    /** @return array<string, mixed> HomeRunning */
    private function instant(HomeAsk $ask, Booking $booking, ?string $checkedUntil): array
    {
        $place = $this->line->handle($ask->viewer, $ask->personId, $booking->id);

        return [
            'bookingId' => $booking->id,
            'state' => match (true) {
                $place->word === QueuePlace::UNPAID => $checkedUntil === null ? 'unpaid' : 'checked',
                $booking->status === BookingStatus::InCall->value => 'in_call',
                $place->word === QueuePlace::ASSIGNED => 'assigned',
                default => 'waiting',
            },
            'until' => $place->word === QueuePlace::UNPAID ? $checkedUntil ?? $booking->pay_by?->toIso8601ZuluString() : null,
            'ahead' => $place->ahead,
            'waitMinutes' => $place->waitMinutes,
            'url' => RunningInstant::address($booking),
            ...($place->word === QueuePlace::ASSIGNED ? $this->parts->callWay($ask->viewer, $booking) : self::NO_CALL),
        ];
    }

    /**
     * @param  list<Booking>  $bookings
     * @param  array<string, string>  $checked  until when a payment is looked at, by booking id
     * @return list<array<string, mixed>> HomeConsult
     */
    private function rows(HomeAsk $ask, array $bookings, array $checked): array
    {
        if ($bookings === []) {
            return [];
        }
        $ids = static fn (string $column): array => array_values(array_unique(array_filter(array_map(static fn (Booking $one): ?string => $one->getAttribute($column), $bookings))));
        $doctors = $this->with->doctors($ids('doctor_id'));
        $ends = $this->with->ends($ids('slot_id'));
        $out = MyBookingPages::outOf($bookings, $this->cannotCome);
        $told = $this->told($ask, $bookings);
        // A caregiver may book and not join: nobody is told a time from which they can.
        $mayJoin = $this->guard->basisOf($ask->viewer, $ask->personId, Scope::Consults) !== null;
        $today = DhakaTime::date($this->clock->now());
        $tomorrow = DhakaTime::date($this->clock->now()->addDay());

        $rows = [];
        foreach ($bookings as $booking) {
            /** @var CarbonImmutable $start */
            $start = $booking->scheduled_start;
            $opensAt = $this->opens->at($start);
            $isPaid = $booking->status !== BookingStatus::PendingPayment->value;
            $isOut = isset($out[$booking->id]);
            $call = $isPaid && ! $isOut && $this->clock->now()->greaterThanOrEqualTo($opensAt) ? $this->parts->callWay($ask->viewer, $booking) : self::NO_CALL;
            $doctor = $doctors[$booking->doctor_id] ?? null;
            $rows[] = [
                'id' => $booking->id,
                'doctor' => $doctor === null || $doctor['name'] === null ? null : trim("{$doctor['title']} {$doctor['name']}"),
                'startsAt' => $start->toIso8601ZuluString(),
                'endsAt' => ($ends[$booking->slot_id] ?? null)?->toIso8601ZuluString(),
                'day' => match (DhakaTime::date($start)) {
                    $today => 'today',
                    $tomorrow => 'tomorrow',
                    default => null,
                },
                'mode' => $booking->mode,
                'state' => match (true) {
                    ! $isPaid => isset($checked[$booking->id]) ? 'checked' : 'unpaid',
                    $isOut => 'doctor_out',
                    $booking->status === BookingStatus::InCall->value => 'in_call',
                    $call['callUrl'] !== null => 'open',
                    default => 'coming',
                },
                'until' => $isPaid ? null : $checked[$booking->id] ?? $booking->pay_by?->toIso8601ZuluString(),
                'opensAt' => $isPaid && ! $isOut && $mayJoin && $opensAt->greaterThan($this->clock->now()) ? $opensAt->toIso8601ZuluString() : null,
                'needsForm' => $isPaid && ! $isOut && $told !== null && ! isset($told[$booking->id]) && $this->form->isOpen($booking),
                'url' => MyBookingPages::listUrl($ask->personId)."/{$booking->id}",
                ...$call,
            ];
        }

        return $rows;
    }

    /**
     * Of which of these has the doctor been told something already, in writing or by voice?
     *
     * @param  list<Booking>  $bookings
     * @return array<string, int>|null by booking id; null: this login does not open the form
     */
    private function told(HomeAsk $ask, array $bookings): ?array
    {
        if (! $ask->viewer->can(BookingPermissions::INTAKE_FILL) || ! $this->access->opensForm($ask->viewer, $ask->personId)) {
            return null;
        }
        $ids = array_map(static fn (Booking $one): string => $one->id, $bookings);

        return IntakeForm::query()->toBase()->whereIn('booking_id', $ids)->select('booking_id')
            ->union(VoiceNote::query()->toBase()->whereIn('booking_id', $ids)->select('booking_id'))->pluck('booking_id')->flip()->all();
    }

    /** @return array<string, mixed>|null HomeDoctor */
    private function doctor(HomeAsk $ask): ?array
    {
        if (! $ask->viewer->can(BookingPermissions::BOOK)) {
            return null;
        }
        $runs = $this->running($ask->personId) !== null;
        $state = ! $runs && $ask->viewer->can(BookingPermissions::QUEUE_JOIN) && $this->doctorNow->isOffered()
            ? $this->desk->state(0, $ask->viewer->id, $ask->personId) : null;

        return [
            'now' => $state === null ? null : [
                'state' => $state->word, 'waitMinutes' => $state->waitMinutes, 'opensAt' => $state->opensAt?->toIso8601ZuluString(), 'url' => BookingWay::instant($ask->personId),
            ],
            'bookUrl' => BookingWay::start($ask->personId),
            'isNew' => ! $runs && $this->access->visible($ask->viewer, $ask->personId)->doesntExist(),
        ];
    }

    /** @return list<HomeLine> */
    private function waits(HomeAsk $ask): array
    {
        $waiting = $ask->viewer->can(BookingPermissions::REFERRAL_CONSENT)
            ? $this->referrals->waiting($this->access->side($ask->viewer, $ask->personId), $ask->personId) ?? 0 : 0;

        return $waiting === 0 ? [] : [new HomeLine('referrals', ReferralPages::listUrl($ask->personId), count: $waiting)];
    }
}
