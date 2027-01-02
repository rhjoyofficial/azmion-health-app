<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\HeldMoney;
use App\Modules\Booking\Contracts\MoneyBack;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingRefunds;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Booking\Support\DoctorsMove;
use App\Modules\Booking\Support\HelperNames;
use App\Modules\Booking\Support\RefundRule;
use App\Modules\Booking\Support\RefundShare;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Booking\Support\YesBeforePaying;
use App\Modules\Calls\Actions\NameConsent;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\CannotCome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use LogicException;

/**
 * The parts of a page of WP-12a that more than one group shows (`types/booking-pages.d.ts`), so that no group waits for
 * another: the facts of a booking, its rules, what is owed back, its earlier times, and the offers to cancel, to say yes and to
 * pay. It asks nobody for a permission: the controller has asked BookingAccess before.
 */
final class BookingParts
{
    public function __construct(
        private readonly BookedWith $with,
        private readonly HelperNames $helpers,
        private readonly CannotCome $cannotCome,
        private readonly ConsultFacts $consults,
        private readonly NameConsent $nameConsent,
        private readonly GiveConsultConsent $consent,
        private readonly YesBeforePaying $yes,
        private readonly ConsentHolds $consentHolds,
        private readonly Interventions $interventions,
        private readonly PersonAccess $people,
        private readonly PersonSide $side,
        private readonly PersonNames $names,
        private readonly BookingAccess $access,
        private readonly PaymentDoor $payments,
        private readonly CallPresence $presence,
        private readonly MoneyBack $money,
        private readonly HeldMoney $held,
        private readonly BookingRefunds $refunds,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly CallDoor $call,
    ) {}

    /** @return array<string, mixed> BookingFacts */
    public function facts(Booking $booking): array
    {
        return $this->factsOf([$booking])[$booking->id];
    }

    /**
     * @param  list<Booking>  $bookings  one page of a list: three reads for all of them
     * @return array<string, array<string, mixed>> BookingFacts by booking id
     */
    public function factsOf(array $bookings): array
    {
        $ids = fn (string $column): array => array_values(array_unique(array_filter(array_map(fn (Booking $one): ?string => $one->getAttribute($column), $bookings))));
        $doctors = $this->with->doctors($ids('doctor_id'));
        $specialities = $this->with->specialities($ids('speciality_id'), App::getLocale());
        $ends = $this->with->ends($ids('slot_id'));
        $helpers = $this->helpers->of($bookings);
        $nobody = ['name' => null, 'title' => null, 'photoSmallUrl' => null, 'bmdcNumber' => null];

        $facts = [];
        foreach ($bookings as $booking) {
            $facts[$booking->id] = [
                'number' => $booking->number,
                'doctor' => [...($doctors[$booking->doctor_id] ?? $nobody), 'speciality' => $specialities[$booking->speciality_id] ?? null],
                'startsAt' => $booking->scheduled_start?->toIso8601ZuluString(),
                'endsAt' => ($ends[$booking->slot_id] ?? null)?->toIso8601ZuluString(),
                'mode' => $booking->mode,
                'label' => $booking->label,
                'status' => $booking->status,
                'feeTaka' => $booking->fee_taka,
                ...(isset($helpers[$booking->id]) ? ['helpedBy' => $helpers[$booking->id]] : []),
            ];
        }

        return $facts;
    }

    /** Only a confirmed booking can lose its doctor: before that nothing was paid, after that it is over. */
    public function doctorCannotCome(Booking $booking): bool
    {
        return $booking->status === 'confirmed' && $booking->slot_id !== null && $this->cannotCome->is($booking->slot_id);
    }

    /** @return array{fullRefundHours: int, lateRefundBp: int, lastHours: int, maxMoves: int, line: array{beforeDoctorBp: int, afterDoctorBp: int, noDoctorBp: int}|null} CancelRules */
    public function rules(Booking $booking): array
    {
        $rules = RuleSnapshot::of($booking);

        return [
            'fullRefundHours' => $rules->fullRefundHours, 'lateRefundBp' => $rules->lateRefundBp, 'lastHours' => $rules->lastHours, 'maxMoves' => $rules->maxMoves,
            'line' => $booking->kind === BookingKind::Instant->value ? ['beforeDoctorBp' => $rules->queueLeaveBp, 'afterDoctorBp' => $rules->queueLeaveAfterDoctorBp, 'noDoctorBp' => $rules->queueTimeoutBp] : null,
        ];
    }

