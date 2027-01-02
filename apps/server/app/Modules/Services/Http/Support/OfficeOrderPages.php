<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\WhoToCall;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Actions\Office\StopOrder;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\AnswerTime;
use App\Modules\Services\Support\MoneyOfOrders;
use App\Modules\Services\Support\OfficeOfOrders;
use App\Modules\Vault\Actions\Reports\WithdrawLabReport;
use App\Modules\Vault\Support\LabReports;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The props of the office pages about orders (types/service-pages.d.ts, AD-49). The list names no person. Finance sees the number, the
 * partner and the money of an order; what was ordered and how it went is for whoever looks after the partners, and each look at it is a
 * line in the access log of the patient. The phone of the patient comes only when it is asked for.
 */
final class OfficeOrderPages
{
    public const string LIST = '/admin/service-orders';

    private const array OVER = ['completed', 'cancelled', 'rejected'];

    public function __construct(
        private readonly AnswerTime $answer,
        private readonly MoneyOfOrders $moneyBack,
        private readonly StopOrder $stop,
        private readonly TwoPeople $people,
        private readonly WhoToCall $calls,
        private readonly AccessLogger $accessLog,
    ) {}

    /** @return array<string, mixed> OfficeOrdersPage */
    public function list(User $viewer, Request $request): array
    {
        $sees = OfficeOfOrders::holds($viewer);
        $filters = [
            'state' => fn (Builder $query, string $state) => match ($state) {
                'late' => $query->whereIn('id', $this->answer->late()->select('id')),
                'call' => $query->whereNotNull('call_due_at'),
                'open' => $query->whereIn('status', SetPartnerStatus::OPEN),
                'over' => $query->whereIn('status', self::OVER),
                default => throw InvalidListQuery::field('filter.state', 'The state is late, call, open or over.'),
            },
            // The partners first: with their ids the database knows how many orders they have. With the question inside the question it
            // walked through all orders for a partner that has few, and for a name that nobody has.
            'partner' => static fn (Builder $query, string $word) => $query->whereIn('partner_id',
                Partner::query()->whereRaw("name ILIKE ? ESCAPE '\\'", ['%'.addcslashes($word, '%_\\').'%'])->pluck('id')),
            'number' => static fn (Builder $query, string $number) => $query->where('number', mb_strtoupper(trim($number))),
            'day' => static fn (Builder $query, string $day) => self::onDay($query, $day),
            // What was ordered is not the business of finance, so it cannot be found out by filtering either.
            ...($sees ? ['kind' => 'kind'] : []),
        ];

        $page = ListQuery::from($request)->filters($filters)->defaultSort('-created_at')->cursor(ServiceOrder::query()->with('partner'));
        $money = $this->moneyBack->of($page->data);

        return [
            'orders' => $page->through(fn (ServiceOrder $order): array => [...$this->row($order, $sees, $money[$order->id]), 'url' => self::LIST."/{$order->id}"])->toArray(),
            'late' => $this->answer->late()->count(),
            'toCall' => ServiceOrder::query()->whereNotNull('call_due_at')->count(),
            'seesOrders' => $sees,
            'owedUrl' => OwedPage::URL,
        ];
    }

    /** @return array<string, mixed> OfficeOrderPage */
    public function show(User $viewer, string $orderId): array
    {
        $order = ServiceOrder::query()->with('partner')->find($orderId) ?? throw new NotFoundHttpException;
        $sees = OfficeOfOrders::holds($viewer);
        $url = self::LIST."/{$order->id}";
        $isOpen = in_array($order->status, SetPartnerStatus::OPEN, true);

        return [
            'order' => $this->row($order, $sees, $this->moneyBack->of([$order])[$order->id]),
            'partner' => ['name' => (string) $order->partner?->name, 'phone' => $order->partner?->phone, 'url' => $sees ? OfficePartnerPages::LIST."/{$order->partner_id}" : null],
            'money' => self::money($order),
            'details' => $sees ? $this->details($order, $url) : null,
            'stop' => ! $sees || ! $isOpen || $this->people->isOwn($viewer, $order->ordered_by, $order->person_id) ? null : [
                'url' => "{$url}/stop",
                'reasons' => array_map(fn (string $reason): array => ['reason' => $reason, 'givesBack' => $this->stop->givesBack($order, $reason)], StopOrder::REASONS),
            ],
            'listUrl' => self::LIST,
        ];
    }

