<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use Illuminate\Support\Str;

/** The number under which a payment company knows one attempt or one refund: ours, new each time, at most 30 characters, and it says nothing. */
final class TranId
{
    public static function next(string $letter): string
    {
        return $letter.Str::upper(Str::random(29));
    }
}
