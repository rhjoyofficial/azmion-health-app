<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Services\Models\ServiceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * How long a partner has to answer an order (plan-WP-22 decision 14), counted from the moment it was sent: after `services.answer_hours` it
 * is reminded, after `services.answer_max_hours` the order ends and all of the money goes back.
 */
final class AnswerTime
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** Null: it is not the partner whose answer is missing. */
    public function endsAt(ServiceOrder $order): ?CarbonImmutable
    {
        return self::isPartnersTurn($order) ? $order->sent_at?->addHours($this->settings->int('services.answer_max_hours')) : null;
    }

    public function isOver(ServiceOrder $order): bool
    {
        return $this->endsAt($order)?->lessThanOrEqualTo($this->clock->now()) === true;
    }

    public function isLate(ServiceOrder $order): bool
    {
        return self::isPartnersTurn($order) && $order->sent_at?->addHours($this->settings->int('services.answer_hours'))->lessThanOrEqualTo($this->clock->now()) === true;
    }

    /** @return Builder<ServiceOrder> longer without an answer than an order may be */
    public function over(): Builder
    {
        return self::waiting()->where('sent_at', '<=', $this->clock->now()->subHours($this->settings->int('services.answer_max_hours')));
    }

    /** @return Builder<ServiceOrder> long enough without an answer for a reminder; those that are over are among them */
    public function late(): Builder
    {
        return self::waiting()->where('sent_at', '<=', $this->clock->now()->subHours($this->settings->int('services.answer_hours')));
    }

    /** @return Builder<ServiceOrder> the same orders as isPartnersTurn() */
    public static function waiting(): Builder
    {
        return ServiceOrder::query()->where('status', 'requested')->whereNotNull('sent_at')
            ->where(static fn (Builder $turn) => $turn->where('kind', '<>', OrderAccess::MEDICINE)->orWhereNull('priced_at'));
    }

    /** A pharmacy that has named its price waits for the patient. */
    private static function isPartnersTurn(ServiceOrder $order): bool
    {
        return $order->status === 'requested' && $order->sent_at !== null && ($order->kind !== OrderAccess::MEDICINE || $order->priced_at === null);
    }
}
