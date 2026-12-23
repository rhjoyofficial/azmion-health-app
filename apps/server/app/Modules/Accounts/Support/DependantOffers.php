<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * What the family page says is waiting for a dependant, in ONE place (plan-WP-08 decisions 38 and 50; lead, 22 Dec 2026).
 * STAND-IN: "consent needed" is group C's `ConsentStatus::dueFor`; until the lead joins it here (step 4) it is never
 * asked for. The own-account offer is the mark OwnAccountAgeJob sets, read with the row by the caller. A viewer who does not manage the dependant always gets the empty answer,
 * and so does everybody while the dependant is switched off (the caller asks with false).
 */
final class DependantOffers
{
    /** @return array{consentNeeded: bool, ownAccountOffered: bool, consentUrl: string|null} */
    public static function of(string $personId, bool $viewerManages, bool $ownAccountOffered = false): array
    {
        return ['consentNeeded' => false, 'ownAccountOffered' => $viewerManages && $ownAccountOffered, 'consentUrl' => null];
    }
}
