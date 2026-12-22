<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What became of the earlier support number moves of an account (plan-WP-08 decision 37, review RW8D2 M-1). A thief who was
 * stopped files again at once; staff must see that this request is not the first, and after an objection of the last 30 days
 * the approval is an admin's. Never a ban: the holder of a stolen old SIM objects too.
 */
final class MoveHistory
{
    /** Days of earlier requests the staff pages count. */
    public const int SHOWN_DAYS = 90;

    /** Days after an objection in which only an admin may approve another request. */
    public const int ADMIN_DAYS = 30;

    public function __construct(private readonly Clock $clock) {}

    /** @return array{objected: int, refused: int, lastObjectedAt: string|null} EarlierMoves of types/admin-pages.d.ts */
    public function of(PhoneChangeRequest $move): array
    {
        return $this->ofAll([$move])[$move->id];
    }

    /**
     * One query for a page of requests.
     *
     * @param  list<PhoneChangeRequest>  $moves
     * @return array<string, array{objected: int, refused: int, lastObjectedAt: string|null}> by the id of the request
     */
    public function ofAll(array $moves): array
    {
        $since = $this->daysAgo(self::SHOWN_DAYS);
        $rows = DB::table('phone_change_requests')->where('method', 'support_check')
            ->whereIn('user_id', array_values(array_unique(array_map(fn (PhoneChangeRequest $move): string => $move->user_id, $moves))))
            ->where(fn ($closed) => $closed->where('objected_at', '>', $since)->orWhere('refused_at', '>', $since))
            ->get(['id', 'user_id', 'objected_at', 'refused_at']);

        $earlier = [];
        foreach ($moves as $move) {
            $own = $rows->where('user_id', $move->user_id)->where('id', '<>', $move->id);
            $last = $own->max('objected_at');
            $earlier[$move->id] = [
                'objected' => $own->whereNotNull('objected_at')->count(),
                'refused' => $own->whereNotNull('refused_at')->count(),
                'lastObjectedAt' => is_string($last) ? DhakaTime::toDhaka(CarbonImmutable::parse($last))->toIso8601String() : null,
            ];
        }

        return $earlier;
    }

    /** Only an admin may approve this request: the owner stopped another one, or a second number claims the account (M-4). */
    public function needsAdmin(PhoneChangeRequest $move): bool
    {
        return $move->other_claims > 0 || DB::table('phone_change_requests')->where('method', 'support_check')->where('user_id', $move->user_id)->where('id', '<>', $move->id)
            ->where('objected_at', '>', $this->daysAgo(self::ADMIN_DAYS))->exists();
    }

    private function daysAgo(int $days): string
    {
        return $this->clock->now()->subDays($days)->format('Y-m-d H:i:s.uP');
    }
}