    /** @return array<string, mixed>|null RefundLine, for the side (in `own`) and the office. Never for a reader */
    public function refund(Booking $booking): ?array
    {
        return $this->refundsOf([$booking])[$booking->id];
    }

    /**
     * @param  list<Booking>  $bookings  one page of a list: the same questions for all of them
     * @return array<string, array<string, mixed>|null> RefundLine by booking id
     */
    public function refundsOf(array $bookings): array
    {
        return $this->refunds->of($bookings);
    }

    /** @return list<array{from: string, to: string, movedAt: string, doctorCouldNotCome: bool}> EarlierTime, oldest first; another doctor at the same time is none */
    public function earlier(Booking $booking): array
    {
        return array_values($booking->moves()->where('cause', '<>', DoctorsMove::PASSED)->orderBy('moved_at')->orderBy('id')->get()->map(fn (BookingMove $move): array => [
            'from' => $move->from_start->toIso8601ZuluString(),
            'to' => $move->to_start->toIso8601ZuluString(),
            'movedAt' => $move->moved_at->toIso8601ZuluString(),
            'doctorCouldNotCome' => in_array($move->cause, ['doctor_out', DoctorsMove::MOVED], true),
        ])->all());
    }

    /**
     * What the patient's side gets back when it cancels now, said before the button (decisions 29 and 30). An open due of the booking is
     * taken off already, so what is shown is what comes.
     *
     * @return array{url: string, shareBp: int|null, shareTaka: int|null, dueTaka: int, asksRefundTo: bool,
     *     paidBy: array{who: string, name: string|null}|null}|null CancelOffer; null once it has started or is over
     */
    public function cancelOffer(User $viewer, Booking $booking): ?array
    {
        $start = $booking->scheduled_start;
        if ($booking->kind === BookingKind::Instant->value) {
            // Out of the line leads the waiting page (leaveOffer()).
            return $booking->status === 'pending_payment' ? $this->offer($viewer, 'cancel', $booking, null) : null;
        }
        $now = $this->clock->now();
        if (! in_array($booking->status, ['pending_payment', 'confirmed'], true) || $start === null || $now->greaterThanOrEqualTo($start)) {
            return null;
        }
        $share = $booking->status === 'confirmed'
            ? RefundRule::patientCancels($booking, $booking->moves()->get(), $now, $this->doctorCannotCome($booking)) : null;

        return $this->offer($viewer, 'cancel', $booking, $share);
    }

    /**
     * What leaving the line of "a doctor now" gives back at this moment.
     *
     * @return array{url: string, shareBp: int|null, shareTaka: int|null, dueTaka: int, asksRefundTo: bool,
     *     paidBy: array{who: string, name: string|null}|null}|null CancelOffer; null when it cannot be left any more
     */
    public function leaveOffer(User $viewer, Booking $booking, ?QueueEntry $entry): ?array
    {
        return in_array($booking->status, ['in_queue', 'assigned'], true)
            ? $this->offer($viewer, 'queue', $booking, RefundRule::leavesQueue($booking, $entry, $this->clock->now(), $this->presence->of($booking->id))) : null;
    }

    /** The waiting page of an instant consult that stands in the line or has its doctor; null for every other booking. */
    public static function waitUrl(Booking $booking): ?string
    {
        return $booking->kind === BookingKind::Instant->value && in_array($booking->status, ['in_queue', 'assigned', 'in_call'], true) ? self::address('queue', $booking) : null;
    }

    /** @return array{url: string, shareBp: int|null, shareTaka: int|null, dueTaka: int, asksRefundTo: bool, paidBy: array{who: string, name: string|null}|null} CancelOffer */
    private function offer(User $viewer, string $what, Booking $booking, ?RefundShare $share): array
    {
        $offer = $this->offeredBack($booking, $share);

        return [
            'url' => self::address($what, $booking),
            'shareBp' => $share?->bp,
            'shareTaka' => $offer['backTaka'],
            'dueTaka' => $offer['dueTaka'],
            'asksRefundTo' => $offer['backTaka'] > 0 && $this->settings->enum('refunds.destination') === 'patient_choice',
            'paidBy' => match (count($offer['payerIds'])) {
                0 => null,
                1 => $this->actedBy($viewer, $booking, $offer['payerIds'][0]),
                // Two logins paid a part each, and each gets its own back: no name would be true.
                default => ['who' => 'helper', 'name' => null],
            },
        ];
    }

