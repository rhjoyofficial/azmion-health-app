<?php

declare(strict_types=1);

namespace App\Modules\Calls\Retention;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;

/** Who looked at a recording, after the years of the recordings (CARRY-OVER of WP-16b). A hold of the patient of that call keeps the line, and so does one of the person who looked. */
final readonly class OldRecordingViews implements RetentionRule
{
    public const string KEY = 'calls.recording_views';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people)
    {
        $this->rows = new RetentionRows($people, 'recording_access_logs', 'old.started_at', login: 'old.user_id', door: 'dorodi.recording_log_retention',
            person: '(SELECT held_consult.person_id FROM recordings seen JOIN consults held_consult ON held_consult.id = seen.consult_id WHERE seen.id = old.recording_id)');
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return 'retention.recordings.years';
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
