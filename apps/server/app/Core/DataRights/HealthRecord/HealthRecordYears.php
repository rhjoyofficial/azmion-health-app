<?php

declare(strict_types=1);

namespace App\Core\DataRights\HealthRecord;

use App\Core\DataRights\PersonDataMap;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * When the years of a health record are over (spec/03 section 9, "Clinical record"; plan-WP-12 decision 48; plan-WP-25 decision 7). One
 * clock for the whole record.
 *
 * It starts at the last thing the person, the family or a doctor did with it: a new entry, a change, a look. A look of the office, a
 * sign-in and a job of ours do not count. An entry is a row of any table to which the person-data map gives this rule, so a module
 * that comes later counts from the day its row stands in the map; everything else the modules say themselves (UsesHealthRecord).
 *
 * For a child it starts at the 18th birthday when that is later. Only an erased person has no birth date (a rule of the table); the
 * erasure leaves `of_age_on` for one who was a child then.
 *
 * While something is open (an order, a consult, a complaint, money) the record is never over, however old it is.
 */
final class HealthRecordYears
{
    public const string RULE = 'retention.health_records.years_after_last_activity';

    /** No signed word goes sooner, whatever the setting says. The database holds the same five years (health_record_may_end). */
    public const int LEAST_YEARS = 5;

    /** The day somebody comes of age, by law and not by a setting: `accounts.own_account_age` says something else. */
    public const int OF_AGE = 18;

    /**
     * What the person put in the vault can go at their own wish, so the map gives papers, values and the timeline another rule
     * (plan-WP-18 decision 52); adding one is an entry all the same.
     */
    private const array ALSO = ['vault_items.person_id', 'observations.person_id', 'timeline_entries.person_id'];

    /** Who looked, and is not the office or a partner. */
    private const array LOOKS = ["access_logs looks WHERE looks.person_id = persons.id AND looks.role NOT IN ('ADM', 'ML', 'FIN', 'OPS', 'CE', 'APR', 'PU')", 'looks.occurred_at'];

    /** The start of the day somebody comes of age, in Dhaka; null for an erased person who was of age. */
    private const string OF_AGE_AT = "coalesce(persons.of_age_on, (persons.birth_date + interval '18 years')::date)::timestamp AT TIME ZONE 'Asia/Dhaka'";

    /** @param  list<UsesHealthRecord>  $modules */
    public function __construct(private readonly PersonDataMap $map, private readonly SettingsService $settings, private readonly Clock $clock, private readonly array $modules) {}

    public function years(): int
    {
        return $this->settings->int('retention.health_records.years_after_last_activity');
    }

    /** The day this birth date comes of age when that is still to come: all an erasure keeps of it. */
    public static function comesOfAge(?CarbonImmutable $birth, CarbonImmutable $now): ?string
    {
        $day = $birth?->addYears(self::OF_AGE)->format('Y-m-d');

        return $day !== null && $day > DhakaTime::date($now) ? $day : null;
    }

    /** The moment the years of this person end, if nothing is open then; null when there is nothing in the record. */
    public function endFor(string $personId): ?CarbonImmutable
    {
        $newest = DB::table('persons')->where('id', $personId)->selectRaw('('.self::OF_AGE_AT.')::text AS of_age_at');
        foreach ($this->entries() as $index => [$table, $column, $moment]) {
            $newest->selectSub(self::of($table, $column)->selectRaw("max({$moment})"), "entry_{$index}");
        }
        foreach ($this->uses() as $index => [$from, $moment]) {
            $newest->selectSub(DB::query()->selectRaw("max({$moment})")->fromRaw($from), "use_{$index}");
        }
        $moments = (array) $newest->first();
        $isEmpty = array_filter(array_filter($moments, static fn (string $name): bool => str_starts_with($name, 'entry_'), ARRAY_FILTER_USE_KEY)) === [];
        $moments = array_map(static fn (string $at): CarbonImmutable => CarbonImmutable::parse($at)->utc(), array_filter($moments, is_string(...)));

        return $isEmpty || $moments === [] ? null : max($moments)->addYearsNoOverflow($this->years());
    }

    public function isOver(string $personId): bool
    {
        return $this->over(DB::table('persons')->where('persons.id', $personId))->exists();
    }

    /**
     * The people whose years are over now, or at the moment a run took as its own.
     *
     * @param  Builder  $people  rows of `persons`
     */
    public function over(Builder $people, ?CarbonImmutable $before = null): Builder
    {
        $end = ($before ?? $this->clock->now()->subYearsNoOverflow($this->years()))->utc()->format('Y-m-d H:i:s.uP');
        $people->whereRaw('coalesce('.self::OF_AGE_AT.' <= ?, TRUE)', [$end]);
        foreach ($this->entries() as [$table, $column, $moment]) {
            $people->whereNotExists(self::of($table, $column)->selectRaw('1')->whereRaw("{$moment} > ?", [$end]));
        }
        foreach ($this->uses() as [$from, $moment]) {
            $people->whereRaw("NOT EXISTS (SELECT 1 FROM {$from} AND {$moment} > ?)", [$end]);
        }
        foreach ($this->modules as $module) {
            foreach ($module->open() as $open) {
                $people->whereRaw("NOT EXISTS (SELECT 1 FROM {$open})");
            }
        }

        return $people;
    }

    /** The rows of this table that belong to the person of the outer question: by the person, else by the login. */
    private static function of(string $table, string $column): Builder
    {
        return DB::table($table)->whereColumn("{$table}.{$column}", str_ends_with($column, 'user_id') ? 'persons.user_id' : 'persons.id');
    }

    /** @return list<array{literal-string, literal-string}> */
    private function uses(): array
    {
        return array_merge([self::LOOKS], ...array_map(static fn (UsesHealthRecord $module): array => $module->uses(), $this->modules));
    }

    /** @return list<array{string, string, literal-string}> table, the column that names the person, the moment of an entry */
    private function entries(): array
    {
        $entries = [];
        foreach ($this->map->rows() as $name => $row) {
            [$table, $column] = explode('.', $name, 2);
            if (($row['erase'] === 'keep_until_retention:'.self::RULE || in_array($name, self::ALSO, true)) && preg_match('/(person|user)_id\z/', $column) === 1) {
                $entries[] = [$table, $column, $table === 'bookings' ? 'greatest(created_at, scheduled_start)' : 'created_at'];
            }
        }

        return $entries;
    }
}
