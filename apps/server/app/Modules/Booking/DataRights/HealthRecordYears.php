<?php

declare(strict_types=1);

namespace App\Modules\Booking\DataRights;

use App\Core\DataRights\PersonDataMap;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * When the years of a health record are over (spec/03 section 9, "Clinical record"; plan-WP-12 decision 48).
 *
 * The clock starts at the last activity of that person: the newest entry in the health record of the person, not a sign-in. An
 * entry is a row of any table to which the person-data map gives this retention rule (a booking, a consult, a paper, a value, a
 * prescription, a chat), so a module that comes later counts from the day its row stands in the map. A booking counts at the time
 * of its consult when that is later than the day it was made.
 */
final class HealthRecordYears
{
    public const string RULE = 'retention.health_records.years_after_last_activity';

    /**
     * What the person put in the vault can go at their own wish, so the map gives papers, values and the timeline another rule
     * (plan-WP-18 decision 52); adding one is an entry all the same.
     */
    private const array ALSO = ['vault_items.person_id', 'observations.person_id', 'timeline_entries.person_id'];

    public function __construct(private readonly PersonDataMap $map, private readonly SettingsService $settings, private readonly Clock $clock) {}

    public function years(): int
    {
        return $this->settings->int('retention.health_records.years_after_last_activity');
    }

    /** The moment the years of this person end; null when there is nothing in the record. */
    public function endFor(string $personId): ?CarbonImmutable
    {
        $newest = DB::table('persons')->where('id', $personId);
        foreach ($this->entries() as $index => [$table, $column, $moment]) {
            $newest->selectSub(self::of($table, $column)->selectRaw("max({$moment})"), "entry_{$index}");
        }
        $moments = array_filter((array) $newest->first(), is_string(...));

        return $moments === [] ? null : max(array_map(fn (string $at): CarbonImmutable => CarbonImmutable::parse($at)->utc(), $moments))->addYearsNoOverflow($this->years());
    }

    /**
     * The people whose years are over now.
     *
     * @param  Builder  $people  rows of `persons`
     */
    public function over(Builder $people): Builder
    {
        $end = $this->clock->now()->subYearsNoOverflow($this->years())->format('Y-m-d H:i:s.uP');
        foreach ($this->entries() as [$table, $column, $moment]) {
            $people->whereNotExists(self::of($table, $column)->selectRaw('1')->whereRaw("{$moment} > ?", [$end]));
        }

        return $people;
    }

    /** The rows of this table that belong to the person of the outer question: by the person, else by the login. */
    private static function of(string $table, string $column): Builder
    {
        return DB::table($table)->whereColumn("{$table}.{$column}", str_ends_with($column, 'user_id') ? 'persons.user_id' : 'persons.id');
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
