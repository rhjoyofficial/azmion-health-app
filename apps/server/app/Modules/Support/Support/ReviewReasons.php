<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

/**
 * Why a review is shown without its words, and why one is not shown at all (plan-WP-15 decision 36). Few stars is no reason, so there is
 * none like it here. Its author reads the reason.
 */
final class ReviewReasons
{
    /** A fault of the words: they stay with us, the stars count. */
    public const array WORDS_LEFT_OUT = ['health_detail', 'insult', 'names_somebody'];

    /** A fault of the whole. */
    public const array REFUSED = ['not_about_visit', 'advertising', 'not_genuine'];
}
