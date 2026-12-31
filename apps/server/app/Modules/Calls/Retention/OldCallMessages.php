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
use App\Modules\Booking\DataRights\HealthRecordYears;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What was written beside the call, when the years of the health record of that patient are over (spec/03 9.1): counted from the newest entry in the record, not from the message. A paper that was sent there belongs to the vault and stays with it. */
final readonly class OldCallMessages implements RetentionRule
{
    public const string KEY = 'calls.messages';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people, private HealthRecordYears $years)
    {
        $this->rows = new RetentionRows($people, 'call_messages', 'old.sent_at', door: 'dorodi.call_messages_retention',
            person: '(SELECT held_consult.person_id FROM consults held_consult WHERE held_consult.id = old.consult_id)');
    }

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
        return $this->rows->count($term, $this->people());
    }

    public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit): RetentionSwept
    {
        return $this->rows->sweep($term, $run, $after, $limit, $this->people());
    }

    public function finish(RetentionTerm $term): void {}

    /** Whose years are over. */
    private function people(): Builder
    {
        return $this->years->over(DB::table('persons'))->select('persons.id');
    }
}
