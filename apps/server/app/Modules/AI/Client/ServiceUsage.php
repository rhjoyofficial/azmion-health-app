<?php

declare(strict_types=1);

namespace App\Modules\AI\Client;

use App\Modules\AI\Enums\Trouble;

/** What a task used, in whole numbers. The cost is in millionths of a US dollar. */
final readonly class ServiceUsage
{
    /** The largest number an `integer` column holds. */
    private const int MOST = 2_147_483_647;

    private function __construct(
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
        public int $audioSeconds,
        public int $costUsdMicros,
        public int $latencyMs,
    ) {}

    /** @throws ServiceTrouble */
    public static function read(mixed $said): self
    {
        if (! is_array($said) || ! is_string($said['model'] ?? null) || preg_match('/^[\w.:+\/-]{1,80}$/D', $said['model']) !== 1) {
            throw new ServiceTrouble(Trouble::NotBelieved);
        }

        return new self($said['model'], self::number($said, 'input_tokens'), self::number($said, 'output_tokens'),
            self::number($said, 'audio_seconds'), self::number($said, 'cost_usd_micros'), self::number($said, 'latency_ms'));
    }

    /** @param  array<array-key, mixed>  $said */
    private static function number(array $said, string $name): int
    {
        $value = $said[$name] ?? null;

        return is_int($value) && $value >= 0 && $value <= self::MOST ? $value : throw new ServiceTrouble(Trouble::NotBelieved);
    }
}
