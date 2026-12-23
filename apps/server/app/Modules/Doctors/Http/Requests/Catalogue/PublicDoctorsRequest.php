<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Catalogue;

use App\Core\Directory\DoctorFilters;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\InvalidListQuery;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * What GET /api/v1/doctors is asked (spec/05 1.5, plan-WP-11 decision 48): `filter[q|speciality|language|sex|mode|fee_min|
 * fee_max|available_from]`, `sort` (`soonest`, `fee`, `name`), `limit` 1 to 48, `cursor`. Anything else is a 422 that names
 * the field. A cursor that can not be read is no mistake: it gives the first page.
 */
final readonly class PublicDoctorsRequest
{
    private const array FILTERS = [
        'q' => '/\A[^\x00-\x1F\x7F]{2,60}\z/u',
        'speciality' => '/\A[a-z0-9-]{1,80}\z/',
        'language' => '/\A[a-z]{2,3}\z/',
        'sex' => '/\A(female|male)\z/',
        'mode' => '/\A(video|audio)\z/',
        'fee_min' => '/\A\d{1,9}\z/',
        'fee_max' => '/\A\d{1,9}\z/',
        'available_from' => '/\A\d{4}-\d\d-\d\d\z/',
    ];

    private const array SORTS = ['soonest' => 'free', 'fee' => 'fee', 'name' => 'name'];

    /** @param  'free'|'fee'|'name'  $sort */
    private function __construct(
        public DoctorFilters $filters,
        public ?string $mode,
        public string $sort,
        public int $limit,
        public ?string $cursor,
    ) {}

    /** @throws InvalidListQuery */
    public static function from(Request $request, Clock $clock): self
    {
        $given = self::filters($request->query('filter', []));
        $number = fn (string $name): ?int => isset($given[$name]) ? (int) $given[$name] : null;
        if (($number('fee_min') ?? 0) > ($number('fee_max') ?? PHP_INT_MAX)) {
            throw InvalidListQuery::filter('fee_max', 'The highest fee can not be below the lowest one.');
        }
        $sort = $request->query('sort', 'soonest');
        $limit = $request->query('limit', '20');
        $cursor = $request->query('cursor');

        return new self(
            new DoctorFilters($given['q'] ?? null, $given['speciality'] ?? null, $given['language'] ?? null, $given['sex'] ?? null,
                $number('fee_min'), $number('fee_max'), self::day($given['available_from'] ?? null, $clock)),
            $given['mode'] ?? null,
            is_string($sort) && isset(self::SORTS[$sort]) ? self::SORTS[$sort] : throw InvalidListQuery::field('sort', 'Sort by one of: '.implode(', ', array_keys(self::SORTS)).'.'),
            is_string($limit) && preg_match('/\A[1-9]\d?\z/', $limit) === 1 && (int) $limit <= PublicDoctorDirectory::MAX_LIMIT
                ? (int) $limit : throw InvalidListQuery::field('limit', 'The limit is a whole number from 1 to '.PublicDoctorDirectory::MAX_LIMIT.'.'),
            is_string($cursor) ? $cursor : null,
        );
    }

    /** @return array<string, string> */
    private static function filters(mixed $given): array
    {
        if (! is_array($given)) {
            throw InvalidListQuery::field('filter', 'Send filters as filter[name]=value.');
        }
        $errors = [];
        $good = [];
        foreach ($given as $name => $value) {
            $pattern = self::FILTERS[$name] ?? null;
            if ($pattern === null) {
                // The name is not repeated when it is not plain text: the answer is JSON.
                $errors[preg_match('/\A[a-z_]{1,40}\z/', (string) $name) === 1 ? "filter.{$name}" : 'filter'][] = 'This list has no such filter.';
            } elseif (! is_string($value) || preg_match($pattern, $value = trim($value)) !== 1) {
                $errors["filter.{$name}"][] = 'This value can not be used here.';
            } else {
                $good[$name] = $value;
            }
        }

        return $errors === [] ? $good : throw new InvalidListQuery($errors);
    }

    private static function day(?string $day, Clock $clock): ?CarbonImmutable
    {
        if ($day === null) {
            return null;
        }
        try {
            $start = DhakaTime::dayStart($day);
        } catch (InvalidArgumentException) {
            throw InvalidListQuery::filter('available_from', 'This is not a day.');
        }

        return $day >= DhakaTime::date($clock->now()) ? $start : throw InvalidListQuery::filter('available_from', 'Ask for today or a later day.');
    }
}
