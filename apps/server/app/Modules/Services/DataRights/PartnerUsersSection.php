<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\DeletionLines;
use App\Core\DataRights\UserDataSection;
use App\Core\Time\Clock;
use App\Modules\Services\Models\PartnerUser;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `partners.users` (plan-WP-22, "Data rights"): for which partner a login works or worked. It has no person, so this is a user section: the
 * runs of WP-08 never call it, the end of a former login does (plan-WP-25 decision 12). The rows say who of a partner touched an order and stay for
 * `retention.operations.years`; the place of a login that works elsewhere now goes by Retention\OldPartnerPlaces.
 */
final class PartnerUsersSection implements UserDataSection
{
    public const string KEY = 'partners.users';

    public function __construct(private readonly Clock $clock) {}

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
        // Together with the login: when its number is gone, nobody finds the hold of a patient with the same number any more.
        $gone = DB::table('partner_users')->where('user_id', $userId)->pluck('id')->map(strval(...))->all();
        DB::table('partner_users')->whereIn('id', $gone)->delete();
        DeletionLines::write($run, 'partner_users', array_fill_keys($gone, null), $this->clock->now());
    }
}
