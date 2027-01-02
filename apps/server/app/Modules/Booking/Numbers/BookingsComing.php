<?php

declare(strict_types=1);

namespace App\Modules\Booking\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\RowTally;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use Illuminate\Support\Facades\DB;

/** Paid consults that have not begun, on the day of their time: the same rows as the list of the bookings with the state "confirmed". */
final readonly class BookingsComing implements Number
{
    public function key(): string
    {
        return 'bookings_coming';
    }

    public function unit(): Unit
    {
        return Unit::Count;
    }

    public function isKept(): bool
    {
        return false;
    }

    public function of(Span $span, array $by = [], array $only = []): array
    {
        return (new RowTally(DB::table('bookings as b')->where('b.status', 'confirmed'), 'b.scheduled_start',
            ['field' => 'b.speciality_id', 'doctor' => 'b.doctor_id', 'mode' => 'b.mode', 'kind' => 'b.kind']))->of($span, $by, $only);
    }
}
