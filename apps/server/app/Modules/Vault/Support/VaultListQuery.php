<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use DateTimeImmutable;
use Illuminate\Http\Request;

/** What the lists of the vault share (plan-WP-18 decision 21): 20 rows a page, never more than 50, and no sort of the client's choice. */
final class VaultListQuery
{
    public const int ROWS = 20;

    public const int MAX_ROWS = 50;

    public static function from(Request $request): ListQuery
    {
        $limit = $request->query('limit');
        if (is_string($limit) && preg_match('/^[1-9][0-9]{0,8}$/', $limit) === 1 && (int) $limit > self::MAX_ROWS) {
            $request = $request->duplicate(['limit' => (string) self::MAX_ROWS] + $request->query->all());
        }

        return ListQuery::from($request)->defaultLimit(self::ROWS);
    }

    /**
     * The page of a search that could not be used.
     *
     * @return Paginated<never>
     */
    public static function nothing(): Paginated
    {
        return new Paginated([], ['limit' => self::ROWS, 'has_more' => false, 'next_cursor' => null], ['next' => null]);
    }

    /** A day of a filter as `YYYY-MM-DD`. */
    public static function day(string $filter, string $value): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $day !== false && $day->format('Y-m-d') === $value ? $value : throw InvalidListQuery::filter($filter, 'Send a day as YYYY-MM-DD.');
    }
}
