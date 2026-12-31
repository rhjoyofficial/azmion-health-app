<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use Illuminate\Database\Eloquent\Collection;

/** The labs a patient can order at, and their price lists (plan-WP-22 decision 1). A lab that is paused gets no new order. */
final class Labs
{
    /** `partner_services.kind` of what stands on the price list of a lab. */
    public const string TEST = 'lab_test';

    /** One page of labs in one upazila. More than this many in one place is a list with a search of its own. */
    private const int MOST = 50;

    public function __construct(private readonly SettingsService $settings) {}

    public function isOpen(string $kind): bool
    {
        return in_array($kind, $this->settings->list('services.enabled_kinds'), true);
    }

    /**
     * Those that come to the house in this upazila, or that stand in it.
     *
     * @return Collection<int, Partner>
     */
    public function near(string $upazilaId, string $kind): Collection
    {
        return Partner::query()->where('kind', 'lab')->where('status', 'active')
            ->when($kind === LabOrder::HOME, static fn ($query) => $query->whereRaw('areas_served @> ARRAY[?]::uuid[]', [$upazilaId]), static fn ($query) => $query->where('upazila_id', $upazilaId))
            ->orderBy('name')->orderBy('id')->limit(self::MOST)->get();
    }

    /** The lab, if this order can be placed there now. */
    public function find(LabOrder $order): ?Partner
    {
        $lab = Partner::query()->whereKey($order->partnerId)->where('kind', 'lab')->where('status', 'active')->first();

        return $lab !== null && (! $order->isHome() || in_array($order->upazilaId, $lab->areas_served, true)) ? $lab : null;
    }

    /** @return Collection<int, PartnerService> what this lab does, by name */
    public function prices(string $partnerId): Collection
    {
        return PartnerService::query()->where('partner_id', $partnerId)->where('kind', self::TEST)->where('is_active', true)->orderBy('name_en')->orderBy('id')->get();
    }
}
