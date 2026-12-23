<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/**
 * What an auth ticket carries between two steps (plan-WP-07 decision 9, R12, R13; the `auth_tickets.kind` values).
 * Life per kind: a second step or PIN reset lives `otp.valid_minutes` (it follows a code); a sign-up or phone move
 * lives `auth.ticket_minutes`, renewed on each finished step up to `auth.ticket_max_minutes` from its start (the gate
 * steps renew a second-step ticket the same way); the "this was not me" freeze link lives 72 hours (spec/03 6.4).
 */
enum TicketKind: string
{
    case SignUp = 'sign_up';
    case SecondStep = 'second_step';
    case PinReset = 'pin_reset';
    case PhoneChange = 'phone_change';
    case Freeze = 'freeze';
    // plan-WP-08 decision 37: the old owner's objection link (one login, 14 days) and the guest number move (no login).
    case MoveObjection = 'move_objection';
    case PhoneMove = 'phone_move';

    /** spec/03 6.4 states 72 hours; fixed in code until a CR adds a setting (plan-WP-07 CR list). */
    public const int FREEZE_HOURS = 72;

    /**
     * The objection link stops a number move as long as its request can still be approved (review RW8D2, M-3): the request
     * closes itself after as many days (Accounts MoveWait::OPEN_DAYS), and the link is judged by the request.
     */
    public const int OBJECTION_DAYS = 14;

    /** A sign-up and a guest number move have no login; every other kind belongs to one (auth_tickets_user_check). */
    public function needsUser(): bool
    {
        return $this !== self::SignUp && $this !== self::PhoneMove;
    }

    /** Multi-step flows whose ticket is renewed per finished step, up to the cap (R13). */
    public function renewable(): bool
    {
        return in_array($this, [self::SignUp, self::PhoneChange, self::SecondStep], true);
    }
}
