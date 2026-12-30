<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Perks\Http\Support\PerkOffice;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;
use App\Modules\Perks\Support\OfficeRights;
use Illuminate\Support\Collection;

/** The loyalty steps and the tiers of the shop, what is on first. A handful of rows that people make by hand; the page still has an end. */
final readonly class ListSteps
{
    private const int AT_MOST = 100;

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /** @return array<string, mixed> StepsPage */
    public function handle(User $viewer): array
    {
        $loyalty = LoyaltyTier::query()->orderByDesc('is_active')->orderBy('measure')->orderBy('threshold')->orderBy('id')->limit(self::AT_MOST)->get();
        $shop = PerkTier::query()->orderByDesc('is_active')->orderBy('discount_bp')->orderBy('id')->limit(self::AT_MOST)->get();
        $waits = PerkOffice::waiting(PerkTerms::STEP, $loyalty->toBase()->concat($shop)->map(static fn (LoyaltyTier|PerkTier $step): string => $step->id), $this->clock->now());
        $mayChange = OfficeRights::may($viewer);

        return [
            'loyalty' => self::list('loyalty', $loyalty->toBase(), $waits, $mayChange, ! $this->settings->bool('loyalty.enabled')),
            'shop' => self::list('shop', $shop->toBase(), $waits, $mayChange, ! $this->settings->bool('perks.enabled')),
        ];
    }

    /**
     * @param  'loyalty'|'shop'  $kind
     * @param  Collection<int, covariant LoyaltyTier|PerkTier>  $steps
     * @param  Collection<string, bool>  $waits
     * @return array<string, mixed> StepList
     */
    private static function list(string $kind, Collection $steps, Collection $waits, bool $mayChange, bool $isPaused): array
    {
        return ['isPaused' => $isPaused, 'makeUrl' => $mayChange ? PerkOffice::STEPS."/{$kind}" : null,
            'rows' => array_values($steps->map(static function (LoyaltyTier|PerkTier $step) use ($kind, $waits, $mayChange): array {
                $isWaiting = $waits->has($step->id);
                $url = static fn (bool $may, string $way): ?string => $mayChange && $may ? PerkOffice::STEPS."/{$kind}/{$step->id}/{$way}" : null;

                return ['id' => $step->id, 'nameEn' => $step->name_en, 'nameBn' => $step->name_bn, 'isOn' => $step->is_active, 'isWaiting' => $isWaiting,
                    'percentBp' => $step->discount_bp, 'mostTaka' => $step->max_discount_taka, 'appliesTo' => array_values(array_intersect(PerkOffice::PURPOSES, $step->applies_to)),
                    'measure' => $step instanceof LoyaltyTier ? $step->measure : null, 'threshold' => $step instanceof LoyaltyTier ? $step->threshold : null,
                    'onUrl' => $url(! $step->is_active && ! $isWaiting, 'on'), 'offUrl' => $url($step->is_active, 'off'),
                    'termsUrl' => $url($kind === 'shop' && ! $isWaiting, 'terms'), 'namesUrl' => $url(true, 'names')];
            })->all())];
    }
}
