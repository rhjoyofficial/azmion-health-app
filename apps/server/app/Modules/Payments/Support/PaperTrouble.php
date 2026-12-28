<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Documents\PdfNotMade;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** The rounds of every five minutes meet the same broken paper again and again: what is wrong with it is written down once a day. */
final class PaperTrouble
{
    private const int A_DAY = 86400;

    /** @param  string  $id  the basket, the refund or the paper */
    public static function report(string $id, Throwable $e): void
    {
        // A maker that is away is not the fault of the paper: when the paper itself is wrong later, that is news.
        $what = $e instanceof PdfNotMade && $e->isAway ? 'away' : 'wrong';
        if (rescue(static fn (): bool => Cache::add("payments.paper_trouble.{$what}.{$id}", true, self::A_DAY), true)) {
            report($e);
        }
    }
}
