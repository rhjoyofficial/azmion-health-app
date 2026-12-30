<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Crypto\AiSignature;
use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Proves that the AI service answers and that both sides hold the same secrets (plan-WP-20): it signs its "I do not know this task".
 * For a few seconds after its start it says no to everybody.
 */
final class AiServiceCheck implements HealthCheck
{
    public function __construct(private readonly Clock $clock) {}

    public function name(): string
    {
        return 'ai';
    }

    public function run(): void
    {
        $nobody = (string) Str::uuid7();
        $path = "/v1/jobs/{$nobody}";
        $at = $this->clock->now()->getTimestamp();
        $contentHash = hash('sha256', '');
        $signature = AiSignature::call('GET', $path, $at, $contentHash);
        $answer = Http::timeout(config()->integer('health.timeout_seconds'))->withoutRedirecting()
            ->withHeaders(['X-Timestamp' => (string) $at, 'X-Content-SHA256' => $contentHash, 'X-Signature' => $signature])
            ->get(config()->string('core.ai.url').$path);
        $expected = AiSignature::answer($signature, $nobody, 404, $answer->header('X-Timestamp'), hash('sha256', $answer->body()));

        if ($answer->status() !== 404 || ! hash_equals($expected, $answer->header('X-Signature'))) {
            throw new RuntimeException('the AI service does not answer as agreed');
        }
    }
}
