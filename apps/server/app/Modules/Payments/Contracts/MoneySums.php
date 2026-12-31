<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * The money of a time in whole taka, each number with its own name and never one word "revenue" (plan-WP-24 decision 3). Any of them can be
 * below 0. Always: paid + owed = back + doctors + partners + ours.
 */
final readonly class MoneySums
{
    public function __construct(
        /** What patients paid for something, by card or from their wallet. */
        public int $paidTaka = 0,
        /** What went back to patients, to the card or into the wallet, on the day it was decided. */
        public int $backTaka = 0,
        /** What patients came to owe us, less what of it was paid or let go. */
        public int $owedTaka = 0,
        /** The part of the doctors, with their hours on duty. */
        public int $doctorsTaka = 0,
        public int $partnersTaka = 0,
        /** Our part, after the discounts, the goodwill and the duty hours we bear, before the fee of the payment company. */
        public int $oursTaka = 0,
        /** What the payment company kept, on the day its file came. */
        public int $feesTaka = 0,
        /** What the bank paid to doctors: their part of days before. */
        public int $paidOutTaka = 0,
    ) {}
}
