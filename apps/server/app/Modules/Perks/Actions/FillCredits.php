<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Perks\Models\PerkCredit;
use Illuminate\Support\Facades\DB;

/**
 * Paid baskets of finished consults that have no row yet get one (plan-WP-14 decision 6): those from before the tokens began, and those whose
 * end forgot to tell us. A second run writes nothing.
 */
final readonly class FillCredits
{
    private const int LAST_DAYS = 60;

    private const int AT_ONCE = 500;

    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /** @return int rows that were missing */
    public function handle(): int
    {
        $now = $this->clock->now();
        // Everything once; as soon as an old one stands there, only the last weeks. Rows are deleted after their years, and what was deleted
        // must not be written again, so no run looks further back than that.
        $since = $now->subDays(self::LAST_DAYS);
        if (PerkCredit::query()->where('consult_ended_at', '<', $since)->doesntExist()) {
            $since = $now->subYears($this->settings->int('retention.perks.years'))->addDay();
        }
        $written = 0;
        do {
            $rows = DB::affectingStatement(<<<'SQL'
                INSERT INTO perk_credits (checkout_id, user_id, consult_ended_at, ready_at)
                SELECT k.id, k.payer_user_id, c.ended_at, c.ended_at FROM consults c JOIN checkouts k ON k.purpose_type = 'booking' AND k.purpose_id = c.booking_id
                WHERE c.ended_at > ? AND c.service_outcome IS NOT NULL AND k.status IN ('paid','partially_refunded') AND k.money_paid_taka > 0
                  AND NOT EXISTS (SELECT 1 FROM perk_credits p WHERE p.checkout_id = k.id)
                ORDER BY c.ended_at LIMIT ?
                ON CONFLICT (checkout_id) DO NOTHING
                SQL, [$since, self::AT_ONCE]);
            $written += $rows;
        } while ($rows === self::AT_ONCE);

        return $written;
    }
}
