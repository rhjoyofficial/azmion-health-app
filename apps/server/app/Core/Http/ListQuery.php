<?php

declare(strict_types=1);

namespace App\Core\Http;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

/**
 * Reads ?filter[...], ?sort, ?limit, ?cursor and ?page of a list request (spec/05 1.5) and pages an
 * Eloquent query. Filters and sort fields come only from the endpoint's whitelist; anything else is a 422.
 *
 *   ListQuery::from($request)
 *       ->filters(['status' => 'status', 'from' => fn (Builder $q, string $v) => $q->where('created_at', '>=', $v)])
 *       ->sorts('created_at', 'scheduled_start')
 *       ->cursor(Booking::query()->visibleTo($user));
 *
 * Cursor mode (big lists) walks with a keyset on (sort column, id), so equal sort values never skip or
 * repeat a row; it needs an index on (column, id) and the sort columns must be NOT NULL.
 * Page mode (admin tables) adds page numbers and a total count.
 */
final class ListQuery
{
    private const string BAD_CURSOR = 'This cursor does not belong to this list or sort. Start again without it.';

    /** @var array<string, string|Closure(Builder<covariant Model>, string): mixed> */
    private array $filters = [];

    /** @var list<string> */
    private array $sorts = [];

    private string $defaultSort = '-created_at';

    private ?int $defaultLimit = null;

    private function __construct(private readonly Request $request) {}

    public static function from(Request $request): self
    {
        return new self($request);
    }

    /**
     * Allowed filters: name => column (equality) or a closure that narrows the query with the value.
     *
     * @param  array<string, string|Closure(Builder<covariant Model>, string): mixed>  $filters
     */
    public function filters(array $filters): self
    {
        $copy = clone $this;
        $copy->filters = $filters;

        return $copy;
    }

    /** Columns the client may sort by with ?sort=column or ?sort=-column. */
    public function sorts(string ...$columns): self
    {
        $copy = clone $this;
        $copy->sorts = array_values($columns);

        return $copy;
    }

