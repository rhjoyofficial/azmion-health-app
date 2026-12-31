<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditContext;
use App\Core\Http\InvalidListQuery;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Booking\Support\LineReads;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Booking\Support\WholeLine;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\DutySeats;
use App\Modules\Foundation\Support\EmergencyWindows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The whole line for a supervisor of a shift that runs; everybody else gets a 404. It names the patients (spec/05, RL-08) and never
 * says why one of them stands first. Whoever is named is written into the access log HERE, so no page can forget it.
 *
 * Who may be offered to whom is asked once for the page: a doctor on the side of a patient is still on the list and is refused with
 * `not_their_doctor` when chosen, or each row would cost questions of its own.
 */
final class ShowLine
{
    public function __construct(
        private readonly DutyPost $post,
        private readonly DutySeats $seats,
        private readonly BookedWith $with,
        private readonly AuditContext $context,
        private readonly LineReads $reads,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array<string, mixed> DutyLinePage
     *
     * @throws AuthorizationException the login may not assign
     * @throws NotFoundHttpException the login supervises no shift that runs
     * @throws InvalidListQuery the address names no page of the line
     */
    public function handle(User $user, Request $request): array
    {
        $this->post->supervising($user);
        $cursor = $request->query('cursor');
        $found = array_values(WholeLine::query(is_string($cursor) ? $cursor : null)->get()->all());
        $entries = array_slice($found, 0, WholeLine::ROWS);
        $last = count($found) > WholeLine::ROWS ? end($entries) : false;
        $present = $this->seats->present(ShiftKind::InstantGp);

        return [
            'rows' => $this->rows($user, $entries, $present),
            'nextUrl' => $last === false ? null : '/console/duty/queue?cursor='.WholeLine::after($last),
            'doctors' => count($present),
            'deskUrl' => '/console/duty',
        ];
    }

    /**
     * @param  list<QueueEntry>  $entries
     * @param  list<string>  $present
     * @return list<array<string, mixed>> LineRow
     */
    private function rows(User $user, array $entries, array $present): array
    {
        if ($entries === []) {
            return [];
        }
        $bookings = Booking::query()->whereIn('id', array_column($entries, 'booking_id'))->get()->keyBy('id');
        $names = DB::table('persons')->whereIn('id', $bookings->pluck('person_id')->unique()->values()->all())->pluck('display_name', 'id');
        $free = array_keys($this->post->free());
        $ofRows = array_map(fn (QueueEntry $entry): ?string => $entry->assigned_doctor_id ?? $entry->offered_doctor_id, $entries);
        $doctors = array_map(fn (array $line): string => trim($line['title'].' '.$line['name']), $this->with->doctors(array_values(array_unique(array_filter([...$free, ...$ofRows])))));
        $offerTo = array_map(fn (string $id): array => ['id' => $id, 'name' => $doctors[$id] ?? ''], $free);

        $rows = $shown = [];
        foreach ($entries as $at => $entry) {
            $booking = $bookings[$entry->booking_id];
            $shown[$booking->id] = $booking->person_id;
            $waits = $entry->status === QueueStatus::Waiting->value;
            $hasDoctor = $entry->status === QueueStatus::Assigned->value;
            // Once the call runs, it is ended there.
            $canTakeBack = $hasDoctor && $booking->status === BookingStatus::Assigned->value;
            $here = "/console/duty/queue/{$entry->id}";
            $rows[] = [
                'entryId' => $entry->id,
                'name' => $names[$booking->person_id] ?? null,
                'mode' => $booking->mode,
                'state' => $entry->status,
                'isFirst' => $entry->priority > 0,
                'enteredAt' => $entry->entered_at->toIso8601ZuluString(),
                'waitUntil' => $hasDoctor ? null : $entry->max_wait_until->toIso8601ZuluString(),
                'doctorName' => $ofRows[$at] === null ? null : ($doctors[$ofRows[$at]] ?? null),
                'assignedAt' => $entry->assigned_at?->toIso8601ZuluString(),
                'needsPerson' => $this->needsPerson($entry, $booking, $present),
                'offerTo' => $waits ? $offerTo : [],
                'offerUrl' => $waits ? "{$here}/offer" : null,
                'backUrl' => $canTakeBack ? "{$here}/back" : null,
                'notTakenPlaceUrl' => $canTakeBack ? "{$here}/not-taken-place" : null,
                'formUrl' => $user->can(BookingPermissions::INTAKE_READ) ? "/console/duty/bookings/{$booking->id}/form" : null,
                'emergencyUrl' => EmergencyWindows::askUrl($user, 'queue_entry', $entry->id),
            ];
        }
        $this->context->setActorRole('SUP');
        $this->reads->log($user, $shown, AccessBasis::StaffPermission);

        return $rows;
    }

    /**
     * Nobody is there or everybody who is there said no; or a doctor said yes and the minutes until the call are over.
     *
     * @param  list<string>  $present
     */
    private function needsPerson(QueueEntry $entry, Booking $booking, array $present): bool
    {
        return match ($entry->status) {
            QueueStatus::Waiting->value => $entry->attention_at !== null || array_diff($present, $entry->declined_doctor_ids) === [],
            QueueStatus::Assigned->value => $booking->status === BookingStatus::Assigned->value && $entry->assigned_at !== null
                && $entry->assigned_at->addMinutes(RuleSnapshot::of($booking)->doctorGraceMinutes)->lessThanOrEqualTo($this->clock->now()),
            default => false,
        };
    }
}
