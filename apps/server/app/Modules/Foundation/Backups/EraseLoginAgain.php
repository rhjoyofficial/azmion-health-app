<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\DataRights\AgainOutcome;
use App\Core\DataRights\ErasureRun;
use App\Core\People\Contracts\HeldPeople;
use App\Models\User;
use App\Modules\Foundation\Actions\EraseFormerLogin;
use App\Modules\Foundation\Actions\TombstoneLogin;
use App\Modules\Foundation\Retention\FormerLogins;
use Illuminate\Support\Facades\DB;

/** A login that was emptied after the copy and whose person or application came after it too, so nobody else empties it (plan-WP-25 decision 14). */
final readonly class EraseLoginAgain
{
    public const string TYPE = 'users';

    public function __construct(private HeldPeople $held, private TombstoneLogin $login, private EraseFormerLogin $former) {}

    public function eraseAgain(string $userId, ErasureRun $run): AgainOutcome
    {
        return DB::transaction(function () use ($userId, $run): AgainOutcome {
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if (DB::table('users as mine')->where('mine.id', $userId)->whereRaw($this->held->sql('NULL::uuid', 'mine.id'))->exists()) {
                return AgainOutcome::held();
            }
            if ($run->ruleKey === FormerLogins::SETTING) {
                // With the name and what else the modules keep: the nightly rule looks for logins, and this one is emptied now.
                $this->former->handle($user, $run);

                return AgainOutcome::buried();
            }
            $this->login->handle($user, $run);

            return AgainOutcome::buried();
        });
    }

    /**
     * What went with a login the first time and stays with it when it stays, as the lines name it. A night takes many logins in one run.
     *
     * @return array<string, list<string>> table => ids
     */
    public function hangsOn(string $userId): array
    {
        $ids = static fn (string $table, string $column): array => array_values(DB::table($table)->where($column, $userId)->pluck('id')->map(strval(...))->all());

        return [
            'staff_profiles' => [$userId], 'staff_approvals' => $ids('staff_approvals', 'target_user_id'), 'auth_tickets' => $ids('auth_tickets', 'user_id'),
            'device_sessions' => $ids('device_sessions', 'user_id'), 'message_logs' => $ids('message_logs', 'user_id'),
        ];
    }
}
