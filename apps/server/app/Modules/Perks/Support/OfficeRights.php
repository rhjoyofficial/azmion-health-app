<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Who may do what with coupons and steps (spec/03 M14: an admin manages, finance only looks). Finance holds the key of these pages too, so a
 * change asks for the key of whoever may change our settings on top.
 */
final class OfficeRights
{
    public const string LOOK = 'perks.settings.manage';

    /** Both, for every change. */
    public const array CHANGE = [self::LOOK, 'settings.edit'];

    public static function may(User $user): bool
    {
        return Gate::forUser($user)->check(self::CHANGE);
    }

    /** @throws AuthorizationException */
    public static function change(User $user): void
    {
        foreach (self::CHANGE as $key) {
            Gate::forUser($user)->authorize($key);
        }
    }
}
