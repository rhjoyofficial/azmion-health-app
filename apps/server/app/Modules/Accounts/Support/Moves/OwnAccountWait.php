<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Moves;

use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The days between the start of an own-account move and its accept, when the child has another manager who could object
 * (plan-WP-08 decision 38; lead, 23 Dec 2026: `accounts.own_account_wait_days`). One manager alone could otherwise hand the
 * record to a phone of their own before anybody else has read the notice.
 *
 * Each of the others gets the full wait from the moment they were told, so the in-app notice itself is the proof of when
 * that was: whoever came in after the start has none yet, is told now, and the days begin for them. A manager who is
 * locked or switched off counts, for they may come back and object; one who left or lost the right does not.
 */
final class OwnAccountWait
{
    public const string NOTICE = 'accounts.own_account_move_started';

    public function __construct(
        private readonly Notifier $notifier,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** How many days a move started by this account now would wait. */
    public function daysFor(string $groupId, string $starterId): int
    {
        return $this->objectors($groupId, $starterId) === [] ? 0 : $this->days();
    }

    /** From when the move can be accepted, by the rows of this moment; null: it could be now. It writes nothing. */
    public function acceptFrom(AccountInvitation $move): ?CarbonImmutable
    {
        return $this->future($this->day($move, $this->objectors((string) $move->family_group_id, $move->invited_by)));
    }

    /**
     * The same, and whoever was not told yet is told in this transaction, with the day. When that moves the day, the days to
     * accept count from it (never fewer than there were). Call it under the lock of the family.
     */
    public function settle(AccountInvitation $move): ?CarbonImmutable
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the wait of a move is settled in the transaction that holds the family');
        }
        $others = $this->objectors((string) $move->family_group_id, $move->invited_by);
        $day = $this->day($move, $others);
        if ($day === null) {
            return null;
        }
        $told = $this->told($move, $others);
        $untold = array_filter($others, fn (User $user): bool => ! isset($told[$user->id]));
        if ($untold !== []) {
            $child = Person::query()->findOrFail($move->person_id);
            $values = [
                'starter' => (string) Person::query()->where('user_id', $move->invited_by)->value('display_name'),
                'name' => $child->display_name, 'last3' => $move->phone_last3, 'date' => DateFormat::date($day),
            ];
            foreach ($untold as $user) {
                // Not AccountNotices: the notice is what the wait is counted from, so it must be there or not with this transaction.
                $this->notifier->notify($user, self::NOTICE, $values, personId: $child->id, channels: [NotifyChannel::InApp]);
            }
        }
        $until = $day->addDays($this->settings->int('accounts.invite_valid_days'));
        if ($until->greaterThan($move->expires_at)) {
            $move->forceFill(['expires_at' => $until, 'updated_at' => $this->clock->now()])->save();
        }

        return $this->future($day);
    }

    /** Somebody became a manager of this family: every move that waits in it is settled again, so their days begin now. */
    public function settleIn(string $groupId): void
    {
        AccountInvitation::query()->where('kind', 'own_account')->where('family_group_id', $groupId)->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now())->orderBy('id')->lockForUpdate()->get()->each($this->settle(...));
    }

    /**
     * Until when this manager may still object to a move of a child of this family, by the last of the moves that wait; null:
     * no more, or there is none. Until then nobody else takes them out of the family (RemoveFamilyAdult; lead, 23 Dec 2026).
     * Their own move gives them nothing to object to. Ask it under the lock of the family.
     */
    public function objectionOf(string $groupId, User $manager): ?CarbonImmutable
    {
        $days = AccountInvitation::query()->where('kind', 'own_account')->where('family_group_id', $groupId)->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now())->where('invited_by', '<>', $manager->id)->orderBy('id')->get()
            ->map(fn (AccountInvitation $move): ?CarbonImmutable => $this->future($this->day($move, [$manager])))->filter();

        return $days->max();
    }

    /** @param  list<User>  $others */
    private function day(AccountInvitation $move, array $others): ?CarbonImmutable
    {
        if ($others === []) {
            return null;
        }
        $told = $this->told($move, $others);
        $last = collect($others)->map(fn (User $user): CarbonImmutable => $told[$user->id] ?? $this->clock->now())->max();

        return $last?->addDays($this->days());
    }

    /**
     * When each of them was told of this move, by the first notice.
     *
     * @param  list<User>  $others
     * @return array<string, CarbonImmutable> user id => moment
     */
    private function told(AccountInvitation $move, array $others): array
    {
        return DB::table('notifications')->where('template_key', self::NOTICE)->where('person_id', $move->person_id)
            ->whereIn('user_id', array_map(fn (User $user): string => $user->id, $others))->where('created_at', '>=', $move->created_at->format('Y-m-d H:i:s.uP'))
            ->groupBy('user_id')->selectRaw('user_id, min(created_at) AS told_at')->pluck('told_at', 'user_id')
            ->map(fn (mixed $at): CarbonImmutable => CarbonImmutable::parse((string) $at)->utc())->all();
    }

    /** @return list<User> the other managers of the family, whatever their login is now, except an erased one */
    private function objectors(string $groupId, string $starterId): array
    {
        return array_values(User::query()->whereKeyNot($starterId)->where('status', '<>', 'erased')
            ->whereIn('id', Person::query()->select('user_id')->whereNotNull('user_id')->whereIn('id', FamilyMember::query()->select('person_id')
                ->where('family_group_id', $groupId)->whereNull('left_at')->whereIn('member_role', ['holder', 'adult'])->where('can_manage_dependants', true)))
            ->orderBy('id')->get()->all());
    }

    private function days(): int
    {
        return $this->settings->int('accounts.own_account_wait_days');
    }

    private function future(?CarbonImmutable $day): ?CarbonImmutable
    {
        return $day !== null && $day->greaterThan($this->clock->now()) ? $day : null;
    }
}
