<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\ErasureRun;
use App\Modules\Doctors\Actions\Application\WithdrawApplication;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Support\ErasureDay;

/** An application that was erased after the copy (plan-WP-25 decision 14): it was due then, so its day is not asked again. The legal hold is. */
final readonly class EraseApplicationAgain implements ErasesAgain
{
    public function __construct(private EraseDoctorApplication $erase) {}

    public function type(): string
    {
        return 'doctors';
    }

    public function rules(): array
    {
        return [WithdrawApplication::RULE, ErasureDay::DRAFT_RULE, ErasureDay::REJECTED_RULE, ErasureDay::OVERRIDE_RULE];
    }

    public function eraseAgain(string $recordId, ErasureRun $run): bool
    {
        return $this->erase->handle($recordId, static fn (): ErasureRun => $run) !== ErasureOutcome::Kept;
    }
}
