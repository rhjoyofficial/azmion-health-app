<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Money\Money;
use App\Modules\Payments\Contracts\PurposeFacts;

/** Works out a Quote: the one place that knows how the price of a basket is made (plan-WP-13 decisions 4, 7, 18, 19). */
final class PriceLines
{
    public const string PASS_THROUGH = 'pass_through';

    public const string PLATFORM_COLLECTS = 'platform_collects';

    /**
     * @param  string  $moneyModel  that of the basket when it exists already, else the setting of now
     * @param  list<DueLine>  $dues
     * @param  int  $walletTaka  what the wallet holds and may be used; 0 when the payer does not want it
     * @param  int  $minimumTaka  the smallest sum the payment company takes
     *
     * @throws PaymentProblem below_minimum (422): too small for the company and the wallet does not pay it whole
     */
    public function quote(PurposeFacts $facts, string $moneyModel, array $dues, int $walletTaka, int $minimumTaka): Quote
    {
        // At the time of paying a doctor on duty is not known yet: there is nobody to pass the money to.
        $model = $facts->byTheHour || $facts->sale !== null ? self::PLATFORM_COLLECTS : $moneyModel;
        $charge = $model === self::PASS_THROUGH && ! $facts->isDifference ? Money::of($facts->feeTaka)->timesBasisPoints($facts->platformFeeBp)->taka : 0;
        $total = $facts->feeTaka + $charge + array_sum(array_column($dues, 'taka'));

        $wallet = min($walletTaka, $total);
        $rest = $total - $wallet;
        if ($rest > 0 && $rest < $minimumTaka) {
            // So much less from the wallet that the company has its smallest sum. Nothing is rounded away.
            $wallet -= $minimumTaka - $rest;
            if ($wallet < 0) {
                throw new PaymentProblem('below_minimum', 422, 'total', ['minimum' => $minimumTaka]);
            }
        }

        return new Quote($model, $facts->feeTaka, $charge, $dues, $wallet, $facts->isDifference, $facts->sale);
    }

    /** The doctor's part of a price: with `pass_through` the whole fee, else the fee without our part, which is rounded half up. */
    public static function doctorTaka(PurposeFacts $facts, string $moneyModel): int
    {
        return $facts->byTheHour ? 0 : self::shareOf($facts->feeTaka, $facts->platformFeeBp, $moneyModel === self::PASS_THROUGH);
    }

    public static function shareOf(int $feeTaka, int $platformFeeBp, bool $passThrough): int
    {
        return $passThrough ? $feeTaka : Money::of($feeTaka)->split($platformFeeBp)->rest->taka;
    }
}
