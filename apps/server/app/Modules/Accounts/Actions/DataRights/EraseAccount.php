<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\Erasure\AccountDeletedText;
use App\Modules\Accounts\Support\Erasure\ErasedRecord;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Foundation\Actions\TombstoneLogin;
use Illuminate\Support\Str;
use LogicException;

/**
 * Erases a person with a login (plan-WP-08 decision 33), inside the transaction and under the locks of RunDeletion: the
 * record first (ErasedRecord), then the login by ONE call of TombstoneLogin, so an erased `users` row has one shape whoever
 * erases. This is the only code that makes a run that names a person (RulesTest). It fills the outcome of the request;
 * RunDeletion saves it with `done`.
 */
final class EraseAccount
{
    public function __construct(
        private readonly ErasedRecord $record,
        private readonly TombstoneLogin $login,
        private readonly AccountDeletedText $text,
    ) {}

    public function handle(DataRightsRequest $request): void
    {
        $person = $this->record->personFor($request);
        if ($person->user_id === null) {
            throw new LogicException('a person without a login is erased by EraseDependant');
        }
        $user = User::query()->findOrFail($person->user_id);
        // Read before the login is emptied: afterwards nothing here knows the number.
        $phone = is_string($user->phone_enc) ? $user->phone_enc : null;

        $run = new ErasureRun(ErasureLog::TRIGGER, ErasureLog::RULE, $request->id, (string) Str::uuid7(), $person->id);
        $this->record->erase($request, $person, new ErasureContext($run, $person->id, $user->id));
        $this->login->handle($user, $run);
        $this->text->sendAfterCommit($phone, (string) $user->locale);
    }
}
