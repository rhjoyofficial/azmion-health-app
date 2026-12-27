<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** Who is asked again when a message leaves (plan-WP-15 decision 9): is this login still one of them? */
enum Circle: string
{
    /** The login itself; only whether it is closed. */
    case Login = 'login';

    /** The person, the managers of the family and the caregivers who hold the bookings. */
    case Side = 'side';

    /** The same with the right to see the payments. */
    case SidePayments = 'side_payments';

    /** The login that paid. */
    case Payer = 'payer';

    /** The circle of a dangerous value. */
    case Critical = 'critical';

    /** A number that is no login: the old one, an invited one, the one kept from an erased login. */
    case Number = 'number';

    /** Nobody is asked: the message is for the login or the number itself. */
    public function asksNobody(): bool
    {
        return $this === self::Login || $this === self::Number;
    }

    public function isAboutAPerson(): bool
    {
        return in_array($this, [self::Side, self::SidePayments, self::Critical], true);
    }
}
