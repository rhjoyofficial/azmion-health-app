<?php

declare(strict_types=1);

namespace App\Modules\Admin\Reports;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/** Reads the rows and the sums of a report as they stood at one moment (plan-WP-24 decision 8), and changes nothing. */
final readonly class OneMoment
{
    public function __construct(private Clock $clock) {}

    /**
     * @template T
     *
     * @param  Closure(CarbonImmutable): T  $read  gets the moment
     * @param  int  $seconds  the longest one question may take
     * @return T
     */
    public function read(Closure $read, int $seconds): mixed
    {
        return DB::transaction(function () use ($read, $seconds): mixed {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                DB::statement('SET LOCAL statement_timeout = '.($seconds * 1000));
            }

            return $read($this->clock->now());
        });
    }
}
