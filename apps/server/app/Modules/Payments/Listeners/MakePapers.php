<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Jobs\IssueMissingPapersJob;

/** A basket is bought: its receipt. Money goes back: its credit note. In a job, so nobody who pays waits for a paper. */
final class MakePapers
{
    public function paid(CheckoutPaid $event): void
    {
        $this->write(checkoutId: $event->checkoutId);
    }

    public function decided(RefundDecided $event): void
    {
        $this->write(refundId: $event->refundId);
    }

    /** The money has moved already: a paper that fails is written down, and the round of every five minutes makes it. */
    private function write(?string $checkoutId = null, ?string $refundId = null): void
    {
        rescue(static function () use ($checkoutId, $refundId): void {
            IssueMissingPapersJob::dispatch($checkoutId, $refundId);
        });
    }
}
