<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * What every signed-in admin page needs besides its own props (plan-WP-09 step 4, lead change L-1): the step-up
 * prompt `{url, method, minutes}` that opens the step-up dialog when a write answers `step_up_required`, and the
 * auth problem `{code, minutes, triesLeft}` a failed step-up flashed. Both null for anyone not signed in on the
 * admin surface. Foundation binds the real reader; unbound, both props are null (R9: Core uses no module).
 */
interface AdminSurfacePrompts
{
    /** @return array{url: string, method: 'pin'|'totp', minutes: int}|null */
    public function stepUp(Request $request): ?array;

    /** @return array{url: string, method: 'pin'|'totp', minutes: int} the same for a page of another surface, for the signed-in person */
    public function stepUpOf(User $user): array;

    /** @return array{code: string, minutes: int|null, triesLeft: int|null}|null the flashed problem, shown once */
    public function problem(Request $request): ?array;
}
