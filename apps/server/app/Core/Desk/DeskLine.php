<?php

declare(strict_types=1);

namespace App\Core\Desk;

use Carbon\CarbonImmutable;

/** So many things of one kind wait for somebody (plan-WP-24 decision 5). It only points: the work is done on the page behind it. */
final readonly class DeskLine
{
    /**
     * @param  bool  $hasMore  the count stopped here
     * @param  CarbonImmutable  $since  of the oldest: since when it waits, or with $isDue the date it was due
     * @param  int  $late  how many of them are late
     * @param  string|null  $url  the page that shows exactly these; null: it is done elsewhere
     */
    public function __construct(public int $count, public bool $hasMore, public CarbonImmutable $since, public bool $isDue, public int $late, public ?string $url) {}
}
