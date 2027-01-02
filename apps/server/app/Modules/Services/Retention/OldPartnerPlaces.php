<?php

declare(strict_types=1);

namespace App\Modules\Services\Retention;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;

/** For which partner a login worked: the line goes the years of operations after that place ended, also when the login works elsewhere now. */
final readonly class OldPartnerPlaces implements RetentionRule
{
    public const string KEY = 'services.partner_places';

    private RetentionRows $rows;

    public function __construct(HeldPeople $people)
    {
        $this->rows = new RetentionRows($people, 'partner_users', 'old.revoked_at', login: 'old.user_id');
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
