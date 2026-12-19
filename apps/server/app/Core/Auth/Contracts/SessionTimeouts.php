<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use Illuminate\Http\Request;

/**
 * The idle limit of the signed-in web session, for the session timeout dialog (plan-WP-07 decision 27, AD-02 /
 * DC-32): the `SessionTimeoutProps` page prop `{idleMinutes, warnBeforeSeconds, keepaliveUrl, signOutUrl}`, or null
 * for a guest. Foundation binds the real limits (smallest staff limit over the user's roles, or the patient web
 * limit); unbound, no prop is shared (R9: Core uses no module).
 */
interface SessionTimeouts
{
    /** @return array{idleMinutes: int, warnBeforeSeconds: int, keepaliveUrl: string, signOutUrl: string}|null */
    public function for(Request $request): ?array;
}
