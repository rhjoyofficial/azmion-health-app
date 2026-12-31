<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\Models\DeviceSession;

/** Is a login signed in on any device, so that somebody can read a notice in the app? */
final class OpenDevices
{
    public function any(string $userId): bool
    {
        return DeviceSession::query()->where('user_id', $userId)->whereNull('revoked_at')->whereNull('ended_at')->exists();
    }
}
