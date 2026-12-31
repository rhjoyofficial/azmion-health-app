<?php

declare(strict_types=1);

namespace App\Modules\Booking\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\RowTally;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use Illuminate\Support\Facades\DB;

/** Who did not come, patient or doctor, on the day it was found, unless the office said that it was none (plan-WP-24 decision 6). */
final readonly class NoShows implements Number
{
    public function key(): string
    {
        return 'no_shows';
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
        $missed = DB::table('no_show_records as n')->join('bookings as b', 'b.id', '=', 'n.booking_id')->whereNull('n.overridden_at');

        return (new RowTally($missed, 'n.detected_at', ['by' => 'n.party', 'field' => 'b.speciality_id', 'doctor' => 'b.doctor_id', 'mode' => 'b.mode', 'kind' => 'b.kind']))
            ->of($span, $by, $only);
    }
}
