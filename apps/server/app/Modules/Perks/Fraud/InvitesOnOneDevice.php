<?php

declare(strict_types=1);

namespace App\Modules\Perks\Fraud;

use App\Modules\Foundation\Fraud\DeviceLogins;
use Illuminate\Support\Facades\DB;

/** Who took an invite on a device, and who invited them: an invite keeps its mark also when no session of the device is left. */
final class InvitesOnOneDevice implements DeviceLogins
{
    public function loginsOn(string $hash): array
    {
        /** @var list<object{login: string}> $rows */
        $rows = DB::select("SELECT DISTINCT one.login FROM invite_redemptions r JOIN invite_codes c ON c.id = r.invite_code_id
            CROSS JOIN LATERAL (VALUES (r.invitee_user_id), (c.user_id)) AS one(login)
            WHERE r.device_fingerprint_hash = decode(?, 'hex') ORDER BY one.login", [bin2hex($hash)]);

        return array_column($rows, 'login');
    }
}
