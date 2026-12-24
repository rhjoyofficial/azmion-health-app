<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/**
 * The technical limits of an upload that nobody changes in the console (plan-WP-18 decisions 2 to 9). What the office may
 * change is a setting: `uploads.*` and `vault.*`.
 */
final class UploadLimits
{
    /**
     * The smallest target size of a page, in KB: under it small print is no longer readable. The setting
     * `uploads.target_kb` never goes below it. Measured on a drawn, dense A4 lab report: 464 KB at 1280 px, where the print
     * is clean. SAMPLE until the medical lead has seen the prints (evidence/wp-18).
     */
    public const int MIN_TARGET_KB = 500;

    /** The long side of a page picture never goes below this, in px. */
    public const int MIN_EDGE_PX = 900;

    /** The browser reduces a page to this long side, in px; a larger one is refused from its header, not helped. */
    public const int MAX_EDGE_PX = 2000;

    /** A page with a side shorter than this, in px, shows nothing anybody can read. */
    public const int MIN_SIDE_PX = 200;

    /** How long a page or an original PDF waits for its turn before the browser is told to come back. */
    public const int FUNNEL_WAIT_SECONDS = 5;

    /** The next smaller long side for a page that is still above its target: 0.8 of this one, and the floor as the last step. */
    public static function nextEdge(int $edge): int
    {
        return max(self::MIN_EDGE_PX, intdiv($edge * 4, 5));
    }
}
