<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use LogicException;

/**
 * The steps of the one sign-in state machine (plan-WP-07 decision 26, R10, R14): every surface walks the same table.
 * `code -> (choose_account) -> (sign_up_consent -> sign_up_details) | second_step -> gates -> signed_in`. A gate is
 * one of set_pin, enrol, consent, pin_reset_required (decision 23 order); a step not in the table is refused, so no
 * gate can be skipped by opening another URL. The gate of a switched-off account (`switched_off`, plan-WP-08 decision 51)
 * comes first of all and follows ONLY the second step: a known device that skipped the PIN never reaches it.
 */
enum SignInStep: string
{
    case Code = 'code';
    case ChooseAccount = 'choose_account';
    case SignUpConsent = 'sign_up_consent';
    case SignUpDetails = 'sign_up_details';
    case SecondStep = 'second_step';
    case GateSwitchedOff = 'switched_off';
    case GateSetPin = 'set_pin';
    case GateEnrol = 'enrol';
    case GateConsent = 'consent';
    case GatePinReset = 'pin_reset_required';
    case SignedIn = 'signed_in';

    /** The explicit transition table (decision 26): from => every step that may follow. */
    private const array NEXT = [
        'code' => ['choose_account', 'sign_up_consent', 'second_step', 'set_pin', 'enrol', 'consent', 'pin_reset_required', 'signed_in'],
        'choose_account' => ['second_step', 'set_pin', 'enrol', 'consent', 'pin_reset_required', 'signed_in'],
        'sign_up_consent' => ['sign_up_details'],
        'sign_up_details' => ['signed_in'],
        'second_step' => ['switched_off', 'set_pin', 'enrol', 'consent', 'pin_reset_required', 'signed_in'],
        'switched_off' => ['set_pin', 'enrol', 'consent', 'pin_reset_required', 'signed_in'],
        'set_pin' => ['enrol', 'consent', 'signed_in'],
        'enrol' => ['consent', 'signed_in'],
        'consent' => ['signed_in'],
        'pin_reset_required' => [],
        'signed_in' => [],
    ];

    public function mayGoTo(self $next): bool
    {
        return in_array($next->value, self::NEXT[$this->value], true);
    }

    /** @throws LogicException a transition outside the table: a bug, never a user error */
    public function to(self $next): self
    {
        if (! $this->mayGoTo($next)) {
            throw new LogicException("sign-in step {$this->value} cannot go to {$next->value}");
        }

        return $next;
    }

    public function isGate(): bool
    {
        return in_array($this, [self::GateSwitchedOff, self::GateSetPin, self::GateEnrol, self::GateConsent, self::GatePinReset], true);
    }
}
