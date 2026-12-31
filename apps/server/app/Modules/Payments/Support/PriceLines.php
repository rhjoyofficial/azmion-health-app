<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Money\Money;
use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\PurposeFacts;

/** Works out a Quote: the one place that knows how the price of a basket is made (plan-WP-13 decisions 4, 7, 18, 19). */
final class PriceLines
{
    public const string PASS_THROUGH = 'pass_through';

    public const string PLATFORM_COLLECTS = 'platform_collects';

    /** `checkouts.discount_borne_by`: the doctor's part runs on what is left after our discounts. */
    public const string SHARED = 'shared';

    /**
     * @param  string  $moneyModel  that of the basket when it exists already, else the setting of now
     * @param  list<DueLine>  $dues
     * @param  int  $walletTaka  what the wallet holds and may be used; 0 when the payer does not want it
     * @param  int  $minimumTaka  the smallest sum the payment company takes
     * @param  Discount  $discount  worked out on the list price; a due is never discounted
     *
     * @throws PaymentProblem below_minimum (422): too small for the company and the wallet does not pay it whole
     */
    public function quote(PurposeFacts $facts, string $moneyModel, array $dues, int $walletTaka, int $minimumTaka, Discount $discount = new Discount): Quote
    {
        $model = self::modelOf($facts, $moneyModel);
        $charge = self::chargeTaka($facts, $model);
        $total = $facts->feeTaka + $charge - $discount->total() + array_sum(array_column($dues, 'taka'));

        $wallet = min($walletTaka, $total);
        $rest = $total - $wallet;
        if ($rest > 0 && $rest < $minimumTaka) {
            // So much less from the wallet, and then from our discounts, that the company has its smallest sum. Nothing is rounded away.
            $missing = $minimumTaka - $rest;
            $fromWallet = min($wallet, $missing);
            $wallet -= $fromWallet;
            $given = $discount->total();
            $discount = $discount->without($missing - $fromWallet);
            if ($fromWallet + $given - $discount->total() < $missing) {
                throw new PaymentProblem('below_minimum', 422, 'total', ['minimum' => $minimumTaka]);
            }
        }

        return new Quote($model, $facts->feeTaka, $charge, $dues, $wallet, $facts->isDifference, $discount, $facts->sale);
    }

    /** What it costs before our discounts, without dues: they are worked out on this sum. */
    public static function listTaka(PurposeFacts $facts, string $moneyModel): int
    {
        return $facts->feeTaka + self::chargeTaka($facts, self::modelOf($facts, $moneyModel));
    }

    /** At the time of paying a doctor on duty is not known yet: there is nobody to pass the money to. An order at a partner is always ours to collect. */
    private static function modelOf(PurposeFacts $facts, string $moneyModel): string
    {
        return $facts->byTheHour || $facts->sale !== null ? self::PLATFORM_COLLECTS : $moneyModel;
    }

    private static function chargeTaka(PurposeFacts $facts, string $model): int
    {
        return $model === self::PASS_THROUGH && ! $facts->isDifference ? Money::of($facts->feeTaka)->timesBasisPoints($facts->platformFeeBp)->taka : 0;
    }

    /**
     * The doctor's part of a price: with `pass_through` the whole fee, else the fee without our part, which is rounded half up.
     *
     * @param  int  $sharedTaka  our discounts, when `payments.discount_borne_by` was `shared` for this basket: the doctor's part runs on the rest then
     */
    public static function doctorTaka(PurposeFacts $facts, string $moneyModel, int $sharedTaka = 0): int
    {
        $passThrough = $moneyModel === self::PASS_THROUGH;

        return $facts->byTheHour ? 0 : self::shareOf($facts->feeTaka - ($passThrough ? 0 : $sharedTaka), $facts->platformFeeBp, $passThrough);
    }

    public static function shareOf(int $feeTaka, int $platformFeeBp, bool $passThrough): int
    {
        return $passThrough ? $feeTaka : Money::of($feeTaka)->split($platformFeeBp)->rest->taka;
    }
}
