<?php

declare(strict_types=1);

namespace App\Modules\Calls\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\RowTally;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use Illuminate\Support\Facades\DB;

/**
 * The consults that were brought to an end, and how long people waited and talked in them (plan-WP-24 decision 2): a consult belongs to the
 * day its call ended, once it is closed with a prescription or without one that was not needed. The page of a doctor counts the same way
 * (DoctorPortal\Support\DayNumbers); ConsultNumbersTest holds the two together.
 */
final readonly class ConsultNumber implements Number
{
    /** What is added up; null: the consults themselves. Never less than nothing: a doctor may begin before the time. */
    public const array KINDS = [
        'consults_done' => null,
        'wait_seconds' => 'round(greatest(0, extract(epoch FROM c.started_at - coalesce(q.entered_at, b.scheduled_start))))',
        'call_seconds' => 'round(extract(epoch FROM c.ended_at - c.started_at))',
    ];

    /** @param  key-of<self::KINDS>  $kind */
    public function __construct(private string $kind) {}

    public function key(): string
    {
        return $this->kind;
    }

    public function unit(): Unit
    {
        return $this->kind === 'consults_done' ? Unit::Count : Unit::Seconds;
    }

    public function isKept(): bool
    {
        return true;
    }

    public function of(Span $span, array $by = [], array $only = []): array
    {
        $consults = DB::table('consults as c')->join('bookings as b', 'b.id', '=', 'c.booking_id')->leftJoin('queue_entries as q', 'q.booking_id', '=', 'c.booking_id')
            ->where('c.status', 'closed')->whereIn('c.close_kind', ['signed', 'no_prescription']);

        return (new RowTally($consults, 'c.ended_at', ['field' => 'b.speciality_id', 'doctor' => 'c.doctor_id', 'mode' => 'c.mode', 'kind' => 'b.kind'], self::KINDS[$this->kind]))
            ->of($span, $by, $only);
    }
}