    /**
     * Money for a booking that is still looked at: until when at the latest. Only where that money may still buy it or has nothing to buy
     * any more; a consult that is paid is not in question.
     *
     * @param  list<Booking>  $bookings
     * @return array<string, string> by booking id; one without such money is not in it
     */
    public function checkedUntilOf(array $bookings): array
    {
        $open = array_filter($bookings, static fn (Booking $one): bool => in_array($one->status, ['pending_payment', 'expired', 'cancelled'], true));

        return array_map(static fn (CarbonImmutable $until): string => $until->toIso8601ZuluString(), $this->held->until(array_values(array_map(static fn (Booking $one): string => $one->id, $open))));
    }

    /** @return array{backTaka: int|null, dueTaka: int, payerIds: list<string>} what this share comes to in money now; null for an unpaid booking */
    public function offeredBack(Booking $booking, ?RefundShare $share): array
    {
        return $this->offeredBackOf([$booking], [$booking->id => $share?->bp])[$booking->id] ?? ['backTaka' => null, 'dueTaka' => 0, 'payerIds' => []];
    }

    /**
     * @param  list<Booking>  $bookings
     * @param  array<string, int|null>  $shares  basis points by booking id; null: nothing was paid
     * @return array<string, array{backTaka: int, dueTaka: int, payerIds: list<string>}> by booking id, for those with a share
     */
    public function offeredBackOf(array $bookings, array $shares): array
    {
        $asked = [];
        foreach ($bookings as $booking) {
            if (($shares[$booking->id] ?? null) !== null) {
                $asked[$booking->id] = ['feeTaka' => $booking->fee_taka, 'bp' => $shares[$booking->id]];
            }
        }

        return $this->money->offered($asked);
    }

    /** @return array{state: string, text: array{version: int, locale: string, title: string, body: string}|null, giveUrl: string|null} ConsentStep */
    public function consent(User $viewer, Booking $booking): array
    {
        $consult = $this->consults->of($booking->id) ?? throw new LogicException("booking {$booking->id} has no consult");
        $mayTick = $this->consent->methodFor($viewer, $booking->person_id) !== null;
        $text = $mayTick ? $this->consent->text(App::getLocale()) : null;
        // A yes to the doctor before is no yes to this one. While another doctor is offered, the yes goes with that answer.
        $state = $this->yes->state($viewer, $booking->person_id, $this->consentHolds->for($booking) ? $consult['consentRecordId'] : null);
        $canGive = $state === 'due' && $text !== null && $this->interventions->pendingOf($booking->id) === null && $this->nameConsent->canStill($consult['id'], $booking->person_id);

        return [
            'state' => $state,
            'text' => $text === null ? null : ['version' => $text->version, 'locale' => $text->locale, 'title' => $text->title, 'body' => $text->body],
            'giveUrl' => $canGive ? self::address('consent', $booking) : null,
        ];
    }

    /** @return array{kind: string, url: string|null} PayStep; the address is null for a caregiver without the scope `payments` */
    public function pay(User $viewer, Booking $booking): array
    {
        $step = $this->payments->next($booking->id);
        $mayPay = in_array($this->people->basis($viewer, $booking->person_id, Scope::Payments), [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver], true);

        return ['kind' => $step->kind, 'url' => $mayPay ? ($step->url ?? self::address('pay', $booking)) : null];
    }

    /** @return array{who: string, name: string|null} ActedBy */
    public function bookedBy(User $viewer, Booking $booking): array
    {
        return $this->actedBy($viewer, $booking, $booking->booked_by_user_id);
    }

    /** @return array{who: string, name: string|null}|null ActedBy of the last move; null when it was never moved */
    public function movedBy(User $viewer, Booking $booking): ?array
    {
        $move = $booking->moves()->orderByDesc('moved_at')->orderByDesc('id')->first();

        return $move === null ? null : $this->actedBy($viewer, $booking, $move->moved_by);
    }

    /** @return array{who: string, name: string|null}|null ActedBy; null when it is not cancelled */
    public function cancelledBy(User $viewer, Booking $booking): ?array
    {
        return $booking->status === 'cancelled' ? $this->actedBy($viewer, $booking, $booking->cancelled_by) : null;
    }

