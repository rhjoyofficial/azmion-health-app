<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Http\PublicUrl;
use Normalizer;

/**
 * What staff write is read by a person outside (plan-WP-15 decision 21): the only address that may stand in it is one of ours. A
 * wrong link in a message "from us" is how people are robbed of their account.
 */
final class OurLinks
{
    /** The same signs as in the texts of the messages (Actions\Texts\TextRules): an address, or a word with a dot and letters after it. */
    private const string ADDRESS = '~\S*(?:://|\bwww\.|[\p{L}\p{M}\p{N}]\.[\p{L}\p{M}]{2,})\S*~iu';

    /** @throws SupportProblem 422 */
    public static function check(string $text, string $field = 'body'): void
    {
        preg_match_all(self::ADDRESS, Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text, $found);
        foreach ($found[0] as $address) {
            $address = trim($address, '.,;:!?()"\'।');
            if ($address !== PublicUrl::base() && ! str_starts_with($address, PublicUrl::base().'/')) {
                throw new SupportProblem('foreign_link', 422, $field);
            }
        }
    }
}
