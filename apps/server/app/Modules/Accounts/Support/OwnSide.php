<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;

/**
 * Does somebody stand on the side of this person, with any login that has the same phone number (PersonAccess::isFamilyOf)? One human may have
 * a login of the office or of a doctor beside the one of a patient. For whatever nobody may decide or open for their own side.
 */
final readonly class OwnSide
{
    public function __construct(private PersonAccess $access) {}

    /** Ask after PersonGuard::hold(): it makes a new link wait, and it forgets what was read before. */
    public function is(User $user, string $personId): bool
    {
        return User::query()->whereKey($user->id)
            ->orWhere(static fn ($same) => $same->whereNotNull('phone_hash')->whereRaw('phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)', [$user->id]))
            ->orderBy('id')->get()->contains(fn (User $login): bool => $this->access->isFamilyOf($login, $personId));
    }
}
