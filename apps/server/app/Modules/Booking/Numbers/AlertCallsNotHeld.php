<?php

declare(strict_types=1);

namespace App\Modules\Booking\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\RowTally;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use Illuminate\Support\Facades\DB;

/**
 * Calls after a dangerous value that did not take place, for example because the doctor reached the patient by phone (plan-WP-19 decision 21).
 * The booking of such a call ends as `cancelled` by the doctor who had the alert, and that says nothing against the doctor.
 */
final readonly class AlertCallsNotHeld implements Number
{
    /** Among the cancelled bookings, written `b`. */
    public const string IS = "(b.kind = 'alert_followup')";

    public function key(): string
    {
        return 'alert_calls_not_held';
    }

    public function unit(): Unit
    {
        return Unit::Count;
    }

    /** Only the report of the consults asks for it. */
    public function isKept(): bool
    {
        return false;
    }

    public function of(Span $span, array $by = [], array $only = []): array
    {
        return (new RowTally(DB::table('bookings as b')->where('b.status', 'cancelled')->whereRaw(self::IS), 'b.cancelled_at',
            ['field' => 'b.speciality_id', 'doctor' => 'b.doctor_id', 'mode' => 'b.mode', 'kind' => 'b.kind']))->of($span, $by, $only);
    }
}
