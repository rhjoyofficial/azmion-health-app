<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

final class CacheCheck implements HealthCheck
{
    public function name(): string
    {
        return 'cache';
    }

    public function run(): void
    {
        $key = 'health:'.Str::random(16);
        $value = Str::random(16);

        Cache::put($key, $value, 10);
        $readBack = Cache::get($key);
        Cache::forget($key);

        if ($readBack !== $value) {
            throw new RuntimeException('Cache did not return the value just written');
        }
    }
}
