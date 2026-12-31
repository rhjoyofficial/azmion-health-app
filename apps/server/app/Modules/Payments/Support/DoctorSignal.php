<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;

/**
 * How much of a doctor's work was paid by our discounts (plan-WP-14 decision 8, T18): a doctor and a few friends could turn them into cash.
 * Finance sees it beside a withdrawal. A signal and not a verdict: it stops nothing, and it names no patient. The four numbers are the
 * setting `perks.doctor_signal`, because they are a guess until real doctors are seen.
 */
final readonly class DoctorSignal
{
    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /**
     * Doctors without such a consult are not in the answer.
     *
     * @param  list<string>  $doctorIds
     * @return array<string, array{consults: int, ofConsults: int, taka: int, payers: int, days: int, isRed: bool}> by doctor
     */
    public function of(array $doctorIds): array
    {
        if ($doctorIds === []) {
            return [];
        }
        /** @var array{share_bp: int, consults: int, all_bp: int, days: int} $limits */
        $limits = $this->settings->json('perks.doctor_signal');
        $ours = '(k.perk_discount_taka + k.loyalty_discount_taka + k.coupon_discount_taka + k.token_discount_taka)';
        $isOurs = "k.subtotal_taka > 0 AND {$ours} * 10000 >= k.subtotal_taka * ?";
        $rows = DB::table('doctor_earnings as e')
            ->join('checkouts as k', static fn ($basket) => $basket->on('k.purpose_id', '=', 'e.booking_id')->where('k.purpose_type', 'booking')->whereIn('k.status', ['paid', 'free']))
            ->where('e.kind', 'consult')->whereIn('e.doctor_id', $doctorIds)->where('e.earned_at', '>=', $this->clock->now()->subDays($limits['days']))
            ->groupBy('e.doctor_id')
            ->selectRaw("e.doctor_id, count(*) AS of_consults, count(*) FILTER (WHERE {$isOurs}) AS consults,
                coalesce(sum({$ours}) FILTER (WHERE {$isOurs}), 0) AS taka, count(DISTINCT k.payer_user_id) FILTER (WHERE {$isOurs}) AS payers", array_fill(0, 3, $limits['share_bp']))
            ->get();
        $signals = [];
        foreach ($rows as $row) {
            [$consults, $all] = [(int) $row->consults, (int) $row->of_consults];
            if ($consults > 0) {
                $signals[(string) $row->doctor_id] = ['consults' => $consults, 'ofConsults' => $all, 'taka' => (int) $row->taka, 'payers' => (int) $row->payers, 'days' => $limits['days'],
                    'isRed' => $consults >= $limits['consults'] && $consults * 10000 >= $all * $limits['all_bp']];
            }
        }

        return $signals;
    }
}
