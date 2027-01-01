<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\PersonDataRegistry;
use App\Models\User;

/**
 * The end of a login of staff or of a partner who left long ago (plan-WP-25 decision 12): each module empties what it keeps about it, and the
 * login itself goes last, because the number in it is asked for before. One that still has a role or a place is refused by its module.
 * The caller has the transaction and the locks.
 */
final readonly class EraseFormerLogin
{
    public function __construct(private PersonDataRegistry $registry, private TombstoneLogin $login) {}

    public function handle(User $user, ErasureRun $run): void
    {
        foreach ($this->registry->userSections() as $section) {
            $section->eraseForUser($user->id, $run);
        }
        $this->login->handle($user, $run);
    }
}
