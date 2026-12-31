<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\Consent\GivePharmacyConsent;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The pharmacies a prescription can be sent to (plan-WP-22 decision 3). One that is paused gets no new order. */
final class Pharmacies
{
    /** One page of pharmacies in one upazila. */
    private const int MOST = 50;

    public function __construct(private readonly SettingsService $settings, private readonly GivePharmacyConsent $consent) {}

    /** Switched on, and there is a released text for the yes in this language. */
    public function isOpen(string $locale): bool
    {
        return in_array(OrderAccess::MEDICINE, $this->settings->list('services.enabled_kinds'), true) && $this->consent->text($locale) !== null;
    }

    /** @return Collection<int, Partner> those that bring medicines to this upazila */
    public function near(string $upazilaId): Collection
    {
        return Partner::query()->where('kind', 'pharmacy')->where('status', 'active')->whereRaw('areas_served @> ARRAY[?]::uuid[]', [$upazilaId])
            ->orderBy('name')->orderBy('id')->limit(self::MOST)->get();
    }

    public function find(string $partnerId, string $upazilaId): ?Partner
    {
        return Partner::query()->whereKey($partnerId)->where('kind', 'pharmacy')->where('status', 'active')->whereRaw('areas_served @> ARRAY[?]::uuid[]', [$upazilaId])->first();
    }

    /** When medicines of this version were last delivered, by whichever pharmacy; null: never (decision 7). */
    public function deliveredOn(string $versionId, ?string $exceptOrderId = null): ?CarbonImmutable
    {
        $orders = ServiceOrder::query()->select('id')->where('prescription_version_id', $versionId)->where('status', 'completed')
            ->when($exceptOrderId !== null, static fn ($query) => $query->whereKeyNot($exceptOrderId));

        return ServiceOrderEvent::query()->whereIn('order_id', $orders)->where('to_status', 'completed')->orderByDesc('at')->first()?->at;
    }

    /** The one order that is under way for this version, if there is one: a paper is not sent twice at once. */
    public function living(string $versionId): ?ServiceOrder
    {
        return ServiceOrder::query()->where('prescription_version_id', $versionId)->where('kind', OrderAccess::MEDICINE)->whereIn('status', ['requested', 'accepted', 'scheduled', 'in_progress'])->first();
    }
}
