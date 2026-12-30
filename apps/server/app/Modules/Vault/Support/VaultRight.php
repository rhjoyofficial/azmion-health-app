<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Accounts\Support\PersonBasis;

/**
 * What somebody wants to do in a person's vault, and which side of the person may do it (the table of plan-WP-18
 * decision 4). A doctor with a share is not in it: that is one item, answered by VaultItemPolicy::viewAsDoctor().
 */
enum VaultRight
{
    /** The list, an item, the timeline. */
    case Read;
    /** Take the kept original PDF back (CR-30). */
    case Original;
    case Upload;
    /** Rename, re-date, delete an own upload, hide. */
    case Change;
    /** Share with a doctor, extend, stop, see the shares. */
    case Share;

    /** Type a number measured at home, and take an own one back. */
    case LogValue;

    /** Type a number from a report: the number is the report's word, so only the own side says it (decision 4). */
    case ConfirmValue;

    public function isFor(PersonBasis $basis): bool
    {
        return match ($this) {
            self::Read => true,
            self::Upload, self::LogValue => $basis !== PersonBasis::Shared,
            self::Original, self::Change, self::Share, self::ConfirmValue => self::isOwnSide($basis),
        };
    }

    /** The person, or a manager of their family (RL-04). */
    public static function isOwnSide(PersonBasis $basis): bool
    {
        return $basis === PersonBasis::Own || $basis === PersonBasis::FamilyManager;
    }
}
