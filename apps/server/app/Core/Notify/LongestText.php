<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Http\PublicUrl;

/**
 * A text with the longest values it can meet, to count how many SMS it costs before anybody gets it: for the warning about our name
 * and for the preview of the editor (plan-WP-15 decisions 5 and 19).
 */
final class LongestText
{
    public function __construct(private readonly TemplateRenderer $renderer) {}

    public function parts(string $body, string $brand): int
    {
        return SmsLength::parts($this->fill($body, $brand));
    }

    public function fill(string $body, string $brand): string
    {
        $known = [
            'brand' => $brand, 'date' => '28/12/2027', 'time' => '12:30 pm', 'minutes' => '1440', 'm' => '1440', 'hours' => '168', 'code' => '000000',
            // The longest address that a text holds: the page where the owner of a number objects, with its key of 43 letters.
            'link' => rescue(static fn (): string => PublicUrl::to('/phone-move/object/'.str_repeat('x', 43)), str_repeat('x', 90), report: false),
        ];
        // A value that may not stand there at all is refused elsewhere (NoticeRules::valuesFor); here it only must not end the count.
        $others = array_fill_keys(array_diff($this->renderer->placeholders($body), array_keys($known)), 'xxxxxxxxxx');

        return $this->renderer->render($body, $known + $others);
    }
}