    /**
     * The page size when the URL has no ?limit, for example `low_data.page_size` when the user
     * chose low data (plan-WP-06 R6 e). Still capped at core.pagination.max_size.
     */
    public function defaultLimit(int $limit): self
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('A default page size must be at least 1.');
        }

        $copy = clone $this;
        $copy->defaultLimit = $limit;

        return $copy;
    }

    /** Order used when the client sends no ?sort ("-" = newest first). Need not be client-sortable. */
    public function defaultSort(string $sort): self
    {
        $copy = clone $this;
        $copy->defaultSort = $sort;

        return $copy;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Paginated<TModel>
     */
    public function cursor(Builder $query): Paginated
    {
        if (($query->getQuery()->orders ?? []) !== []) {
            throw new LogicException('A list walked by cursor is sorted here alone: the cursor does not hold an order given before. Use defaultSort().');
        }

        [$column, $descending, $sortText] = $this->readSort();
        $limit = $this->readLimit();
        $cursor = $this->readCursor($sortText);
        $this->applyFilters($query);

        $model = $query->getModel();
        $sortColumn = $model->qualifyColumn($column);
        $idColumn = $model->getQualifiedKeyName();
        $direction = $descending ? 'desc' : 'asc';

        if ($cursor !== null) {
            // Row comparison (col, id) < (v, id): one index range scan, and ties on col are split by id.
            // The value goes in as text: PostgreSQL reads it as the column's own type, whatever the JSON carried.
            $query->whereRowValues([$sortColumn, $idColumn], $descending ? '<' : '>', [(string) $cursor['v'], $cursor['id']]);
        }

        $page = $query->orderBy($sortColumn, $direction)->orderBy($idColumn, $direction)->limit($limit + 1);
        $rows = $cursor === null ? $page->get() : $this->readAfterCursor($page);
        $hasMore = $rows->count() > $limit;
        $items = array_values($rows->take($limit)->all());
        $last = $items === [] ? null : $items[count($items) - 1];
        $next = $hasMore && $last !== null ? $this->encodeCursor($sortText, $last, $column) : null;

        return new Paginated(
            $items,
            ['limit' => $limit, 'has_more' => $hasMore, 'next_cursor' => $next],
            ['next' => $next === null ? null : $this->request->fullUrlWithQuery(['cursor' => $next])],
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Paginated<TModel>
     */
    public function pages(Builder $query): Paginated
    {
        [$column, $descending] = $this->readSort();
        $limit = $this->readLimit();
        $page = $this->readPositiveInt('page', 1);
        $this->applyFilters($query);

        $total = (clone $query)->count();
        $lastPage = max(1, intdiv($total + $limit - 1, $limit));
        $model = $query->getModel();
        $direction = $descending ? 'desc' : 'asc';

        $rows = $query
            ->orderBy($model->qualifyColumn($column), $direction)
            ->orderBy($model->getQualifiedKeyName(), $direction)
            ->forPage($page, $limit)
            ->get();

        $url = fn (int $to): string => $this->request->fullUrlWithQuery(['page' => $to]);

        return new Paginated(
            array_values($rows->all()),
            ['page' => $page, 'limit' => $limit, 'total' => $total, 'last_page' => $lastPage],
            [
                'first' => $url(1),
                'prev' => $page > 1 ? $url(min($page - 1, $lastPage)) : null,
                'next' => $page < $lastPage ? $url($page + 1) : null,
                'last' => $url($lastPage),
            ],
        );
    }

    /** @param Builder<covariant Model> $query */
    private function applyFilters(Builder $query): void
    {
        $given = $this->request->query('filter');
        if ($given === null) {
            return;
        }
        if (! is_array($given)) {
            throw InvalidListQuery::field('filter', 'Send filters as filter[name]=value.');
        }

        $errors = [];
        foreach ($given as $name => $value) {
            $name = (string) $name;
            if (! array_key_exists($name, $this->filters)) {
                $errors['filter.'.$name][] = "This list has no filter \"{$name}\".";
            } elseif (! is_string($value) || $value === '') {
                $errors['filter.'.$name][] = 'The filter needs one non-empty value.';
            }
        }
        if ($errors !== []) {
            throw new InvalidListQuery($errors);
        }

        /** @var array<string, string> $given */
        foreach ($given as $name => $value) {
            $filter = $this->filters[$name];
            if (is_string($filter)) {
                $query->where($query->getModel()->qualifyColumn($filter), $value);
            } else {
                // Grouped, so an orWhere inside the closure cannot escape the other conditions (scopes included).
                $query->where(function (Builder $nested) use ($filter, $value): void {
                    $filter($nested, $value);
                });
            }
        }
    }

    /** @return array{0: string, 1: bool, 2: string} column, descending, the sort as text */
    private function readSort(): array
    {
        $given = $this->request->query('sort');
        if ($given === null) {
            return [ltrim($this->defaultSort, '-'), str_starts_with($this->defaultSort, '-'), $this->defaultSort];
        }

        $column = is_string($given) ? ltrim($given, '-') : '';
        if (! is_string($given) || ! in_array($column, $this->sorts, true) || strlen($given) - strlen($column) > 1) {
            $allowed = $this->sorts === [] ? 'This list has no sort choices.' : 'Sort by one of: '.implode(', ', $this->sorts).'.';

            throw InvalidListQuery::field('sort', $allowed);
        }

        return [$column, str_starts_with($given, '-'), $given];
    }

    private function readLimit(): int
    {
        $max = (int) config('core.pagination.max_size');
        $limit = $this->readPositiveInt('limit', $this->defaultLimit ?? (int) config('core.pagination.default_size'));

        // A bigger ask is not an error: the list just stops at the ceiling (meta.limit tells the client).
        return min($limit, $max);
    }

    private function readPositiveInt(string $name, int $default): int
    {
        $given = $this->request->query($name);
        if ($given === null) {
            return $default;
        }
        if (! is_string($given) || preg_match('/^[1-9][0-9]{0,8}$/', $given) !== 1) {
            throw InvalidListQuery::field($name, "The {$name} must be a whole number of at least 1.");
        }

        return (int) $given;
    }

    /** @return array{v: int|string, id: string}|null */
    private function readCursor(string $sortText): ?array
    {
        $given = $this->request->query('cursor');
        if ($given === null) {
            return null;
        }

        $decoded = is_string($given) ? base64_decode(strtr($given, '-_', '+/'), true) : false;
        $data = $decoded === false ? null : json_decode($decoded, true);

        if (! is_array($data)
            || ($data['s'] ?? null) !== $sortText
            || ! is_string($data['id'] ?? null)
            || ! (is_string($data['v'] ?? null) || is_int($data['v'] ?? null))) {
            throw InvalidListQuery::field('cursor', self::BAD_CURSOR);
        }

        return ['v' => $data['v'], 'id' => $data['id']];
    }

    /**
     * The cursor is unsigned, so its value and id can be anything text can hold. PostgreSQL is the one judge of
     * "is this a time, a whole number, a uuid": a value it cannot read (SQLSTATE class 22, data exception) is a bad
     * cursor, a 422. The read runs in its own transaction, a savepoint when the caller already has one, because a
     * failed statement ends a PostgreSQL transaction and the caller's must stay usable.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $page
     * @return Collection<int, TModel>
     */
    private function readAfterCursor(Builder $page): Collection
    {
        try {
            return $page->getQuery()->getConnection()->transaction(fn (): Collection => $page->get());
        } catch (QueryException $e) {
            if (str_starts_with((string) $e->getCode(), '22')) {
                throw InvalidListQuery::field('cursor', self::BAD_CURSOR);
            }

            throw $e;
        }
    }

    private function encodeCursor(string $sortText, Model $last, string $column): string
    {
        // Raw database values: a formatted date would drop microseconds and skip rows.
        $value = $last->getRawOriginal($column);
        $id = $last->getRawOriginal($last->getKeyName());
        if (! (is_string($value) || is_int($value)) || ! is_string($id)) {
            throw new LogicException("Cursor sort column [{$column}] must be a NOT NULL text, time or whole-number column.");
        }

        $json = json_encode(['s' => $sortText, 'v' => $value, 'id' => $id], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
}
