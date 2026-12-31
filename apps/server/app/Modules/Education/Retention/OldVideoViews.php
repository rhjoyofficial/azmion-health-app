<?php

declare(strict_types=1);

namespace App\Modules\Education\Retention;

use App\Core\Database\Partitions;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;

/** Who saw a health video and when; the numbers of the day stay (plan-WP-23). A month without a row goes too. */
final readonly class OldVideoViews implements RetentionRule
{
    public const string KEY = 'education.video_views';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people, private Partitions $partitions)
    {
        $this->rows = new RetentionRows($people, 'health_video_events', 'old.occurred_at', login: 'old.user_id', door: 'dorodi.video_events_retention', isListed: false);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.video_events.days';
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
        $this->partitions->dropEmptyBefore('health_video_events', $term->before);
    }
}
