<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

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

    /** @return bool false: a legal hold stands in the way */
    public function eraseAgain(string $userId, ErasureRun $run): bool
    {
        return DB::transaction(function () use ($userId, $run): bool {
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if ((bool) DB::scalar('SELECT '.$this->held->sql('line.person', 'line.login').' FROM (SELECT NULL::uuid AS person, ?::uuid AS login) line', [$userId])) {
                return false;
            }
            $this->login->handle($user, $run);

            return true;
        });
    }
}
