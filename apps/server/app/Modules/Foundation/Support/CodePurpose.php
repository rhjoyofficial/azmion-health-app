<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Notify\Pot;
use App\Modules\Foundation\SignIn\Surface;
use LogicException;

/**
 * Why a phone code is sent (RT-50, the `otp_codes.purpose` values). Seven purposes may be asked for on a request;
 * `caregiver_invite` and `phone_move_new` (WP-08), `doctor_sign_up` (WP-11), `consent_proof` and `assist_session` (WP-12),
 * and `alarm_phone` (WP-15) are sent only by their server Actions (plan-WP-07 decision 6).
 */
enum CodePurpose: string
{
    case SignUp = 'sign_up';
    case SignIn = 'sign_in';
    case StaffSignIn = 'staff_sign_in';
    case NewDevice = 'new_device';
    case PinReset = 'pin_reset';
    case PhoneChangeOld = 'phone_change_old';
    case PhoneChangeNew = 'phone_change_new';
    case CaregiverInvite = 'caregiver_invite';
    case ConsentProof = 'consent_proof';
    case AssistSession = 'assist_session';
    // plan-WP-08 decision 37: the guest's code on the lost-number page. Server-only: sent and checked only through the
    // $serverPurpose argument of RequestCode and VerifyCode, never on the requestable list, a family of its own.
    case PhoneMoveNew = 'phone_move_new';
    // plan-WP-11 decision 5: the code of the public doctor sign-up. Server-only in the same way.
    case DoctorSignUp = 'doctor_sign_up';
    // plan-WP-15 decision 34: the code that proves a phone of the night alarm, asked for by an admin. Server-only in the same way.
    case AlarmPhone = 'alarm_phone';

    private const array REQUESTABLE = ['sign_up', 'sign_in', 'staff_sign_in', 'new_device', 'pin_reset', 'phone_change_old', 'phone_change_new'];

    /**
     * The purpose a request on this surface means, or null when it may not be asked for here. On the patient side
     * `sign_up` and `sign_in` are alike (the client cannot know whether the number is new): both read as SignIn, and the
     * code row gets the real one. On a staff surface every sign-in reads as StaffSignIn; `staff_sign_in` is refused on
     * the patient side.
     */
    public static function forRequest(string $asked, Surface $surface): ?self
    {
        $purpose = self::tryFrom($asked);
        if ($purpose === null || ! in_array($purpose->value, self::REQUESTABLE, true)) {
            return null;
        }

        if ($surface->isPatientSide()) {
            return match ($purpose) {
                self::StaffSignIn => null,
                self::SignUp => self::SignIn,
                default => $purpose,
            };
        }

        return match ($purpose) {
            self::SignUp, self::SignIn => self::StaffSignIn,
            default => $purpose,
        };
    }

    /**
     * The purposes a code row asked for with this (request) purpose may carry: a patient sign-in is stored as sign_up
     * or sign_in. A new request voids the live codes of all of them; a check looks among all of them.
     *
     * @return list<self>
     */
    public function stored(): array
    {
        return $this === self::SignIn ? [self::SignUp, self::SignIn] : [$this];
    }

    /**
     * What a code of this (stored) purpose is paid from (plan-WP-15 decision 6). The three that a server sends for somebody else,
     * and the sign-up that a health worker began, depend on the number: does an active patient login hold it?
     */
    public function pot(Surface $surface, bool $isOfPatientLogin): Pot
    {
        return match ($this) {
            self::StaffSignIn, self::AlarmPhone => Pot::CodeStaff,
            self::NewDevice, self::PhoneChangeOld, self::PhoneChangeNew => $surface->isPatientSide() ? Pot::CodeKnown : Pot::CodeStaff,
            self::SignIn, self::PinReset => Pot::CodeKnown,
            self::DoctorSignUp, self::PhoneMoveNew => Pot::CodeNew,
            self::SignUp, self::CaregiverInvite, self::ConsentProof, self::AssistSession => $isOfPatientLogin ? Pot::CodeKnown : Pot::CodeNew,
        };
    }

    /** Sent by a server for somebody else, so what pays for it depends on the number. */
    public function isForSomebodyElse(): bool
    {
        return in_array($this, [self::CaregiverInvite, self::ConsentProof, self::AssistSession], true);
    }

    /**
     * Does a code of this purpose belong to the login that asked for it (plan-WP-24 decision 20)? True: always; false: never; null: when a
     * health worker began the sign-up of somebody beside them. The table holds the same rule (otp_codes_asked_by_check).
     */
    public function namesAsker(): ?bool
    {
        return match ($this) {
            self::AssistSession, self::ConsentProof => true,
            self::SignUp => null,
            default => false,
        };
    }

    /** @throws LogicException when the code that is asked for would belong to nobody, or to somebody it must not name */
    public function assertAsker(?string $askedByUserId): void
    {
        if ($this->namesAsker() !== null && $this->namesAsker() !== ($askedByUserId !== null)) {
            throw new LogicException("a code {$this->value} ".($askedByUserId === null ? 'belongs to the login that asks' : 'names nobody who asked'));
        }
    }

    /** @return list<string> */
    public function storedValues(): array
    {
        return array_map(fn (self $purpose): string => $purpose->value, $this->stored());
    }
}
