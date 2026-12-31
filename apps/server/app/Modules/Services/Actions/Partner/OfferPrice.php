<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Partner;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\OfferLine;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\OrderNotices;
use App\Modules\Services\Support\ServiceProblem;

/**
 * The answer of a pharmacy (plan-WP-22 decisions 3 and 4): for each medicine of the order "have it" with a price or "do not have it", once and
 * for all lines together. No other brand, and never more than the paper says. The offer is its yes: the payment makes the order accepted.
 */
final class OfferPrice
{
    /** For one line, in taka. */
    public const int MOST_TAKA = 1_000_000;

    public function __construct(
        private readonly PartnerMove $move,
        private readonly OrderMoves $moves,
        private readonly PharmacyPapers $papers,
        private readonly OrderNotices $notices,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<string, OfferLine>  $answers  by the id of the line of the order
     *
     * @throws ServiceProblem no_offer, changed_meanwhile, paper_stopped (409), offer_incomplete, too_many_pieces, nothing_offered (422)
     */
    public function handle(User $user, string $orderId, array $answers): ServiceOrder
    {
        return $this->move->handle($user, $orderId, ['requested'], function (ServiceOrder $order) use ($user, $answers): void {
            if ($order->kind !== OrderAccess::MEDICINE || $order->prescription_version_id === null) {
                throw new ServiceProblem('no_offer');
            }
            if ($order->priced_at !== null) {
                throw new ServiceProblem('changed_meanwhile', facts: ['order_status' => $order->status]);
            }
            $paper = $this->papers->ofVersion($order->prescription_version_id);
            if (! $paper->isValid) {
                throw new ServiceProblem('paper_stopped');
            }
            $most = array_column($paper->lines, 'pieces', 'itemId');
            $total = 0;
            $lines = $order->items()->orderBy('id')->get();
            if (count($answers) !== $lines->count()) {
                throw new ServiceProblem('offer_incomplete', 422);
            }
            foreach ($lines as $line) {
                $answer = $answers[$line->id] ?? throw new ServiceProblem('offer_incomplete', 422);
                $this->write($line, $answer, $most[(string) $line->prescription_item_id] ?? null);
                $total += $answer->has ? $answer->taka : 0;
            }
            if ($lines->every(static fn (ServiceOrderItem $line): bool => $line->is_available === false)) {
                throw new ServiceProblem('nothing_offered', 422);
            }
            $now = $this->clock->now();
            $this->moves->change($order, 'priced', ['total_taka' => $total, 'priced_at' => $now, 'pay_by' => $now->addMinutes($this->settings->int('services.pay_minutes_medicine'))], 'priced', $user->id);
            $this->notices->patient($order, OrderNotices::PRICED);
        });
    }

    /** @param int|null $most the pieces of the paper; null: it names nothing that can be counted, so the line is the whole course */
    private function write(ServiceOrderItem $line, OfferLine $answer, ?int $most): void
    {
        if ($answer->has && ($most === null ? $answer->pieces !== null : $answer->pieces === null || $answer->pieces < 1 || $answer->pieces > $most)) {
            throw new ServiceProblem('too_many_pieces', 422, "lines.{$line->id}.pieces", ['most' => $most ?? 0]);
        }
        $taka = $answer->has ? $answer->taka : 0;
        $line->forceFill(['is_available' => $answer->has, 'pieces' => $answer->has ? $answer->pieces : null, 'unit_price_taka' => $taka, 'line_total_taka' => $taka])->save();
    }
}
