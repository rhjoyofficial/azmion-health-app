<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Notify\Models\Notification;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The login has read these notices, or all of them (plan-WP-15 decision 16). Only its own: an id of somebody else changes nothing,
 * and nobody is told. The first time stays: a second press, a second tab and a late answer change nothing.
 *
 * One statement. It takes the rows oldest first, so two tabs that mark the same ones wait for each other and never lock each other
 * out, and it looks again after the wait.
 */
final class MarkNoticesRead
{
    public function __construct(private readonly Clock $clock) {}

    /** @param  list<string>  $ids */
    public function these(User $reader, array $ids): void
    {
        $this->mark($reader, 'id = ANY (?::uuid[])', '{'.implode(',', $ids).'}');
    }

    /** All up to this moment: the one at which the page was made, so that nobody loses a notice they have not seen. */
    public function all(User $reader, ?CarbonImmutable $upTo = null): void
    {
        $this->mark($reader, 'created_at <= ?::timestamptz', ($upTo ?? $this->clock->now())->utc()->format(Notification::TIME_FORMAT));
    }

    private function mark(User $reader, string $which, string $value): void
    {
        $now = $this->clock->now()->format(Notification::TIME_FORMAT);
        DB::update(<<<SQL
            WITH mine AS (
                SELECT id, created_at FROM notifications WHERE user_id = ? AND read_at IS NULL AND {$which}
                ORDER BY created_at, id FOR UPDATE
            )
            UPDATE notifications AS notice SET read_at = ?, updated_at = ? FROM mine
            WHERE notice.id = mine.id AND notice.created_at = mine.created_at
            SQL, [$reader->id, $value, $now, $now]);
    }
}
