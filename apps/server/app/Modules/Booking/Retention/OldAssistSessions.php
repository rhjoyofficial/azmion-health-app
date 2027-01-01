<?php

declare(strict_types=1);

namespace App\Modules\Booking\Retention;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;

/** When a health worker helped a patient: the session goes the years of operations after it ended. One that is open never goes. */
final readonly class OldAssistSessions implements RetentionRule
{
    public const string KEY = 'booking.assist_sessions';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people)
    {
        $this->rows = new RetentionRows($people, 'assist_sessions', 'old.closed_at', person: 'old.person_id', login: 'old.health_worker_user_id');
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.operations.years';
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
