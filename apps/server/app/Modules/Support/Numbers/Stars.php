<?php

declare(strict_types=1);

namespace App\Modules\Support\Numbers;

use App\Core\Reports\Number;
use App\Core\Reports\RowTally;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use Illuminate\Support\Facades\DB;

/** The stars of the reviews that were approved, on the day of the approval, as on the page of the doctor (DoctorPortal\Support\DayNumbers). */
final readonly class Stars implements Number
{
    /** What is added up; null: the reviews themselves. */
    public const array KINDS = ['reviews_with_stars' => null, 'stars_given' => 'r.rating'];

    /** @param  key-of<self::KINDS>  $kind */
    public function __construct(private string $kind) {}

    public function key(): string
    {
        return $this->kind;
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
        $reviews = DB::table('reviews as r')->join('consults as c', 'c.id', '=', 'r.consult_id')->whereNotNull('r.rating')->where('r.status', 'approved');

        return (new RowTally($reviews, 'r.moderated_at', ['doctor' => 'c.doctor_id'], self::KINDS[$this->kind]))->of($span, $by, $only);
    }
}
