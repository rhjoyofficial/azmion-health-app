<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** What somebody of finance fills in for a refund by hand (plan-WP-13 decision 26). */
final readonly class HandRefund
{
    /**
     * @param  'complaint'|'admin'  $reason
     * @param  string  $note  why, 10 letters or more; for finance, never for the patient
     * @param  int|null  $taka  null: all that is left
     * @param  bool  $weAlone  the doctor keeps their part. Before the consult is over it is the only way
     * @param  int  $leftShownTaka  what the page said could still go back. Another sum by now: the page asks again
     */
    public function __construct(
        public string $checkoutId,
        public string $reason,
        public string $note,
        public ?int $taka,
        public bool $weAlone,
        public int $leftShownTaka,
    ) {}
}
