<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Payments\Support\MoneyBeingChecked;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Payments\Support\RefundTracks;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\AnswerTime;
use App\Modules\Services\Support\MoneyOfOrders;
use App\Modules\Services\Support\OrderPurpose;
use App\Modules\Vault\Support\LabReports;
use Carbon\CarbonImmutable;

/** The props of `patient/orders/index` and `patient/orders/show` (types/service-pages.d.ts), and the answers of the app. The Actions have asked for the access before. */
final class OrderPages
{
    public function __construct(private readonly PersonNames $names, private readonly CancelOrder $cancel, private readonly MoneyBeingChecked $checked, private readonly LabReports $reports, private readonly AnswerTime $answer,
        private readonly MoneyOfOrders $money, private readonly RefundTracks $tracks) {}

    /**
     * @param  Paginated<ServiceOrder>  $page
     * @return array<string, mixed> OrderListPage
     */
    public function list(PersonBasis $basis, string $personId, Paginated $page): array
    {
        $money = $this->money->of($page->data);

        return [
            'barName' => $this->nameInBar($basis, $personId),
            'orders' => $page->through(fn (ServiceOrder $order): array => ['order' => $this->row($order, $money[$order->id]), 'url' => PayAddress::orderPage($personId, $order->id)])->toArray(),
            'orderUrl' => "/app/people/{$personId}/services",
        ];
    }

    /** @return array<string, mixed> OrderShowPage */
    public function show(User $viewer, PersonBasis $basis, ServiceOrder $order): array
    {
        $page = PayAddress::orderPage($order->person_id, $order->id);

        return [
            'barName' => $this->nameInBar($basis, $order->person_id),
            'order' => $this->facts($order),
            'refunds' => $this->tracks->ofPayer($viewer, $order->checkout_id),
            ...$this->more($order),
            'reports' => $this->reports->readable($viewer, $order->person_id, $order->id),
            'payPageUrl' => $this->isWaitingForMoney($order) ? PayAddress::order($order->person_id, $order->id) : null,
            'cancelUrl' => $this->cancel->isFree($order) ? "{$page}/cancel" : null,
            'listUrl' => "/app/people/{$order->person_id}/orders",
        ];
    }

    /** @return array<string, mixed> OrderFacts */
    public function facts(ServiceOrder $order): array
    {
        return $this->row($order, $this->money->of([$order])[$order->id]);
    }

    /** @return array<string, mixed> OrderFacts */
    private function row(ServiceOrder $order, ?string $moneyBack): array
    {
        return [
            'id' => $order->id,
            'number' => $order->number,
            'kind' => $order->kind,
            'partner' => $order->partner?->name,
            'status' => $order->status,
            'step' => $order->step,
            'totalTaka' => $order->priced_at === null ? null : $order->total_taka,
            'orderedAt' => self::at($order->created_at),
            'visitFrom' => self::at($order->wanted_from),
            'visitTo' => self::at($order->wanted_to),
            'payBy' => $this->isWaitingForMoney($order) ? self::at($order->pay_by) : null,
            'answerBy' => self::at($this->answer->endsAt($order)),
            'moneyBack' => $moneyBack,
        ];
    }

    /** @return array{lines: list<array<string, mixed>>, history: list<array<string, mixed>>, address: string|null, visitor: array{name: string, phone: string|null}|null, checkedUntil: string|null} */
    public function more(ServiceOrder $order): array
    {
        return [
            'lines' => array_values($order->items->map(static fn (ServiceOrderItem $line): array => ['name' => $line->name_snapshot, 'quantity' => $line->quantity, 'pieces' => $line->pieces,
                'isAvailable' => $line->is_available, 'taka' => $order->priced_at === null || $line->is_available === false ? null : $line->line_total_taka])->all()),
            'history' => array_values($order->events->map(static fn (ServiceOrderEvent $event): array => ['at' => self::at($event->at), 'status' => $event->to_status, 'step' => $event->step, 'note' => $event->note])->all()),
            'address' => $order->address_enc,
            'visitor' => $order->visitor_name_enc === null ? null : ['name' => $order->visitor_name_enc, 'phone' => $order->visitor_phone_enc],
            'checkedUntil' => self::at($this->checked->untilOf(OrderPurpose::TYPE, [$order->id])[$order->id] ?? null),
        ];
    }

    private function isWaitingForMoney(ServiceOrder $order): bool
    {
        return $order->status === 'requested' && $order->checkout_id === null && $order->priced_at !== null;
    }

    private function nameInBar(PersonBasis $basis, string $personId): ?string
    {
        return $basis === PersonBasis::Own ? null : $this->names->ofPerson($personId);
    }

    private static function at(?CarbonImmutable $time): ?string
    {
        return $time?->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
