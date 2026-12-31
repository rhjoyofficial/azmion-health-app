<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\UserDataSection;
use App\Modules\Services\Models\PartnerUser;
use RuntimeException;

/**
 * `partners.users` (plan-WP-22, "Data rights"): for which partner a login works or worked. It has no person, so this is a user section: the
 * runs of WP-08 never call it, the retention sweep of WP-25 will. The rows say who of a partner touched an order and stay for
 * `retention.operations.years`; that sweep takes them away after it.
 */
final class PartnerUsersSection implements UserDataSection
{
    public const string KEY = 'partners.users';

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['partner_users'];
    }

    public function exportForUser(string $userId): array
    {
        $rows = PartnerUser::query()->where('user_id', $userId)->with('partner')->orderBy('created_at')->orderBy('id')->get();

        return $rows->isEmpty() ? [] : ['partners' => $rows->map(static fn (PartnerUser $row): array => [
            'partner' => $row->partner?->name, 'role' => $row->role,
            'created_at' => $row->created_at->utc()->toIso8601ZuluString(), 'revoked_at' => $row->revoked_at?->utc()->toIso8601ZuluString(),
        ])->all()];
    }

    public function eraseForUser(string $userId, ErasureRun $run): void
    {
        if (PartnerUser::query()->where('user_id', $userId)->whereNull('revoked_at')->exists()) {
            throw new RuntimeException('a login that still works for a partner cannot be erased: take it away from the partner first');
        }
    }
}
