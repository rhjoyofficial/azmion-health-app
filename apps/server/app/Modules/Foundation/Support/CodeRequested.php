<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\SignIn\Surface;

/**
 * The answer of RequestCode, the same whatever the phone (plan-WP-07 decision 7): the HTTP layer answers "If this number
 * can sign in here, we sent a code" and keeps the number (encrypted session) or its hash for the verify step. Nothing
 * here says whether an account exists or a code was written.
 */
final readonly class CodeRequested
{
    public function __construct(
        /** E.164, for the session only: never into a response, URL or log. */
        public string $e164,
        /** Raw 32-byte blind index (BlindIndex::PHONE). */
        public string $phoneHash,
        /** The purpose as read for this surface (CodePurpose::forRequest), not the stored one. */
        public CodePurpose $purpose,
        public Surface $surface,
    ) {}
}
