<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Models\User;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TwoStepForcer;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * The admin narrowed `two_step.roles_may_disable` (plan-WP-07 decision 20, R11; FL-04 step 7, spec/08 2.10): every
 * user with two-step off who now holds a role off the list (or no role) gets it back on, with the audit row and the
 * notice "Two-step is on, required by your role"; `users.two_factor_required` follows the list for everyone holding
 * a role. Queued by TwoStepListChanged at once and at the change's effective time, and run daily by the scheduler.
 * Idempotent: a second run finds nothing to do. One transaction per user, under its row lock.
 */
final class TwoStepRoleGuardJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> seconds between the tries (spec/01 section 7) */
    public array $backoff = [60, 300, 900];

    public function handle(TwoStepRoles $roles, TwoStepForcer $forcer, SecondStepLock $lock): void
    {
        $list = $roles->mayDisableList();

        $candidates = DB::table('users')
            ->where(function ($query) use ($list): void {
                // Two-step off with a role off the list or no role, or a two_factor_required flag that disagrees.
                $query->whereIn('users.id', DB::table('user_two_factor')->where('enabled', false)->select('user_id'))
                    ->orWhere(function ($flag) use ($list): void {
                        $flag->where('users.two_factor_required', false)->whereExists(
                            $this->offListRole($list),
                        );
                    })
                    ->orWhere(function ($flag) use ($list): void {
                        $flag->where('users.two_factor_required', true)
                            ->whereExists(DB::table('user_roles')->whereColumn('user_roles.user_id', 'users.id')->whereNull('user_roles.revoked_at'))
                            ->whereNotExists($this->offListRole($list));
                    });
            })
            ->orderBy('users.id')
            ->pluck('users.id');

        foreach ($candidates as $id) {
            DB::transaction(function () use ($id, $forcer, $lock): void {
                $lock->lockUser((string) $id);
                $forcer->apply(User::query()->findOrFail((string) $id));
            }, 2);
        }
    }

    /** @param list<string> $list */
    private function offListRole(array $list): Builder
    {
        return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereColumn('user_roles.user_id', 'users.id')
            ->whereNull('user_roles.revoked_at')
            ->when($list !== [], fn ($query) => $query->whereNotIn('roles.code', $list));
    }
}
