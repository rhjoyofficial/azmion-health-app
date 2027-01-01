<?php

declare(strict_types=1);

namespace App\Core\Ui;

/**
 * The one script that stands in a page itself: it makes the page dark before the first paint when it follows the device. It is a fixed
 * text, so the policy of our pages (PagePolicy) allows it by its fingerprint. Whoever needs a value in it has to find another way.
 */
final class ThemeScript
{
    public const string TEXT = "if (window.matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.classList.add('dark');";

    public static function fingerprint(): string
    {
        return "'sha256-".base64_encode(hash('sha256', self::TEXT, true))."'";
    }
}
