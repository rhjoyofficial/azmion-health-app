<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Support\Facades\DB;

/**
 * The only code that grants or revokes the patient-side roles FAD and CG (plan-WP-08 decision 4, review R6, R21).
 * FAD: an active holder or adult of at least one group with at least one other active member (a parent with a child
 * is a family adult; a holder alone with a pending invitation is not yet). CG: the caregiver of at least one active link
 * whose valid_until is NULL or in the future. PAT is sign-up's (WP-07) and never touched here.
 *
 * The user row lock comes first (the no-op UPDATE GrantRole also takes), then the count, then the grant or revoke,
 * all in one transaction: a count followed by a write outside the lock could leave a link without its role. Every
 * Action that changes a membership or a link calls handle() last for each user it touched; the two hourly jobs call
 * repair() for every patient-kind user whose roles and counts disagree.
 */
final class SyncPatientSideRoles
{
    private const string WANTS_FAD = <<<'SQL'
        EXISTS (
            SELECT 1 FROM family_members m
            JOIN persons p ON p.id = m.person_id
            WHERE p.user_id = u.id AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL
              AND EXISTS (
                  SELECT 1 FROM family_members o
                  WHERE o.family_group_id = m.family_group_id AND o.id <> m.id AND o.left_at IS NULL
              )
        )
        SQL;

    private const string WANTS_CG = <<<'SQL'
        EXISTS (
            SELECT 1 FROM caregiver_links l
            WHERE l.caregiver_user_id = u.id AND l.status = 'active' AND (l.valid_until IS NULL OR l.valid_until > ?)
        )
        SQL;

    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly GrantRole $grant,
        private readonly RevokeRole $revoke,
        private readonly Clock $clock,
    ) {}

    public function handle(User $user): void
    {
        if ($user->account_kind !== 'patient') {
            return;
        }

        DB::transaction(function () use ($user): void {
            $this->lock->lockUser($user->id);
            $now = $this->now();
            $row = DB::selectOne(
                'SELECT '.self::WANTS_FAD.' AS fad, '.self::WANTS_CG.' AS cg, '.self::held('FAD').' AS has_fad, '
                .self::held('CG').' AS has_cg FROM users u WHERE u.id = ?',
                [$now, $user->id],
            );
            if ($row === null) {
                return;
            }
            foreach (['FAD' => [(bool) $row->fad, (bool) $row->has_fad], 'CG' => [(bool) $row->cg, (bool) $row->has_cg]] as $code => [$wants, $holds]) {
                if ($wants && ! $holds) {
                    $this->grant->handle($user, $code);
                } elseif (! $wants && $holds) {
                    $this->revoke->handle($user, $code);
                }
            }
        }, 2);
    }

    /**
     * Every patient-kind user whose FAD or CG disagrees with the counts, in id order.
     *
     * @return list<string>
     */
    public function mismatchedUserIds(): array
    {
        /** @var list<string> $ids */
        $ids = array_map(fn (object $row): string => (string) data_get($row, 'id'), DB::select(
            'SELECT u.id FROM users u WHERE u.account_kind = \'patient\' AND (('.self::WANTS_FAD.') <> ('.self::held('FAD').')'
            .' OR ('.self::WANTS_CG.') <> ('.self::held('CG').')) ORDER BY u.id',
            [$this->now()],
        ));

        return $ids;
    }

    /** Syncs every mismatched user (the hourly repair, decision 15); returns how many were synced. */
    public function repair(): int
    {
        $ids = $this->mismatchedUserIds();
        foreach ($ids as $id) {
            $this->handle(User::query()->findOrFail($id));
        }

        return count($ids);
    }

    private static function held(string $code): string
    {
        return "EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND ur.revoked_at IS NULL AND r.code = '{$code}')";
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s.uP');
    }
}
