<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Actions\Intake\ReadFormWithReason;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\DutySeats;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The board of the shift that runs (DC-19, plan-WP-19 decision 20). Everybody on it sees the counts and whether an offer waits for them
 * (RL-07); who waits, who works and with whom is for its supervisor alone (RL-08), by the reader of the line, which writes it down.
 */
final class ShowBoard
{
    public function __construct(
        private readonly DutyPost $post,
        private readonly DutySeats $seats,
        private readonly ShowLine $line,
        private readonly BookedWith $with,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array<string, mixed> DutyBoardPage
     *
     * @throws AuthorizationException no doctor of a shift
     * @throws NotFoundHttpException no approved doctor
     */
    public function handle(User $user, Request $request): array
    {
        Gate::forUser($user)->authorize(BookingPermissions::QUEUE_READ_OWN);
        $doctorId = ApprovedDoctor::idOf($user) ?? throw new NotFoundHttpException;
        $seat = $this->post->of($doctorId);
        $leads = $seat !== null && $seat['isSupervisor'] && Gate::forUser($user)->allows(BookingPermissions::QUEUE_ASSIGN);
        $counts = $seat === null ? [] : QueueEntry::query()->toBase()->whereIn('status', [...QueueStatus::IN_LINE, QueueStatus::Assigned->value])
            ->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status')->all();
        $line = $leads ? $this->line->handle($user, $request) : null;

        return [
            'shift' => $seat === null ? null : ['id' => $seat['shiftId'], 'endsAt' => $seat['endsAt']->toIso8601ZuluString()],
            'serverNow' => $this->clock->now()->toIso8601ZuluString(),
            'counts' => [
                'waiting' => (int) ($counts[QueueStatus::Waiting->value] ?? 0),
                'offered' => (int) ($counts[QueueStatus::Offered->value] ?? 0),
                'assigned' => (int) ($counts[QueueStatus::Assigned->value] ?? 0),
                'doctors' => $seat === null ? 0 : count($this->seats->present(ShiftKind::InstantGp)),
            ],
            'hasOffer' => $seat !== null && QueueEntry::query()->where('status', QueueStatus::Offered->value)->where('offered_doctor_id', $doctorId)
                ->where('offer_expires_at', '>', $this->clock->now())->exists(),
            'isSupervisor' => $leads,
            'members' => $leads ? $this->members($seat['shiftId']) : [],
            'rows' => $line['rows'] ?? [],
            'hasMore' => ($line['nextUrl'] ?? null) !== null,
            'reasonMin' => ReadFormWithReason::REASON_MIN,
            'reasonMax' => ReadFormWithReason::REASON_MAX,
            'deskUrl' => '/console/duty',
            'lineUrl' => $leads ? '/console/duty/queue' : null,
        ];
    }

    /** @return list<array<string, mixed>> BoardMember, by name */
    private function members(string $shiftId): array
    {
        $rows = DB::table('duty_shift_members')->where('duty_shift_id', $shiftId)->whereNull('checked_out_at')->where('role', 'duty_doctor')
            ->orderBy('id')->pluck('availability', 'doctor_id')->all();
        $names = $this->with->doctors(array_map(strval(...), array_keys($rows)));
        $members = [];
        foreach ($rows as $doctorId => $availability) {
            $name = $names[$doctorId] ?? null;
            $members[] = ['id' => (string) $doctorId, 'name' => $name === null ? '' : trim($name['title'].' '.$name['name']), 'status' => (string) $availability];
        }
        usort($members, static fn (array $one, array $other): int => [$one['name'], $one['id']] <=> [$other['name'], $other['id']]);

        return $members;
    }
}
