<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\StillSignedIn;
use Illuminate\Auth\AuthenticationException;

/** Fail closed: without the real answer nobody gives anything away. */
final class NobodySignedIn implements StillSignedIn
{
    public function assert(string $userId): void
    {
        throw new AuthenticationException;
    }
}