    /**
     * Who else reads the form and hears the recording because they may book for the person. Only the person and a manager of the
     * family are told: a caregiver does not learn who the other caregivers are.
     *
     * @return array{names: list<string>, personName: string|null}|null OtherReaders; null when there is nobody
     */
    public function readers(User $viewer, Booking $booking): ?array
    {
        if (! in_array($this->people->basis($viewer, $booking->person_id, Scope::Bookings), [PersonBasis::Own, PersonBasis::FamilyManager], true)) {
            return null;
        }
        $others = User::query()->whereIn('id', array_diff($this->side->userIds($booking->person_id, Scope::Bookings), [$viewer->id]))->orderBy('id')->get()
            ->reject(fn (User $one): bool => ! $this->access->opensForm($one, $booking->person_id) || $this->access->isHiddenFrom($one, $booking));
        if ($others->isEmpty()) {
            return null;
        }
        $names = $this->names->ofLogins($others->modelKeys());

        return [
            'names' => array_values($others->map(fn (User $one): string => $names[$one->id] ?? Words::get('booking.readers.nameless'))->all()),
            'personName' => $this->names->ofPerson($booking->person_id),
        ];
    }

    /**
     * bookedBy() for a page of a list: three questions, whatever the number of rows.
     *
     * @param  list<Booking>  $bookings
     * @return array<string, array{who: string, name: string|null}> ActedBy by booking
     */
    public function bookedByOf(User $viewer, array $bookings): array
    {
        $acts = [];
        foreach ($bookings as $booking) {
            $acts[$booking->id] = [$booking->person_id, $booking->booked_by_user_id];
        }

        return $this->actedByOf($viewer, $acts);
    }

    /** @return array{who: string, name: string|null} */
    private function actedBy(User $viewer, Booking $booking, ?string $userId): array
    {
        return $this->actedByOf($viewer, [$booking->id => [$booking->person_id, $userId]])[$booking->id];
    }

    /**
     * @param  array<string, array{string, string|null}>  $acts  the person of the booking and the login that did it, by any key
     * @return array<string, array{who: string, name: string|null}> by the same key
     */
    private function actedByOf(User $viewer, array $acts): array
    {
        if ($acts === []) {
            return [];
        }
        $logins = array_values(array_unique(array_filter(array_column($acts, 1), is_string(...))));
        $kinds = User::query()->whereIn('id', $logins)->whereIn('account_kind', ['staff', 'doctor'])->pluck('account_kind', 'id')->all();
        $names = $this->names->ofLogins(array_diff($logins, array_keys($kinds)));
        $owners = $this->names->loginsOf(array_column($acts, 0));

        return array_map(function (array $act) use ($viewer, $kinds, $names, $owners): array {
            [$personId, $userId] = $act;
            $who = match (true) {
                $userId === null => 'system',
                $userId === $viewer->id => 'viewer',
                isset($kinds[$userId]) => $kinds[$userId] === 'staff' ? 'office' : 'doctor',
                ($owners[$personId] ?? null) === $userId => 'patient',
                default => 'helper',
            };

            return ['who' => $who, 'name' => in_array($who, ['patient', 'helper'], true) ? ($names[$userId] ?? null) : null];
        }, $acts);
    }

    /**
     * The name in the bar "acting for", of the person in the ADDRESS: an old tab must not show the person who was picked since. Null
     * for the own person, and for somebody who only reads.
     */
    public function nameInBar(PersonBasis $basis, string $personId): ?string
    {
        return in_array($basis, [PersonBasis::FamilyManager, PersonBasis::Caregiver], true) ? $this->names->ofPerson($personId) : null;
    }

    /** Why the form and the recording are closed to a caregiver who may book, and what to do; null when they are open. */
    public function formClosed(User $viewer, string $personId): ?string
    {
        return $this->access->isSide($viewer, $personId) && ! $this->access->opensForm($viewer, $personId) ? Words::get('booking_errors.form_not_agreed') : null;
    }

    /**
     * The way into the call, or why this login has none although there is a call: a caregiver may book and not join.
     *
     * @return array{callUrl: string|null, callClosed: string|null}
     */
    public function callWay(User $viewer, Booking $booking): array
    {
        $url = $this->call->forPatient($viewer, $booking->id, $booking->person_id);

        return ['callUrl' => $url, 'callClosed' => $url === null && $this->call->isOpen($booking->id) ? Words::get('booking_errors.call_not_yours') : null];
    }

    /** 999 one tap away (BR-10): on the pages that lead to a paid booking. */
    public function emergencyUrl(string $personId): string
    {
        return "/app/people/{$personId}/emergency";
    }

    /** The address of one thing to do with a booking (routes/web-bookings.php). */
    private static function address(string $what, Booking $booking): string
    {
        return "/app/people/{$booking->person_id}/bookings/{$booking->id}/{$what}";
    }
}
