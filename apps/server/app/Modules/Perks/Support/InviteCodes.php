<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Modules\Perks\Models\InviteCode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** The invite code of a login: eight characters that nobody mixes up on paper. It is made when somebody asks for it the first time. */
final class InviteCodes
{
    private const string LETTERS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const int LENGTH = 8;

    public static function of(string $userId): InviteCode
    {
        for ($try = 0; $try < 5; $try++) {
            $code = InviteCode::query()->where('user_id', $userId)->first();
            if ($code !== null) {
                return $code;
            }
            // Two requests at the same moment, or a code that somebody has: the next look finds the one or makes another.
            DB::insert('INSERT INTO invite_codes (user_id, code) VALUES (?, ?) ON CONFLICT DO NOTHING', [$userId, self::word()]);
        }

        return InviteCode::query()->where('user_id', $userId)->first() ?? throw new RuntimeException('no free invite code was found');
    }

    /** The login is gone: its code becomes one that nobody has seen. @return int 1, or 0 when it never had one */
    public static function replace(string $userId): int
    {
        return InviteCode::query()->where('user_id', $userId)->update(['code' => self::word()]);
    }

    private static function word(): string
    {
        $word = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $word .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }

        return $word;
    }
}
