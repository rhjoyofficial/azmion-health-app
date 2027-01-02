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
use Illuminate\Support\Facades\DB;

/** What the minute check of the services wrote. Every night a thirtieth of the table goes, so it has no brake; it leads to nobody. */
final readonly class OldServiceChecks implements RetentionRule
{
    public const string KEY = 'foundation.service_checks';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people)
    {
        $this->rows = new RetentionRows($people, 'service_checks', 'old.checked_at', isListed: false);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.service_checks.days';
    }

    public function stage(): RetentionStage
    {
        return RetentionStage::Files;
    }

    public function isBraked(): bool
    {
        return false;
    }

    public function count(RetentionTerm $term): RetentionCount
    {
        return $this->rows->count($term);
    }

    public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit): RetentionSwept
    {
        return $this->rows->sweep($term, $run, $after, $limit);
    }

    /** An alarm that is over stays as long as the looks it was made of; who was told goes with it. */
    public function finish(RetentionTerm $term): void
    {
        DB::table('service_alarms')->where('ended_at', '<', $term->beforeSql())->delete();
    }
}
