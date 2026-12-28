<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Notify\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** How many notices of a login nobody has read. The bell asks it on every page, so it stops at MAX: no screen shows more than "99+". */
final class UnreadNotices
{
    public const int MAX = 100;

    public function count(User $reader): int
    {
        $some = Notification::query()->toBase()->selectRaw('1')->where('user_id', $reader->id)->whereNull('read_at')->limit(self::MAX);

        return DB::query()->fromSub($some, 'unread')->count();
    }
}
