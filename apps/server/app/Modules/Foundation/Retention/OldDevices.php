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

/** A device after it was signed out for good, with the tokens and tickets that hang on it. What was signed on it keeps its number. */
final readonly class OldDevices implements RetentionRule
{
    public const string KEY = 'foundation.devices';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people)
    {
        $this->rows = new RetentionRows($people, 'device_sessions', 'old.revoked_at', login: 'old.user_id');
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.device_sessions.days_after_revoke';
    }

    public function stage(): RetentionStage
    {
        return RetentionStage::Login;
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
