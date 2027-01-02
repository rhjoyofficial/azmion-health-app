<?php

declare(strict_types=1);

namespace App\Modules\Admin\Retention;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\DeletionLines;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\IncidentRetentionDoor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/** An incident with its lines, its years after it was closed. One that is open, or was opened again, never goes. Who the patient is and who reported it: a legal hold on either keeps it. */
final readonly class OldIncidents implements RetentionRule
{
    public const string KEY = 'admin.incidents';

    private const string MOMENT = 'old.closed_at';

    private const string WHICH = "old.status = 'closed'";

    private const string PERSON = 'old.person_id';

    private const string LOGIN = 'old.reported_by';

    private RetentionRows $rows;

    public function __construct(private HeldPeople $people, private IncidentRetentionDoor $door)
    {
        $this->rows = new RetentionRows($people, 'incidents', self::MOMENT, person: self::PERSON, login: self::LOGIN, which: self::WHICH);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.incidents.years';
    }

    public function stage(): RetentionStage
    {
        return RetentionStage::Contact;
    }

    public function isBraked(): bool
    {
        return true;
    }

    public function count(RetentionTerm $term): RetentionCount
    {
        return $this->rows->count($term);
    }

    public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit): RetentionSwept
    {
        $ids = $this->due($term)->when($after !== null, static fn (Builder $rest) => $rest->where('old.id', '>', $after))->orderBy('old.id')->limit($limit)->pluck('old.id')->map(strval(...))->all();
        $gone = 0;
        foreach ($ids as $id) {
            try {
                $gone += DB::transaction(fn (): int => $this->end($id, $term, $run), 2);
            } catch (Throwable $failed) {
                report($failed);
            }
        }

        return new RetentionSwept($gone, 0, $ids === [] ? null : $ids[array_key_last($ids)]);
    }

    private function due(RetentionTerm $term): Builder
    {
        return DB::table('incidents as old')->where(self::MOMENT, '<', $term->beforeSql())->whereRaw(self::WHICH)->whereRaw("NOT {$this->people->sql(self::PERSON, self::LOGIN)}");
    }

    /** Asked again behind the lock of its people, which a new hold takes too. */
    private function end(string $id, RetentionTerm $term, ErasureRun $run): int
    {
        $of = Incident::query()->whereKey($id)->first(['id', 'person_id', 'reported_by']);
        if ($of === null) {
            return 0;
        }
        $this->people->lock($of->person_id === null ? [] : [$of->person_id], [$of->reported_by]);
        if (! $this->due($term)->where('old.id', $id)->exists() || ! $this->door->end($id)) {
            return 0;
        }
        DeletionLines::write($run, 'incidents', [$id => $of->person_id], $term->now);

        return 1;
    }

    public function finish(RetentionTerm $term): void {}
}
