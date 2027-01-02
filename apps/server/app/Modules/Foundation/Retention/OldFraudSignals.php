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

/** A sign of misuse, its years after it was last seen or decided, whichever is later. One that nobody has decided stays: somebody has to look at it first. */
final readonly class OldFraudSignals implements RetentionRule
{
    public const string KEY = 'foundation.fraud_signals';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people)
    {
        $this->rows = new RetentionRows($people, 'fraud_signals', 'greatest(old.last_at, old.reviewed_at)', which: "old.status <> 'open'",
            person: "(CASE WHEN old.subject_type IN ('person', 'persons') THEN old.subject_id END)", login: "(CASE WHEN old.subject_type IN ('user', 'users') THEN old.subject_id END)");
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.fraud_signals.years';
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
        return $this->rows->sweep($term, $run, $after, $limit);
    }

    public function finish(RetentionTerm $term): void {}
}
