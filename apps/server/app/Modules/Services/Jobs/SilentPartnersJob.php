<?php

declare(strict_types=1);

namespace App\Modules\Services\Jobs;

use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Support\AnswerTime;
use App\Modules\Services\Support\EndOrder;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\OrderNotices;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every five minutes (plan-WP-22 decision 14): an order that its partner has not answered in time ends, with all of the money back, and
 * before that the partner is reminded once. Each has a transaction of its own and is read again in it, so a late yes that came first wins.
 */
final class SilentPartnersJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 500;

    private const string REMINDED = 'partner_reminded';

    public int $timeout = 55;

    public function handle(AnswerTime $answer, OrderMoves $moves, EndOrder $end, OrderNotices $notices): void
    {
        $this->each($answer->over(), $moves, static function (ServiceOrder $order) use ($answer, $end): void {
            if ($answer->isOver($order)) {
                $end->handle($order, 'cancelled', 'partner_silent', 'partner_silent');
            }
        });

        $this->each($answer->late()->whereNotExists(self::reminders()), $moves, function (ServiceOrder $order) use ($answer, $moves, $notices): void {
            if ($answer->isLate($order) && ! $answer->isOver($order) && ! ServiceOrderEvent::query()->where('order_id', $order->id)->where('note', self::REMINDED)->exists()) {
                $moves->change($order, self::REMINDED, [], self::REMINDED);
                $notices->partner($order, OrderNotices::WAITING, $answer->endsAt($order));
            }
        });
    }

    /** @return Builder<ServiceOrderEvent> */
    private static function reminders(): Builder
    {
        return ServiceOrderEvent::query()->whereColumn('order_id', 'service_orders.id')->where('note', self::REMINDED);
    }

    /**
     * @param  Builder<ServiceOrder>  $due
     * @param  Closure(ServiceOrder): void  $do
     */
    private function each(Builder $due, OrderMoves $moves, Closure $do): void
    {
        foreach ($due->orderBy('sent_at')->orderBy('id')->limit(self::AT_ONCE)->pluck('id') as $id) {
            try {
                DB::transaction(static function () use ($id, $moves, $do): void {
                    $order = $moves->hold((string) $id);
                    $order === null || $do($order);
                }, 3);
            } catch (Throwable $e) {
                // One that fails does not keep the others.
                report($e);
            }
        }
    }
}
