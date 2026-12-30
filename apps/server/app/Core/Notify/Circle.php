<?php

declare(strict_types=1);

namespace App\Core\Notify;

use LogicException;

/** Who is asked again when a message leaves (plan-WP-15 decision 9): is this login still one of them? */
enum Circle: string
{
    /** The login itself; only whether it is closed. */
    case Login = 'login';

    /** The person, the managers of the family and the caregivers who hold the bookings. */
    case Side = 'side';

    /** The same with the right to see the payments. */
    case SidePayments = 'side_payments';

    /** The person, the managers of the family and the caregivers who hold the prescriptions, without anybody this one is hidden from. */
    case SidePrescriptions = 'side_prescriptions';

    /** The same, without anybody who may not see the hidden prescription that a private note speaks of. */
    case SideHiddenItem = 'side_hidden_item';

    /** The login that paid. */
    case Payer = 'payer';

    /** The circle of a dangerous value. */
    case Critical = 'critical';

    /** A number that is no login: the old one, an invited one, the one kept from an erased login. */
    case Number = 'number';

    /**
     * The circle of a message, or a fault: news of a person never goes out with nobody to ask because somebody forgot to say whom.
     *
     * @param  self|null  $circle  null: the login itself, and only when the message names no person
     *
     * @throws LogicException
     */
    public static function checked(?self $circle, ?string $personId, ?MessageAbout $about): self
    {
        return match (true) {
            $circle === null && $personId !== null => throw new LogicException('a message about a person names its circle'),
            $circle?->isAboutAPerson() === true && $personId === null => throw new LogicException("the circle {$circle->value} asks for the person"),
            // Who paid is asked of the thing that was paid, with or without its person.
            $circle === self::Payer && $about === null => throw new LogicException('the circle payer asks for what was paid'),
            in_array($circle, [self::SidePrescriptions, self::SideHiddenItem], true) && $about === null => throw new LogicException("the circle {$circle->value} asks for the prescription"),
            default => $circle ?? self::Login,
        };
    }

    /** Nobody is asked: the message is for the login or the number itself. */
    public function asksNobody(): bool
    {
        return $this === self::Login || $this === self::Number;
    }

    public function isAboutAPerson(): bool
    {
        return in_array($this, [self::Side, self::SidePayments, self::SidePrescriptions, self::SideHiddenItem, self::Critical], true);
    }
}
