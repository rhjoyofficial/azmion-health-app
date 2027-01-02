<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;

/** The way to the health records, on the home page (PA-15, WP-26): only where the vault of this person opens for this login. */
final readonly class VaultHome implements HomePart
{
    public function __construct(private PersonGuard $guard) {}

    public function for(HomeAsk $ask): array
    {
        return [self::WAYS => fn (): array => $ask->viewer->can(VaultPermissions::READ) && $this->guard->basisOf($ask->viewer, $ask->personId, Scope::VaultAll) !== null
            ? ['records' => "/app/people/{$ask->personId}/vault"] : []];
    }
}
