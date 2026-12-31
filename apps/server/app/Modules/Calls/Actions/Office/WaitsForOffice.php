<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Office;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\CallHeads;
use App\Modules\Calls\Actions\Room\DecideOverdue;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallPermissions;
use Carbon\CarbonImmutable;

/**
 * What waits for a word of the office (plan-WP-16 decision 11), the oldest first, in two parts:
 *
 *   ended      the call is over and nobody said whether the patient got enough ("Every end", row 19), also when the consult was closed
 *              meanwhile: closing answers nothing (Consult::waitsForAnswer()). Answered here
 *   unjudged   the time is over and nobody can say who was there (`unknown`, row 2). Answered on the page of the booking: it is the
 *              no-show rule of WP-12 that moves the booking. It begins when the office is told (DecideOverdue): a doctor may still
 *              be in the call before
 */
final class WaitsForOffice
{
    public const int AT_ONCE = 100;

    /** Of so many bookings at most the question "who was there" is asked for one page, the oldest first; each costs a few reads. */
    private const int JUDGED_AT_ONCE = 50;

    public function __construct(
        private readonly CallBooking $bookings,
        private readonly CallHeads $heads,
        private readonly CallPresence $presence,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly DeskCount $desk,
    ) {}

    /** Consult::waitsForAnswer() for a row that is read already. */
    public static function is(Consult $consult): bool
    {
        return $consult->ended_at !== null && $consult->service_outcome === null;
    }

    /** @return array{waiting: list<array<string, mixed>>, hasMore: bool} of OfficeWaitingPage */
    public function handle(User $viewer): array
    {
        $now = $this->clock->now();
        $ended = Consult::query()->waitsForAnswer()
            ->orderBy('ended_at')->orderBy('id')->limit(self::AT_ONCE + 1)->get();
        [$unjudged, $hasMoreUnjudged] = $this->unjudged();
        $heads = $this->heads->ofMany(array_values([...$ended->pluck('booking_id')->all(), ...array_keys($unjudged)]));
        $sessions = CallSession::query()->whereIn('consult_id', [...$ended->pluck('id')->all(), ...array_values($unjudged)])->orderBy('attempt_no')->get()->groupBy('consult_id');
        $late = $now->subHours($this->settings->int('calls.office_answer_hours'));
        $mayBooking = $viewer->can(BookingPermissions::READ_OFFICE);
        $mayCall = $viewer->can(CallPermissions::QUALITY);

        $rows = [];
        foreach ([...$ended->take(self::AT_ONCE)->mapWithKeys(static fn (Consult $one): array => [$one->booking_id => $one->id])->all(), ...$unjudged] as $bookingId => $consultId) {
            $head = $heads[$bookingId] ?? null;
            $consult = $ended->firstWhere('id', $consultId);
            $since = $consult->ended_at ?? $head['startsAt'] ?? null;
            if ($head === null || $since === null) {
                continue;
            }
            $own = $sessions->get($consultId);
            $last = $own?->last();
            $rows[] = [
                'id' => $consultId,
                'why' => $consult === null ? 'unjudged' : 'ended',
                'number' => $head['number'],
                'doctorName' => $head['doctorName'],
                'since' => $since->toIso8601ZuluString(),
                'isLate' => $since->lessThan($late),
                'togetherSeconds' => (int) $own?->sum('together_seconds'),
                'statement' => $last?->doctor_statement === null ? null : [
                    'isEnough' => $last->doctor_statement === 'enough', 'note' => $last->doctor_statement_note, 'at' => $last->doctor_statement_at?->toIso8601ZuluString(),
                ],
                'answerUrl' => $consult === null ? null : "/admin/consults/{$consultId}/enough",
                'bookingUrl' => $mayBooking ? "/admin/bookings/{$bookingId}" : null,
                'callUrl' => $mayCall ? "/admin/consults/{$consultId}/call" : null,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['since'], $a['id']] <=> [$b['since'], $b['id']]);

        return ['waiting' => $rows, 'hasMore' => $hasMoreUnjudged || $ended->count() > self::AT_ONCE];
    }

    /** The same consults as on the page, as one line of the desk. */
    public function line(string $url): ?DeskLine
    {
        $hours = $this->settings->int('calls.office_answer_hours');
        $ended = $this->desk->since(Consult::query()->waitsForAnswer(), 'ended_at', $url, $hours);
        [$unjudged, $hasMore] = $this->unjudged();
        $since = array_filter(array_column($this->heads->ofMany(array_keys($unjudged)), 'startsAt'));
        if ($since === []) {
            return $ended;
        }
        $late = $this->clock->now()->subHours($hours);

        return new DeskLine(($ended->count ?? 0) + count($since), $hasMore || $ended?->hasMore === true, min([...$since, ...($ended === null ? [] : [$ended->since])]), false,
            ($ended->late ?? 0) + count(array_filter($since, static fn (CarbonImmutable $one): bool => $one->lessThan($late))), $url);
    }

    /**
     * However old: its money waits until somebody has answered.
     *
     * @return array{array<string, string>, bool} consult id by booking id: the time is over and nobody can say who was there; and are there more
     */
    private function unjudged(): array
    {
        $now = $this->clock->now();
        $nobodyWaits = $now->subMinutes(DecideOverdue::GRACE_IS_OVER + $this->settings->int('noshow.doctor_busy_extra_minutes'));
        $over = $this->bookings->stillBeforeTheCall(CarbonImmutable::createFromTimestampUTC(0), $nobodyWaits, self::JUDGED_AT_ONCE + 1);
        $consults = Consult::query()->whereIn('booking_id', array_slice($over, 0, self::JUDGED_AT_ONCE))->where('status', ConsultStatus::Waiting->value)->pluck('id', 'booking_id')->all();

        return [
            array_filter($consults, fn (string $bookingId): bool => $this->presence->of($bookingId) === Presence::Unknown, ARRAY_FILTER_USE_KEY),
            count($over) > self::JUDGED_AT_ONCE,
        ];
    }
}
