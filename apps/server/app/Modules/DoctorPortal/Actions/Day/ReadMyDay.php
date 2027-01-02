<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Day;

use App\Core\Auth\Contracts\DoctorsDay;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Actions\Console\ListDoctorBookings;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\DoctorPortal\Actions\Chats\ReadInbox;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Prescriptions\Reads\UnsignedPrescriptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The one page a doctor opens in the morning (plan-WP-19 decision 1, FR-DPT-01): who comes today in order, whose prescription is not
 * finished, whether they are on duty. Each block is asked of the module it belongs to and has an end; behind it stands "show all".
 *
 * It is asked every ten seconds, so it writes nothing: names and times are what the list of the day shows too. What a patient wrote
 * is on the page behind, and that one is written into the access log.
 */
final readonly class ReadMyDay implements DoctorsDay
{
    /** Rows of one block: a technical end, no business value. */
    private const int MOST = 50;

    public function __construct(
        private ListDoctorBookings $bookings,
        private UnsignedPrescriptions $unsigned,
        private DutyPost $post,
        private ReadInbox $chats,
        private Clock $clock,
    ) {}

    public function for(User $user): ?array
    {
        if (Gate::forUser($user)->denies(WorkPermissions::QUEUE)) {
            return null;
        }
        $rowId = DoctorRows::ownIds($user)->value('id');
        if (! is_string($rowId)) {
            return null;
        }
        $now = $this->clock->now();
        $day = ['serverNow' => $now->toIso8601ZuluString(), 'day' => DhakaTime::date($now), 'doctorId' => $rowId];
        // A doctor who is not approved, or no longer, sees nobody.
        if (ApprovedDoctor::idOf($user) !== $rowId) {
            return [...$day, 'isApproved' => false, 'today' => ['rows' => [], 'hasMore' => false], 'unsigned' => ['rows' => [], 'hasMore' => false], 'duty' => null, 'chats' => 0];
        }
        $seat = $this->post->of($rowId);

        return [
            ...$day,
            'isApproved' => true,
            'today' => $this->today($user, $day['day']),
            'unsigned' => $this->unsigned($rowId),
            'duty' => $seat === null ? null : ['endsAt' => $seat['endsAt']->toIso8601ZuluString(), 'switch' => $seat['availability']->value, 'url' => '/console/duty'],
            // Behind the line stands the inbox, which asks for this right: a supervisor without it has no way there.
            'chats' => Gate::forUser($user)->allows(WorkPermissions::CHAT_ANSWER) ? $this->chats->count($rowId, $seat !== null) : 0,
        ];
    }

    /** @return array{rows: list<array<string, mixed>>, hasMore: bool} */
    private function today(User $user, string $day): array
    {
        $found = $this->bookings->ofDay($user, $day, self::MOST);
        $consults = DB::table('consults')->whereIn('booking_id', array_keys($found['rows']))->get(['id', 'booking_id', 'status'])->keyBy('booking_id');
        $rows = [];
        foreach ($found['rows'] as $bookingId => $row) {
            $consult = $consults[$bookingId] ?? null;
            $rows[] = [
                ...$row,
                'consultStatus' => $consult?->status,
                'workUrl' => $consult === null || $consult->status === 'pending_payment' ? null : "/console/consults/{$consult->id}/work",
            ];
        }

        return ['rows' => $rows, 'hasMore' => $found['hasMore']];
    }

    /** @return array{rows: list<array<string, mixed>>, hasMore: bool} the oldest first */
    private function unsigned(string $doctorId): array
    {
        $consults = $this->unsigned->for($doctorId)->limit(self::MOST + 1)->get(['id', 'person_id', 'ended_at'])->all();
        $shown = array_slice($consults, 0, self::MOST);
        $names = DB::table('persons')->whereIn('id', array_column($shown, 'person_id'))->pluck('display_name', 'id');

        return [
            'rows' => array_map(fn (object $consult): array => [
                'patientName' => $names[$consult->person_id] ?? null,
                'endedAt' => CarbonImmutable::parse($consult->ended_at)->utc()->toIso8601ZuluString(),
                'workUrl' => "/console/consults/{$consult->id}/work",
            ], $shown),
            'hasMore' => count($consults) > self::MOST,
        ];
    }
}
