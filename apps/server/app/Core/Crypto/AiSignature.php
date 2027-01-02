<?php

declare(strict_types=1);

namespace App\Core\Crypto;

use RuntimeException;

/**
 * The signatures between our server and the AI service (services/ai/openapi.yaml, "Signature"; plan-WP-20 decision 3). Two secrets, one
 * for each direction, so what one side signs can never be played back as a word of the other. The answer is bound to the very call.
 */
final class AiSignature
{
    private const int SHORTEST_SECRET = 32;

    public static function call(string $method, string $path, int $at, string $contentHash): string
    {
        return self::sign('request_secret', $method, $path, (string) $at, $contentHash);
    }

    /** @param  string  $about  the id of the task, or "-" where the service could not know it yet */
    public static function answer(string $callSignature, string $about, int $status, string $at, string $contentHash): string
    {
        return self::sign('answer_secret', $callSignature, $about, (string) $status, $at, $contentHash);
    }

    /** A name for one case that is always the same and leads back to nobody without our secret. */
    public static function caseName(string $id): string
    {
        return substr(self::sign('request_secret', 'case', $id), 0, 16);
    }

    private static function sign(string $which, string ...$parts): string
    {
        $secret = config("core.ai.{$which}");
        if (! is_string($secret) || strlen($secret) < self::SHORTEST_SECRET) {
            throw new RuntimeException('AI_'.strtoupper($which).' is missing or shorter than '.self::SHORTEST_SECRET.' characters.');
        }

        return hash_hmac('sha256', implode("\n", ['v1', ...$parts]), $secret);
    }
}