    /** @return array{name: string|null, number: string|null} OrderPhone: whom to call about this order */
    public function phone(string $orderId): array
    {
        $order = ServiceOrder::query()->find($orderId) ?? throw new NotFoundHttpException;
        $contact = $this->calls->of([$order->id => ['person' => $order->person_id, 'booker' => $order->ordered_by, 'consult' => null]])[$order->id] ?? null;
        $this->accessLog->log($order->person_id, $order, AccessBasis::StaffPermission);

        return ['name' => $contact['name'] ?? null, 'number' => $contact['phone'] ?? null];
    }

    /** @return array<string, mixed> OfficeOrderFacts */
    private function row(ServiceOrder $order, bool $sees, ?string $moneyBack): array
    {
        return [
            'id' => $order->id, 'number' => $order->number, 'kind' => $sees ? $order->kind : null, 'partner' => (string) $order->partner?->name, 'status' => $order->status,
            'isPaid' => $order->checkout_id !== null, 'isCallDue' => $order->call_due_at !== null, 'isLate' => $this->answer->isLate($order), 'answerBy' => self::at($this->answer->endsAt($order)),
            'orderedAt' => self::at($order->created_at), 'totalTaka' => $order->priced_at === null ? null : $order->total_taka,
            'moneyBack' => $moneyBack,
        ];
    }

    /** @return array<string, mixed>|null OfficeOrderMoney; null: nobody has paid */
    private static function money(ServiceOrder $order): ?array
    {
        return $order->checkout_id === null ? null : [
            'totalTaka' => $order->total_taka, 'partnerTaka' => $order->partner_share_taka, 'ourTaka' => $order->total_taka - $order->partner_share_taka,
            'partnerBackTaka' => $order->partner_back_taka, 'backBp' => $order->refund_bp,
        ];
    }

    /** @return array<string, mixed> OfficeOrderDetails */
    private function details(ServiceOrder $order, string $url): array
    {
        $order->load(['items', 'events' => static fn ($events) => $events->orderBy('at')->orderBy('id')]);
        $this->accessLog->log($order->person_id, $order, AccessBasis::StaffPermission);

        return [
            'visitFrom' => self::at($order->wanted_from), 'visitTo' => self::at($order->wanted_to),
            'lines' => array_values($order->items->map(static fn (ServiceOrderItem $line): array => ['name' => $line->name_snapshot, 'quantity' => $line->quantity])->all()),
            'history' => array_values($order->events->map(static fn (ServiceOrderEvent $event): array => ['at' => self::at($event->at), 'status' => $event->to_status, 'step' => $event->step, 'note' => $event->note])->all()),
            'reports' => array_map(static fn (array $report): array => ['keptAt' => self::at($report['keptAt']), 'pages' => $report['pages'], 'withdrawnAt' => self::at($report['withdrawnAt']),
                'withdrawUrl' => $report['withdrawnAt'] === null ? "{$url}/report/{$report['id']}/withdraw" : null], LabReports::ofOrder($order->id)),
            'withdrawReasons' => WithdrawLabReport::REASONS,
            'phoneUrl' => "{$url}/phone",
            'handledUrl' => $order->call_due_at === null ? null : "{$url}/handled",
        ];
    }

    /**
     * @param  Builder<ServiceOrder>  $query
     * @return Builder<ServiceOrder>
     */
    private static function onDay(Builder $query, string $day): Builder
    {
        try {
            return $query->where('created_at', '>=', DhakaTime::dayStart($day))->where('created_at', '<', DhakaTime::dayStart($day)->addDay());
        } catch (InvalidArgumentException) {
            throw InvalidListQuery::field('filter.day', 'The day is a date like 2027-01-15.');
        }
    }

    private static function at(?CarbonImmutable $time): ?string
    {
        return $time?->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
