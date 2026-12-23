<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\Erasure\ErasedRecord;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use Illuminate\Support\Str;
use LogicException;

/**
 * Erases a person without a login (plan-WP-08 decision 33), inside the transaction and under the locks of RunDeletion: the
 * same steps as EraseAccount without the login. Its run names no person, because only a run of EraseAccount may tombstone a
 * login; the log rows take the person from the context.
 */
final class EraseDependant
{
    public function __construct(private readonly ErasedRecord $record) {}

    public function handle(DataRightsRequest $request): void
    {
        $person = $this->record->personFor($request);
        if ($person->user_id !== null) {
            throw new LogicException('a person with a login is erased by EraseAccount');
        }

        $run = new ErasureRun(ErasureLog::TRIGGER, ErasureLog::RULE, $request->id, (string) Str::uuid7());
        $this->record->erase($request, $person, new ErasureContext($run, $person->id, null));
    }
}
