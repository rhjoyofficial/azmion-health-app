<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Contracts\KeptMoney;
use App\Modules\Perks\Models\InviteCode;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\PerkCredit;
use App\Modules\Perks\Support\TokenPurse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The rewards of one inviter for one month (plan-WP-14 decision 7): every friend who had a paid consult that was final before this month
 * began, and whose money is still here today. Once a month and not on the day itself, because a reward some days after a consult would tell the
 * inviter when the friend saw a doctor.
 *
 * Lock order: the baskets by id (9), the code (13c), all invites of the same phones by id (13d), the token book (15). The code is written
 * before the rewards are counted, it is the row that two friends of one inviter share; two friends on one phone may have two inviters.
 */
final readonly class PayInvites
{
    /** Friends in one transaction. */
    public const int AT_ONCE = 200;

    public function __construct(
        private BookingDebts $bookings,
        private EarningHolds $holds,
        private TokenPurse $purse,
        private SettingsService $settings,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /** What one friend brings to both people together. Nothing: invites are not paid, and the friends wait. */
    public function reward(): int
    {
        return $this->settings->int('invite.reward_tokens') + $this->settings->int('invite.reward_tokens_new_user');
    }

    /** @return bool there are more friends to ask */
    public function handle(string $codeId, CarbonImmutable $month): bool
    {
        return DB::transaction(function () use ($codeId, $month): bool {
            $friends = InviteRedemption::query()->where('invite_code_id', $codeId)->whereNull('qualified_at')->whereNull('passed_over_at')
                ->whereRaw('(asked_month IS NULL OR asked_month < ?)', [$month->toDateString()])->orderBy('created_at')->orderBy('id')->limit(self::AT_ONCE)->get();
            $baskets = $this->stillPaid(array_values($friends->pluck('invitee_user_id')->all()), $month);
            DB::update('UPDATE invite_codes SET updated_at = updated_at WHERE id = ?', [$codeId]);
            $this->lockPhones(array_values($friends->whereIn('invitee_user_id', array_keys($baskets))->pluck('id')->all()));
            $inviter = InviteCode::query()->findOrFail($codeId)->user_id;
            foreach ($friends as $friend) {
                // Asked once a month: a complaint that closes on the 3rd does not pay on the 4th, that would tell its day.
                if ($friend->refresh()->asked_month?->toDateString() === $month->toDateString()) {
                    continue; // Another run was quicker.
                }
                $friend->forceFill(['asked_month' => $month->toDateString()]);
                $basketId = $baskets[$friend->invitee_user_id] ?? null;
                if ($basketId !== null) {
                    $this->mayBePaid($friend) ? $this->pay($friend, (string) $inviter, $basketId) : $this->passOver($friend);
                }
                $friend->save();
            }

            return $friends->count() === self::AT_ONCE;
        }, 3);
    }

    /**
     * @param  list<string>  $friendIds
     * @return array<string, string> friend => the oldest basket that counts today
     */
    private function stillPaid(array $friendIds, CarbonImmutable $month): array
    {
        $least = $this->settings->int('tokens.per_taka');
        $reward = $this->reward();
        // The month is a midnight in Dhaka, and a moment is sent to the database without its zone: it must be UTC.
        $credits = PerkCredit::query()->whereIn('user_id', $friendIds)->where('state', 'counted')->where('base_taka', '>', 0)->where('counted_at', '<', $month->utc())
            ->whereRaw('base_taka * ? >= ?', [$least, $reward])->orderBy('consult_ended_at')->orderBy('id')->get(['checkout_id', 'user_id']);
        $isEnough = fn (?KeptMoney $money): bool => $money !== null && $money->taka > 0 && $money->taka * $least >= $reward && ! $this->isHeld((string) $money->bookingId);
        $found = [];
        foreach ($credits->groupBy('user_id') as $friendId => $rows) {
            $money = KeptMoney::of(array_values($rows->pluck('checkout_id')->all()));
            $basket = $rows->first(static fn (PerkCredit $row): bool => $isEnough($money[$row->checkout_id] ?? null));
            if ($basket !== null) {
                $found[(string) $friendId] = $basket->checkout_id;
            }
        }
        // Weeks may lie between the counting and this day, and a refund may be decided at this moment.
        $now = KeptMoney::lock(array_values($found));

        return array_filter($found, static fn (string $basketId): bool => $isEnough($now[$basketId] ?? null));
    }

    private function isHeld(string $bookingId): bool
    {
        return $this->holds->of($bookingId) || $this->bookings->isAnyWaiting([$bookingId]);
    }

    /** @param list<string> $inviteIds */
    private function lockPhones(array $inviteIds): void
    {
        $same = InviteRedemption::query()->whereIn('device_fingerprint_hash', InviteRedemption::query()->select('device_fingerprint_hash')->whereKey($inviteIds)->whereNotNull('device_fingerprint_hash'))
            ->orderBy('id')->lockForUpdate()->pluck('id');
        foreach ($same as $id) {
            DB::update('UPDATE invite_redemptions SET updated_at = updated_at WHERE id = ?', [$id]);
        }
    }

    private function mayBePaid(InviteRedemption $friend): bool
    {
        $now = $this->clock->now();
        $paid = static fn (int $days) => InviteRedemption::query()->where('qualified_at', '>', $now->subDays($days));

        return $paid($this->settings->int('invite.reward_window_days'))->where('invite_code_id', $friend->invite_code_id)->count() < $this->settings->int('invite.max_rewards')
            && ! $paid($this->settings->int('fraud.rewards_per_device_days'))->whereIn('device_fingerprint_hash', InviteRedemption::query()->select('device_fingerprint_hash')->whereKey($friend->id))->exists();
    }

    private function pay(InviteRedemption $friend, string $inviter, string $basketId): void
    {
        $friend->forceFill(['qualified_at' => $this->clock->now(), 'qualified_checkout_id' => $basketId])->save();
        $friend->forceFill(['reward_entry_id' => $this->purse->reward($friend->id, [
            $inviter => $this->settings->int('invite.reward_tokens'), $friend->invitee_user_id => $this->settings->int('invite.reward_tokens_new_user'),
        ])]);
        $this->audit->audit('invite.paid', $friend, [], ['invite_code_id' => $friend->invite_code_id, 'reward_entry_id' => $friend->reward_entry_id]);
    }

    /** Too many in this time, or a second one on one phone. Not a mark of fraud: families share a phone. */
    private function passOver(InviteRedemption $friend): void
    {
        $friend->forceFill(['passed_over_at' => $this->clock->now()]);
        $this->audit->audit('invite.passed_over', $friend, [], ['invite_code_id' => $friend->invite_code_id]);
    }
}
