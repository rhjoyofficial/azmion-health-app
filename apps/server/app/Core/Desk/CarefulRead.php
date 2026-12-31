<?php

declare(strict_types=1);

namespace App\Core\Desk;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/** One of many reads for one page: when it fails or takes too long, that one is missing and the page stands (plan-WP-24 decision 5). */
final class CarefulRead
{
    private const int MOST_MS = 2000;

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return array{0: bool, 1: T|null} was it read, and what
     */
    public static function of(Closure $read): array
    {
        try {
            return [true, DB::transaction(static function () use ($read): mixed {
                DB::statement('SET LOCAL statement_timeout = '.self::MOST_MS);
                $value = $read();
                // Inside a transaction of somebody else the limit would stay for what comes after.
                DB::statement('SET LOCAL statement_timeout TO DEFAULT');

                return $value;
            })];
        } catch (Throwable $e) {
            report($e);

            return [false, null];
        }
    }
}
