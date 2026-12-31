<?php

declare(strict_types=1);

namespace App\Modules\AI\Broadcasting;

use App\Models\User;
use App\Modules\AI\Support\Helper\Talks;

/** Who may listen to a talk with the helper: whoever may open it, and that is one login. */
final readonly class HelperTalkChannel
{
    public function __construct(private Talks $talks) {}

    public function join(User $user, string $talk): bool
    {
        return $user->status === 'active' && $this->talks->isMine($user, $talk);
    }
}
