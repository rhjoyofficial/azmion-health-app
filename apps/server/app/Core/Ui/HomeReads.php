<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Time\Clock;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;

/**
 * The access log of the home page. The open page asks again by itself every few seconds, and a line for each question would bury the log:
 * what this login was shown in this session is written once an hour. The server alone remembers it, and nothing that a browser sends
 * (a header that says "I only ask again") saves a line. What is new on the page gets its line at once.
 */
final readonly class HomeReads
{
    private const string KEY = 'home.reads';

    private const int MINUTES = 60;

    public function __construct(private AccessLogger $log, private Clock $clock) {}

    /**
     * Called when the part of the page is ready: a part that fails shows nothing, and then nothing may count as written.
     *
     * @param  list<Model>  $subjects
     */
    public function write(HomeAsk $ask, array $subjects, AccessBasis $basis): void
    {
        $session = request()->hasSession() ? request()->session() : null;
        $now = $this->clock->now()->getTimestamp();
        $written = $this->written($session, $now);
        $name = static fn (Model $subject): string => implode(' ', [$ask->viewer->id, $ask->personId, $basis->value, $subject->getTable(), $subject->getKey()]);
        $new = array_values(array_filter($subjects, static fn (Model $subject): bool => ! isset($written[$name($subject)])));
        if ($new === []) {
            return;
        }
        $this->log->logMany(array_map(static fn (Model $subject): array => ['person' => $ask->personId, 'subject' => $subject], $new), $basis);
        $session?->put(self::KEY, [...$written, ...array_fill_keys(array_map($name, $new), $now)]);
    }

    /** @return array<string, int> when each line was written, without those that are over */
    private function written(?Session $session, int $now): array
    {
        $kept = $session?->get(self::KEY);

        return is_array($kept) ? array_filter($kept, static fn (mixed $at): bool => is_int($at) && $at > $now - self::MINUTES * 60) : [];
    }
}
