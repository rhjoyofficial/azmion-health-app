<?php

declare(strict_types=1);

namespace App\Modules\Support\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\RowTally;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use Illuminate\Support\Facades\DB;

/** Complaints, on the day they came (plan-WP-24 decision 2). */
final readonly class ComplaintsCame implements Number
{
    public function key(): string
    {
        return 'complaints_came';
    }

    public function unit(): Unit
    {
        return Unit::Count;
    }

    public function isKept(): bool
    {
        return true;
    }

    public function of(Span $span, array $by = [], array $only = []): array
    {
        return (new RowTally(DB::table('complaints as c'), 'c.created_at', ['topic' => 'c.category']))->of($span, $by, $only);
    }
}
