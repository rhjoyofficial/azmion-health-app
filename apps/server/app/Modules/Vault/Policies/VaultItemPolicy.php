<?php

declare(strict_types=1);

namespace App\Modules\Vault\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ApprovedDoctor;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Auth\Access\Response;

/**
 * A vault item in the hands of a doctor (plan-WP-18 decision 42, RL-01). The patient's own side does not come here: it
 * asks VaultAccess. Every no is a 404.
 */
final class VaultItemPolicy extends BasePolicy
{
    public const string KEY = VaultPermissions::READ;

    public function __construct(private readonly PrivacyFilter $privacy) {}

    /**
     * An approved doctor, an item that is still there and not hidden from them, and a reason: this item shared with them
     * now, a consult (WP-16 binds the answer) or an emergency (WP-19 binds it).
     */
    public function viewAsDoctor(User $user, VaultItem $item): Response
    {
        $allowed = $user->can(self::KEY)
            && $item->status === 'active'
            && ApprovedDoctor::idOf($user) !== null
            && ($this->hasShare($user, $item->person_id, Scope::VaultItem->value, $item->id)
                || $this->hasConsultWith($user, $item->person_id)
                || $this->isEmergencyAccess($user, $item->person_id))
            && ! $this->privacy->hides($user, $item->person_id, HiddenItemType::VaultItem->value, $item->id);

        return $allowed ? Response::allow() : $this->notFound();
    }
}
