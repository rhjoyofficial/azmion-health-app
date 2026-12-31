<?php

declare(strict_types=1);

namespace App\Core\DataRights\HealthRecord;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ends the health records whose years are over (plan-WP-25 decision 7): whole, one person at a time, each in a transaction of its own.
 * It counts people and not rows. One that cannot be ended holds up nobody else and is tried again the next night.
 *
 * Under the lock of the person everything is asked once more: whoever places a hold, books or adds a paper meets us at that row.
 */
final readonly class HealthRecordRule implements RetentionRule
{
    public const string KEY = 'core.health_record';

    private const string DOOR = 'dorodi.health_record_retention';

    /** @param  list<HealthRecordPart>  $parts */
    public function __construct(private HealthRecordYears $years, private HeldPeople $held, private array $parts) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return HealthRecordYears::RULE;
    }

    public function stage(): RetentionStage
    {
        return RetentionStage::HealthRecord;
    }

    public function isBraked(): bool
    {
        return true;
    }

    public function count(RetentionTerm $term): RetentionCount
    {
        $row = $this->due($term)->selectRaw("count(*) AS past, count(*) FILTER (WHERE {$this->isHeld()}) AS held")->first();
        $held = (int) data_get($row, 'held');

        return new RetentionCount((int) data_get($row, 'past') - $held, $held, $this->withRecord(DB::table('persons'))->count());
    }

    public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit): RetentionSwept
    {
        $people = $this->due($term)->whereRaw("NOT {$this->isHeld()}")->when($after !== null, static fn (Builder $rest) => $rest->where('persons.id', '>', $after))
            ->orderBy('persons.id')->limit($limit)->pluck('persons.id')->map(strval(...))->all();
        $ended = $files = 0;
        foreach ($people as $personId) {
            try {
                $ending = DB::transaction(fn (): ?HealthRecordEnding => $this->end($personId, $term, $run), 2);
                $ended += $ending === null ? 0 : 1;
                $files += $ending?->files() ?? 0;
            } catch (Throwable $failed) {
                report($failed);
            }
        }

        return new RetentionSwept($ended, $files, $people === [] ? null : $people[array_key_last($people)]);
    }

    /** The files go after the records, those of tonight and those the storage refused before. */
    public function finish(RetentionTerm $term): void
    {
        rescue(static fn () => DeleteEndedFilesJob::dispatch());
    }

    private function end(string $personId, RetentionTerm $term, ErasureRun $run): ?HealthRecordEnding
    {
        self::lockPerson($personId);
        if ($this->due($term)->where('persons.id', $personId)->whereRaw("NOT {$this->isHeld()}")->doesntExist()) {
            return null;
        }
        $ending = new HealthRecordEnding($personId, $term->now, $run);
        // Rows that name each other in a circle go in one transaction: whether they fit is asked below.
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        DB::select('SELECT set_config(?, ?, true)', [self::DOOR, 'on']);
        foreach ($this->inOrder() as $part) {
            $part->end($ending);
        }
        DB::select('SELECT set_config(?, ?, true)', [self::DOOR, '']);
        // Here and not at the commit: a failure then would belong to nobody.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        return $ending;
    }

    /**
     * FOR UPDATE waits for every entry of this person that is on its way, and lets none begin: a key to a person holds the row just a little.
     * The write makes a hold of the same second stop us at the stricter levels too.
     */
    public static function lockPerson(string $personId): void
    {
        DB::select('SELECT 1 FROM persons WHERE id = ? FOR UPDATE', [$personId]);
        DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
    }

    /** People whose years are over, with nothing open and something left. Nobody can have such a record who is here for a shorter time. */
    private function due(RetentionTerm $term): Builder
    {
        return $this->withRecord($this->years->over(DB::table('persons')->where('persons.created_at', '<', $term->beforeSql()), $term->before));
    }

    private function withRecord(Builder $people): Builder
    {
        return $people->where(function (Builder $some): void {
            foreach ($this->parts as $part) {
                foreach ($part->rows() as $rows) {
                    $some->orWhereRaw("EXISTS (SELECT 1 FROM {$rows})");
                }
            }
        });
    }

    /** @return literal-string */
    private function isHeld(): string
    {
        return $this->held->sql('persons.id', 'persons.user_id');
    }

    /** @return list<HealthRecordPart> */
    private function inOrder(): array
    {
        $parts = $this->parts;
        usort($parts, static fn (HealthRecordPart $one, HealthRecordPart $other): int => $one->order() <=> $other->order());

        return $parts;
    }
}
