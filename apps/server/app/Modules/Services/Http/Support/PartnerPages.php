<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Areas\AreaTree;
use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\WhoToCall;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\AnswerTime;
use App\Modules\Services\Support\LabOrder;
use App\Modules\Services\Support\LabReportRight;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\PartnerSide;
use App\Modules\Services\Support\PatientOfOrder;
use App\Modules\Services\Support\Pharmacies;
use App\Modules\Vault\Actions\Reports\WithdrawLabReport;
use App\Modules\Vault\Support\LabReports;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * The props of the pages of a partner (types/service-pages.d.ts, AD-62 and AD-63; plan-WP-22 decision 11). The list names no person. One
 * order shows the name, the age and the sex, and while it is open the phone, and the address when somebody comes to the house; each look
 * at it is a line in the access log of the patient. After the end the phone and the address are gone.
 */
final class PartnerPages
{
    public const string LIST = '/admin/partner/orders';

    /** The three lists of the page: what waits for an answer, what is being done, what is over. */
    private const array TABS = ['new' => ['requested'], 'open' => ['accepted', 'scheduled', 'in_progress'], 'over' => ['completed', 'cancelled', 'rejected']];

    public function __construct(
        private readonly PartnerSide $side,
        private readonly PatientOfOrder $patients,
        private readonly LabReportRight $reports,
        private readonly WhoToCall $calls,
        private readonly AreaTree $areas,
        private readonly AnswerTime $answer,
        private readonly PharmacyPapers $papers,
        private readonly Pharmacies $pharmacies,
        private readonly AccessLogger $accessLog,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> PartnerOrdersPage */
    public function list(User $user, Request $request): array
    {
        $tab = $request->query('tab') ?? 'new';
        if (! is_string($tab) || ! array_key_exists($tab, self::TABS)) {
            throw InvalidListQuery::field('tab', 'The tab is new, open or over.');
        }
        $partner = $this->side->partnerOf($user);
        $list = ListQuery::from($request)->defaultSort($tab === 'over' ? '-sent_at' : 'sent_at');

        return [
            'partner' => $partner->name,
            'isPaused' => $partner->status !== 'active',
            'tab' => $tab,
            'waiting' => $this->side->orders($user)->where('status', 'requested')->count(),
            'orders' => $list->cursor($this->side->orders($user)->whereIn('status', self::TABS[$tab])->withCount('items'))->through(fn (ServiceOrder $order): array => [
                ...$this->row($order), 'tests' => (int) $order->getAttribute('items_count'), 'url' => self::LIST."/{$order->id}",
            ])->toArray(),
        ];
    }

    /** @return array<string, mixed> PartnerOrderPage */
    public function show(User $user, string $orderId): array
    {
        $order = $this->side->open($user, $orderId)->load(['items', 'events' => static fn ($events) => $events->orderBy('at')->orderBy('id')]);
        $this->accessLog->log($order->person_id, $order, AccessBasis::PartnerOrder);
        $url = self::LIST."/{$order->id}";
        $isLab = in_array($order->kind, [LabOrder::HOME, LabOrder::WALK_IN], true);
        $hasBegun = in_array($order->status, ['accepted', 'scheduled'], true);
        $isMedicine = $order->kind === OrderAccess::MEDICINE;
        // The right of a pharmacy to the medicines and to the patient ends with the order.
        $isGone = $isMedicine && in_array($order->status, self::TABS['over'], true);
        $mayPrice = $isMedicine && $order->status === 'requested' && $order->priced_at === null;

        return [
            'order' => $this->row($order),
            'patient' => $isGone ? null : $this->patients->of($order->person_id),
            'contact' => $this->contact($order),
            'medicine' => $isMedicine && ! $isGone ? $this->medicine($order) : null,
            'lines' => $isMedicine ? [] : array_values($order->items->map(static fn (ServiceOrderItem $line): array => ['name' => $line->name_snapshot, 'quantity' => $line->quantity])->all()),
            'shareTaka' => $order->checkout_id === null ? null : $order->partner_share_taka - $order->partner_back_taka,
            'history' => array_values($order->events->where('note', '<>', 'placed')->map(static fn (ServiceOrderEvent $event): array => ['at' => self::at($event->at), 'status' => $event->to_status, 'step' => $event->step, 'note' => $event->note])->all()),
            'visitor' => $order->visitor_name_enc === null || $order->contact_hidden_at !== null ? null : ['name' => $order->visitor_name_enc, 'phone' => $order->visitor_phone_enc],
            'reasons' => AnswerOrder::REASONS,
            'reports' => array_map(fn (array $report): array => $this->report($order, $report), LabReports::ofOrder($order->id)),
            'withdrawReasons' => WithdrawLabReport::REASONS,
            'actions' => [
                'accept' => $order->status === 'requested' && $order->kind !== OrderAccess::MEDICINE ? "{$url}/accept" : null,
                'decline' => $order->status === 'requested' ? "{$url}/decline" : null,
                'visitor' => $hasBegun && $order->kind === LabOrder::HOME ? "{$url}/visitor" : null,
                'sample' => $hasBegun && $isLab ? "{$url}/sample" : null,
                'report' => $this->reports->takes($order) ? "{$url}/report" : null,
                'offer' => $mayPrice ? "{$url}/offer" : null,
                'packed' => $isMedicine && $order->status === 'accepted' ? "{$url}/packed" : null,
                'onTheWay' => $isMedicine && $order->step === 'packed' && $order->status === 'in_progress' ? "{$url}/on-the-way" : null,
                'complete' => $order->status === 'in_progress' && (! $isMedicine || $order->step === 'on_the_way') ? "{$url}/complete" : null,
            ],
            'listUrl' => self::LIST,
        ];
    }

    /**
     * The medicines of this order as the paper says them, and what the pharmacy answered. That the paper holds more is not said here.
     *
     * @return array<string, mixed>|null PartnerMedicine
     */
    private function medicine(ServiceOrder $order): ?array
    {
        if ($order->prescription_version_id === null) {
            return null;
        }
        $paper = $this->papers->ofVersion($order->prescription_version_id);
        $lines = array_column($paper->lines, null, 'itemId');
        $isBangla = App::getLocale() !== 'en';

        return [
            'doctor' => $isBangla ? $paper->doctorNameBn : $paper->doctorNameEn, 'bmdc' => $paper->bmdcNumber, 'date' => $paper->date, 'isValid' => $paper->isValid,
            'deliveredOn' => self::at($this->pharmacies->deliveredOn($paper->versionId, $order->id)),
            'totalTaka' => $order->priced_at === null ? null : $order->total_taka, 'payBy' => $order->status === 'requested' ? self::at($order->pay_by) : null,
            'lines' => array_values($order->items->sortBy('id')->map(static function (ServiceOrderItem $item) use ($lines, $isBangla): array {
                $line = $lines[(string) $item->prescription_item_id] ?? null;

                return ['id' => $item->id, 'name' => $item->name_snapshot, 'contents' => $line->contents ?? '', 'dose' => $line === null ? '' : ($isBangla ? $line->sentenceBn : $line->sentenceEn),
                    'most' => $line?->pieces, 'isAvailable' => $item->is_available, 'pieces' => $item->pieces, 'taka' => $item->is_available === true ? $item->line_total_taka : null];
            })->all()),
        ];
    }

    /**
     * @param  array{id: string, keptAt: CarbonImmutable, pages: int, withdrawnAt: CarbonImmutable|null}  $report
     * @return array<string, mixed> PartnerReport: that it is there, and no way to open it
     */
    private function report(ServiceOrder $order, array $report): array
    {
        $until = $this->reports->withdrawUntil($report['keptAt']);
        $mayWithdraw = $report['withdrawnAt'] === null && $until->greaterThan($this->clock->now());

        return ['keptAt' => self::at($report['keptAt']), 'pages' => $report['pages'], 'withdrawnAt' => self::at($report['withdrawnAt']),
            'withdrawUntil' => $mayWithdraw ? self::at($until) : null, 'withdrawUrl' => $mayWithdraw ? self::LIST."/{$order->id}/report/{$report['id']}/withdraw" : null];
    }

    /** @return array<string, mixed> PartnerOrderRow without what only one page has */
    private function row(ServiceOrder $order): array
    {
        return ['id' => $order->id, 'number' => $order->number, 'kind' => $order->kind, 'status' => $order->status, 'step' => $order->step,
            'sentAt' => self::at($order->sent_at), 'visitFrom' => self::at($order->wanted_from), 'visitTo' => self::at($order->wanted_to),
            'answerBy' => self::at($this->answer->endsAt($order))];
    }

    /** @return array{phone: string|null, address: string|null, area: string|null}|null null: the order is over */
    private function contact(ServiceOrder $order): ?array
    {
        if ($order->contact_hidden_at !== null || in_array($order->status, self::TABS['over'], true)) {
            return null;
        }
        $place = $order->upazila_id === null ? null : $this->areas->findUpazila($order->upazila_id);
        $locale = App::getLocale();

        return [
            'phone' => $this->calls->of([$order->id => ['person' => $order->person_id, 'booker' => $order->ordered_by, 'consult' => null]])[$order->id]['phone'] ?? null,
            'address' => $order->address_enc,
            'area' => $place === null ? null : $place->upazila->name($locale).', '.$place->district->name($locale),
        ];
    }

    private static function at(?CarbonImmutable $time): ?string
    {
        return $time?->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
