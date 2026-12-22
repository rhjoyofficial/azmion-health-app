<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\AccountInvitation;
use SensitiveParameter;

/**
 * An invitation just made, with the code the inviter passes on by voice (plan-WP-08 decision 14). The code exists here
 * and on the inviter's next page only: never log, store or audit this object.
 */
final readonly class IssuedInvitation
{
    public function __construct(public AccountInvitation $invitation, #[SensitiveParameter] public string $code) {}

    /** @return array<string, string> what a dump shows */
    public function __debugInfo(): array
    {
        return ['invitation' => $this->invitation->id, 'code' => '******'];
    }
}
