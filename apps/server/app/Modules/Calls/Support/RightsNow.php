<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\LiveKit\CallRights;

/**
 * What everybody in a room may do now (plan-WP-16 decision 8). One rule for the token, for "Start", for the gate and for every look
 * that sets wrong rights right again:
 *
 *   nobody has pressed "Start", or one side is missing     nothing: whoever waits alone sends nothing
 *   "Start" pressed and both sides there                   send, not hear
 *   the gate is open                                       send and hear
 */
final class RightsNow
{
    public static function of(CallSession $session, Consult $consult, bool $bothThere): CallRights
    {
        $isOpen = $session->gate_opened_at !== null;

        return new CallRights($isOpen || ($session->started_at !== null && $bothThere), $isOpen, $consult->mode === 'video');
    }
}
