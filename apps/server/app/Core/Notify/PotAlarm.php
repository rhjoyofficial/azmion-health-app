<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Tells the staff who may read the message log that a pot of the day runs out (plan-WP-15 decision 6): at 80 percent and when it is
 * used up, once a day each. Run by the job of every minute, so no message waits for it and no lock is held.
 */
final class PotAlarm
{
    public const string READERS = 'support.message_log.read';

    private const string NEARLY_FULL = 'staff.sms_pot_nearly_full';

    private const string FULL = 'staff.sms_pot_full';

    public function __construct(
        private readonly Pots $pots,
        private readonly Notifier $notifier,
        private readonly Clock $clock,
    ) {}

    public function run(): void
    {
        $day = DhakaTime::date($this->clock->now());
        foreach ($this->pots->today() as $pot => $count) {
            $key = match (true) {
                $count['refused'] > 0 || $count['parts'] >= $count['ceiling'] => self::FULL,
                $count['parts'] * 100 >= $count['ceiling'] * Pots::NEARLY_FULL_PERCENT => self::NEARLY_FULL,
                default => null,
            };
            // Not used today: a ceiling of 0 is a pot that somebody has closed on purpose.
            if ($key !== null && $count['parts'] + $count['refused'] > 0) {
                $this->tell($key, $pot, $day);
            }
        }
    }

    private function tell(string $key, string $pot, string $day): void
    {
        $isTold = false;
        foreach ($this->readers() as $user) {
            $isTold = $this->notifier->notify($user, $key, ['pot' => $pot], once: "{$key}:{$pot}:{$day}:{$user->id}") !== null || $isTold;
        }
        if ($isTold) {
            DB::table('sms_day_pots')->where('day', $day)->where('pot', $pot)->update(['told_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
        }
    }

    /** @return list<User> active staff who hold the permission now */
    private function readers(): array
    {
        $ids = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', self::READERS))
            ->orderBy('u.id')->pluck('u.id')->all();

        return array_values(User::query()->whereIn('id', $ids)->orderBy('id')->get()->all());
    }
}
