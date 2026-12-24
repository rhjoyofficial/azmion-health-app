<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

/**
 * The languages a doctor can say they consult in (plan-WP-11, the lists of the route table): 1 to 5 of these codes. The
 * words are `doctors.language.<code>`; the public card names a code by itself (`kit/display/doctor-card.tsx`), so only codes
 * every browser knows stand here.
 */
final class SpokenLanguages
{
    /** @var list<string> */
    public const array CODES = ['bn', 'en', 'hi', 'ur', 'ar'];
}
