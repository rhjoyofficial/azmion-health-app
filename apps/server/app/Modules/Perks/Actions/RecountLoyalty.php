<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkCredit;
use Illuminate\Support\Facades\DB;

/**
 * What a login spent in the last days and which step that reaches (plan-WP-14 decision 6). The day of the consult counts, not the day it was
 * counted: a consult of last winter earns tokens and lifts nobody. The step of a payment that is under way stands on its basket and stays.
 */
final readonly class RecountLoyalty
{
    public function __construct(private SettingsService $settings, private Clock $clock) {}

    public function handle(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            $now = $this->clock->now();
            // The row is written before anything is counted: two consults that count at the same moment wait here.
            DB::insert('INSERT INTO loyalty_status (user_id, computed_at) VALUES (?, ?) ON CONFLICT (user_id) DO UPDATE SET updated_at = loyalty_status.updated_at', [$userId, $now]);
            $status = LoyaltyStatus::query()->where('user_id', $userId)->firstOrFail();
            $sums = PerkCredit::query()->where('user_id', $userId)->where('state', 'counted')->where('base_taka', '>', 0)
                ->where('consult_ended_at', '>', $now->subDays($this->settings->int('loyalty.window_days')))
                ->selectRaw('coalesce(sum(base_taka), 0) AS taka, count(*) AS consults')->toBase()->first();
            $taka = (int) $sums?->taka;
            $consults = (int) $sums?->consults;
            $status->forceFill(['spend_taka_window' => $taka, 'paid_consults_window' => $consults, 'tier_id' => $this->best($taka, $consults)?->id, 'computed_at' => $now->max($status->computed_at)])->save();
        });
    }

    /** Of all steps that are on and reached, the one that gives most. */
    private function best(int $taka, int $consults): ?LoyaltyTier
    {
        $now = $this->clock->now();

        return LoyaltyTier::query()->where('is_active', true)->where('valid_from', '<=', $now)->whereRaw('(valid_to IS NULL OR valid_to > ?)', [$now])
            ->whereRaw("threshold <= CASE measure WHEN 'spend_taka' THEN ?::bigint ELSE ?::bigint END", [$taka, $consults])
            ->orderByDesc('discount_bp')->orderByRaw('max_discount_taka DESC NULLS FIRST, id')->first();
    }
}
