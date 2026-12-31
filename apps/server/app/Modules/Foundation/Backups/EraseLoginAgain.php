<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\DataRights\AgainOutcome;
use App\Core\DataRights\ErasureRun;
use App\Core\People\Contracts\HeldPeople;
use App\Models\User;
use App\Modules\Foundation\Actions\TombstoneLogin;
use Illuminate\Support\Facades\DB;

/** A login that was emptied after the copy and whose person or application came after it too, so nobody else empties it (plan-WP-25 decision 14). */
final readonly class EraseLoginAgain
{
    public const string TYPE = 'users';

    public function __construct(private HeldPeople $held, private TombstoneLogin $login) {}

    public function eraseAgain(string $userId, ErasureRun $run): AgainOutcome
    {
        return DB::transaction(function () use ($userId, $run): AgainOutcome {
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            // As with an application (Doctors\Support\ErasureHold): the patient account with the same number may be the same human.
            if ((bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM users mine JOIN users same ON same.id = mine.id OR same.phone_hash = mine.phone_hash
                CROSS JOIN (SELECT NULL::uuid AS person) nobody WHERE mine.id = ? AND '.$this->held->sql('nobody.person', 'same.id').')', [$userId])) {
                return AgainOutcome::held();
            }
            $this->login->handle($user, $run);

            return AgainOutcome::buried();
        });
    }
}
