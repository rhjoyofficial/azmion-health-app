<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Contracts\ReportOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** What an order of a lab allows in the record of its person (plan-WP-22 decisions 15 to 17). */
final class LabReportRight implements PartnerOrderRight
{
    private const int TITLE_LENGTH = 120;

    public function __construct(
        private readonly PartnerSide $side,
        private readonly OrderMoves $moves,
        private readonly StillSignedIn $signedIn,
        private readonly PatientOfOrder $patients,
        private readonly AccessLogger $accessLog,
        private readonly SettingsService $settings,
        private readonly OrderNotices $notices,
        private readonly Clock $clock,
    ) {}

    public function mayAdd(User $user, string $orderId): ?ReportOrder
    {
        $order = $this->own($user, $orderId);

        return $order !== null && $this->takes($order) ? self::reportOrder($order) : null;
    }

    public function toAdd(User $user, string $orderId): ?ReportOrder
    {
        $order = $this->held($user, $orderId);

        return $order !== null && $this->takes($order) ? self::reportOrder($order) : null;
    }

    public function toShow(User $user, string $orderId): ?ReportOrder
    {
        $order = $this->own($user, $orderId);
        if ($order === null || ! $this->takes($order)) {
            return null;
        }
        $this->accessLog->log($order->person_id, $order, AccessBasis::PartnerOrder);

        return self::reportOrder($order, $this->patients->of($order->person_id));
    }

    public function toWithdraw(User $user, string $orderId, CarbonImmutable $keptAt): ?bool
    {
        if (OfficeOfOrders::holds($user)) {
            // The office knows every order that was sent, and is never too late.
            return $this->heldByOffice($user, $orderId) ? true : null;
        }

        return $this->held($user, $orderId) === null ? null : $this->withdrawUntil($keptAt)->greaterThan($this->clock->now());
    }

    /** Until when the lab itself may take back a report; after it the office does. */
    public function withdrawUntil(CarbonImmutable $keptAt): CarbonImmutable
    {
        return $keptAt->addHours($this->settings->int('services.report_undo_hours'));
    }

    /** Does the order take a report now: the sample is taken, or it has been done for some days at most. */
    public function takes(ServiceOrder $order): bool
    {
        if (! $this->settings->bool('services.lab_reports_open') || ! in_array($order->kind, [LabOrder::HOME, LabOrder::WALK_IN], true)) {
            return false;
        }

        return match ($order->status) {
            'in_progress' => $order->step === 'sample_taken',
            'completed' => $order->contact_hidden_at !== null && $order->contact_hidden_at->addDays($this->settings->int('services.report_late_days'))->greaterThan($this->clock->now()),
            default => false,
        };
    }

    public function note(string $orderId, string $word, User $by): void
    {
        $order = ServiceOrder::query()->findOrFail($orderId);
        $this->moves->change($order, $word, [], $word, $by->id);
        // A lab can add more than one; that one was taken back is told by the record itself.
        if ($word === 'report_added') {
            $this->notices->patient($order, OrderNotices::REPORT, "{$order->id}:".$this->clock->now()->format('U.u'));
        }
    }

    public function partnerNames(array $orderIds): array
    {
        $names = [];
        foreach ($orderIds === [] ? [] : ServiceOrder::query()->with('partner')->whereKey($orderIds)->get() as $order) {
            if ($order->partner !== null) {
                $names[$order->id] = $order->partner->name;
            }
        }

        return $names;
    }

    /** The order under its lock, when it belongs to the partner of this login, which is still signed in. */
    private function held(User $user, string $orderId): ?ServiceOrder
    {
        if ($this->own($user, $orderId) === null) {
            return null;
        }
        $this->moves->hold($orderId);
        $this->signedIn->assert($user->id);

        return $this->own($user, $orderId);
    }

    private function heldByOffice(User $user, string $orderId): bool
    {
        $order = $this->moves->hold($orderId);
        $this->signedIn->assert($user->id);

        return $order?->sent_at !== null;
    }

    private function own(User $user, string $orderId): ?ServiceOrder
    {
        try {
            return Str::isUuid($orderId) ? $this->side->open($user, $orderId) : null;
        } catch (NotFoundHttpException) {
            return null;
        }
    }

    /** @param array{name: string|null, age: int|null, sex: string|null}|null $patient */
    private static function reportOrder(ServiceOrder $order, ?array $patient = null): ReportOrder
    {
        $title = Str::limit($order->items->pluck('name_snapshot')->implode(', '), self::TITLE_LENGTH - 3);

        return new ReportOrder($order->id, $order->person_id, $order->number, (string) $order->partner?->name, $title, $patient['name'] ?? null, $patient['age'] ?? null);
    }
}
