<?php

declare(strict_types=1);

namespace App\Modules\Calls\Retention;

use App\Core\Database\Partitions;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;

/** The numbers of the line, a row for each minute of a call. The hold of the patient of that call counts. A month without a row goes too. */
final readonly class OldCallQuality implements RetentionRule
{
    public const string KEY = 'calls.quality';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people, private Partitions $partitions)
    {
        $this->rows = new RetentionRows($people, 'call_quality_stats', 'old.minute', isListed: false,
            person: '(SELECT held_consult.person_id FROM consults held_consult WHERE held_consult.id = old.consult_id)');
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.call_quality.days';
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

    public function finish(RetentionTerm $term): void
    {
        $this->partitions->dropEmptyBefore('call_quality_stats', $term->before);
    }
}
