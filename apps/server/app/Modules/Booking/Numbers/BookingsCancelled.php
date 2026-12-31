<?php

declare(strict_types=1);

namespace App\Modules\Booking\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\RowTally;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use Illuminate\Support\Facades\DB;

/**
 * What was cancelled, on the day of the cancelling and not of the consult (plan-WP-24 decision 6). A call after an alert that was not held is
 * no cancellation of anybody: AlertCallsNotHeld counts those.
 */
final readonly class BookingsCancelled implements Number
{
    /**
     * Whose side it was. `doctor`: the doctor could not come, whoever pressed the button for them. `system`: nobody pressed anything, for
     * example because no doctor was free in time.
     */
    public const string BY = <<<'SQL'
        CASE WHEN b.refund_reason = 'doctor_unavailable' OR b.cancelled_by = (SELECT d.user_id FROM doctors d WHERE d.id = b.doctor_id) THEN 'doctor'
            WHEN b.cancelled_by IS NULL THEN 'system'
            WHEN EXISTS (SELECT 1 FROM users u WHERE u.id = b.cancelled_by AND u.account_kind = 'staff') THEN 'office'
            ELSE 'patient' END
        SQL;

    public function key(): string
    {
        return 'bookings_cancelled';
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
        return (new RowTally(DB::table('bookings as b')->where('b.status', 'cancelled')->whereRaw('NOT '.AlertCallsNotHeld::IS), 'b.cancelled_at',
            ['by' => self::BY, 'field' => 'b.speciality_id', 'doctor' => 'b.doctor_id', 'mode' => 'b.mode', 'kind' => 'b.kind']))->of($span, $by, $only);
    }
}
