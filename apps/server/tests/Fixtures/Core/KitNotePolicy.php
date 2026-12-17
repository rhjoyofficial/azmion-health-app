<?php

declare(strict_types=1);

namespace Tests\Fixtures\Core;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Test-only policy: the way a module policy is meant to use BasePolicy. */
final class KitNotePolicy extends BasePolicy
{
    public function view(User $user, KitNote $note): bool|Response
    {
        if ($note->owner_id === $user->id
            || $this->actingFor($user, $note->person_id, 'vault_all')
            || $this->hasConsultWith($user, $note->person_id)
            || $this->hasShare($user, $note->person_id, 'vault_item', $note->id)
            || $this->isEmergencyAccess($user, $note->person_id)) {
            return true;
        }

        return $this->notFound();
    }

    public function update(User $user, KitNote $note): bool
    {
        return $note->owner_id === $user->id;
    }

    protected function refuseEarly(User $user, string $ability): bool
    {
        return $user->email === 'locked@example.test';
    }
}
