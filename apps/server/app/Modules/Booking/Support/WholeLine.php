<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Http\InvalidListQuery;
use App\Modules\Booking\Models\QueueEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Everybody who is still in the line of "a doctor now", in the order in which they are served: who stands first, then who came first.
 * The page after this one is named by its last row, so a patient who leaves meanwhile moves nobody twice onto the screen.
 */
final class WholeLine
{
    public const int ROWS = 20;

    /**
     * One row more than a page holds: it says whether there is a next one.
     *
     * @return Builder<QueueEntry>
     */
    public static function query(?string $cursor = null): Builder
    {
        // Two halves, because each has an index of its own and the finished ones, which are nearly all rows, are in neither.
        $live = "(SELECT * FROM queue_entries WHERE status IN ('waiting','offered') UNION ALL SELECT * FROM queue_entries WHERE status = 'assigned') AS queue_entries";
        $after = $cursor === null || $cursor === '' ? null : self::read($cursor);

        return QueueEntry::query()->from(DB::raw($live))
            ->when($after !== null, fn (Builder $query): Builder => $query->whereRaw('(priority < ? OR (priority = ? AND (entered_at, id) > (?::timestamptz, ?::uuid)))',
                [$after[0], $after[0], $after[1], $after[2]]))
            ->orderByDesc('priority')->orderBy('entered_at')->orderBy('id')->limit(self::ROWS + 1);
    }

    /** The name of the page after this row. */
    public static function after(QueueEntry $last): string
    {
        $json = (string) json_encode([$last->priority, PatientLine::text($last->entered_at), $last->id]);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     *
     * @throws InvalidListQuery
     */
    private static function read(string $cursor): array
    {
        try {
            $parts = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true, 3, JSON_THROW_ON_ERROR);
            if (is_array($parts) && array_is_list($parts) && count($parts) === 3 && is_int($parts[0]) && abs($parts[0]) < 1000
                && is_string($parts[1]) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/', $parts[1]) === 1 && Str::isUuid($parts[2])) {
                return [$parts[0], PatientLine::text(CarbonImmutable::parse($parts[1])), (string) $parts[2]];
            }
        } catch (Throwable) {
        }

        throw InvalidListQuery::field('cursor', 'This is not a page of the line.');
    }
}
