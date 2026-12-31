<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Retention;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;

/** The log of the backups and restore drills. The last good one of each kind stays, however old: somebody has to see how old. */
final readonly class OldBackupRuns implements RetentionRule
{
    public const string KEY = 'foundation.backup_runs';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people)
    {
        $this->rows = new RetentionRows($people, 'backup_runs', 'old.started_at', isListed: false,
            which: "old.status <> 'running' AND EXISTS (SELECT 1 FROM backup_runs newer WHERE newer.kind = old.kind AND newer.status = 'ok' AND newer.started_at > old.started_at)");
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.backup_runs.days';
    }

    public function stage(): RetentionStage
    {
        return RetentionStage::Files;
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
        return $this->rows->sweep($term, $run, $after, $limit);
    }

    public function finish(RetentionTerm $term): void {}
}
