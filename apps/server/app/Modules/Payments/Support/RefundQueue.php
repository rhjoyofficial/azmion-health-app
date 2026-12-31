<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Refund;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which refund waits for what (plan-WP-13 decisions 23 to 25). An approved refund is one of three things:
 *
 * - new: it leaves by itself `refunds.send_after_minutes` after it was decided. Until then the patient may take the wallet instead;
 * - a next try of ours: it follows a failed one and carries the day it leaves (`next_check_at`);
 * - parked: it follows a failed one and carries no day. Our tries are over, so a person sends it, or puts it into the wallet.
 *
 * A next try and a parked one can be held up: the bank does not say no about an earlier number (AskBeforeItLeaves). `checks` counts how often
 * that was so. After `payments.held_hours` two people may look into the panel and let it go.
 *
 * One that is sent (`initiated`) carries the moment of the next question to the bank.
 */
final readonly class RefundQueue
{
    /** In `rule_snapshot`: our numbers that a held up refund waits for. */
    public const string WAITS_FOR = 'waits_for';

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    public static function isParked(Refund $refund): bool
    {
        return $refund->status === RefundStatus::Approved->value && $refund->retry_of_id !== null && $refund->next_check_at === null;
    }

    public static function isHeldUp(Refund $refund): bool
    {
        return $refund->status === RefundStatus::Approved->value && $refund->retry_of_id !== null && $refund->checks > 0;
    }

    /** Held up, and the last try came to nothing long enough ago that people may look into the panel. */
    public function mayBeLetGo(Refund $refund): bool
    {
        return self::isHeldUp($refund) && $refund->created_at->addHours($this->settings->int('payments.held_hours'))->lessThanOrEqualTo($this->clock->now());
    }

    /** When it leaves by itself. Null: it never does, or it has left. */
    public function leavesAt(Refund $refund): ?CarbonImmutable
    {
        if ($refund->status !== RefundStatus::Approved->value || $refund->to_send_taka === 0 || self::isParked($refund)) {
            return null;
        }

        // Nothing writes an approved row but the decision itself, so its last change is that moment.
        return $refund->next_check_at ?? $refund->updated_at->addMinutes($this->settings->int('refunds.send_after_minutes'));
    }

    public function mayLeaveNow(Refund $refund): bool
    {
        $at = $this->leavesAt($refund);

        return $at !== null && $at->lessThanOrEqualTo($this->clock->now());
    }

    /** @return list<string> refunds that nobody has sent yet although their time has come */
    public function toSend(int $limit, ?string $after = null): array
    {
        $now = $this->clock->now();

        return $this->page(Refund::query()->where('status', RefundStatus::Approved->value)->where('to_send_taka', '>', 0)->where(fn (Builder $query) => $query
            ->where('next_check_at', '<=', $now)
            ->orWhere(fn (Builder $new) => $new->whereNull('next_check_at')->whereNull('retry_of_id')
                ->where('updated_at', '<=', $now->subMinutes($this->settings->int('refunds.send_after_minutes'))))), $limit, $after);
    }

    /** @return list<string> refunds on their way that the bank has to be asked about now */
    public function toAsk(int $limit, ?string $after = null): array
    {
        return $this->page(Refund::query()->where('status', RefundStatus::Initiated->value)->where('next_check_at', '<=', $this->clock->now()), $limit, $after);
    }

    /**
     * Refunds that a person of finance has to look at: parked, held up, or on their way and nobody knows how they end.
     *
     * @return Builder<Refund>
     */
    public function stuck(): Builder
    {
        return Refund::query()->where(static fn (Builder $query) => $query
            ->where(static fn (Builder $parked) => $parked->where('status', RefundStatus::Approved->value)->whereNotNull('retry_of_id')
                ->where(static fn (Builder $why) => $why->whereNull('next_check_at')->orWhere('checks', '>', 0)))
            ->orWhere(static fn (Builder $open) => $open->where('status', RefundStatus::Initiated->value)
                ->whereIn('id', MoneyDifference::query()->select('refund_id')->where('status', 'open')->where('kind', DifferenceKind::RefundUnknown->value))));
    }

    /**
     * @param  Builder<Refund>  $query
     * @return list<string>
     */
    private function page(Builder $query, int $limit, ?string $after): array
    {
        return array_values($query->when($after !== null, static fn (Builder $rest) => $rest->where('id', '>', $after))->orderBy('id')->limit($limit)->pluck('id')->all());
    }
}
