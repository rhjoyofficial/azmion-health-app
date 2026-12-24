<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

/**
 * The three promises of whoever uploads a film (plan-WP-23 decision 16), words in `videos_common.promise.<key>`. The proof
 * (health_video_statements) keeps the VERSION only, so the words of a version never change: new words get a new version, and the
 * old words go into the README of this module.
 */
final class VideoPromises
{
    public const string VERSION = '2026-12-2';

    /** SHA-256 of the six texts of VERSION; VideoStatesTest compares it. */
    public const string WORDS_SHA256 = '6952f9092878f365add0df1e96e723c631779f82257a67621c9b201b7c650385';

    public const array KEYS = ['rights', 'people', 'general'];

    /**
     * @param  array<array-key, mixed>  $given
     * @return list<string> the promises that were not given
     */
    public static function missing(array $given): array
    {
        return array_values(array_filter(self::KEYS, fn (string $key): bool => ($given[$key] ?? null) !== true));
    }

    /**
     * @param  array<array-key, mixed>  $given
     *
     * @throws VideoProblem 409 `wording_changed`: the page showed older words; 422 `promises_missing`
     */
    public static function assertGiven(array $given, string $wordingVersion): void
    {
        if ($wordingVersion !== self::VERSION) {
            throw VideoProblem::of('wording_changed');
        }
        if (self::missing($given) !== []) {
            throw VideoProblem::of('promises_missing', 'promises', ['missing' => self::missing($given)]);
        }
    }
}
