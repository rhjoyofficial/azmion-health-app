<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;

/**
 * `foundation.security` (plan-WP-08 decisions 30 and 31): the login of the person, if they have one: its number, since
 * when, the devices it is signed in on and its number changes. Never a PIN, a token, a hash, an address of a device or
 * the security log. ExportDataJob asks this section only when the login itself asked for the export: a family manager
 * does not get the devices or the number of someone else's login (decision 48 gives them no such field).
 */
final class SecuritySection implements PersonDataSection
{
    public const string KEY = 'foundation.security';

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['users', 'user_roles', 'device_sessions', 'phone_change_requests'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $userId = Person::query()->whereKey($personId)->value('user_id');
        $user = is_string($userId) ? User::query()->find($userId) : null;
        if ($user !== null) {
            $part->line('phone', is_string($user->phone_enc) ? $user->phone_enc : null)
                ->line('account_since', SectionPart::day($user->created_at));
            $roles = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_id', $user->id)->whereNull('ur.revoked_at')
                ->orderBy('r.code')->distinct()->get(['r.code', 'r.name_bn', 'r.name_en']);
            $part->line('roles', ...array_map(fn (object $role): string => "{$role->name_bn} ({$role->name_en})", $roles->all()));
            $devices = DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->orderBy('created_at')->orderBy('id')
                ->get(['device_name', 'platform', 'app', 'created_at', 'last_seen_at']);
            foreach ($devices as $device) {
                $part->line('device', (string) ($device->device_name ?? $device->platform), (string) $device->app, SectionPart::word('since'), SectionPart::day($device->created_at),
                    $device->last_seen_at === null ? null : SectionPart::word('last_seen'), SectionPart::day($device->last_seen_at));
            }
            $changes = DB::table('phone_change_requests')->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->get(['status', 'created_at', 'completed_at']);
            foreach ($changes as $change) {
                $part->line('phone_change', SectionPart::word('status.'.$change->status), SectionPart::day($change->created_at), SectionPart::day($change->completed_at));
            }
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        throw SectionPart::notBuilt(self::KEY);
    }
}
