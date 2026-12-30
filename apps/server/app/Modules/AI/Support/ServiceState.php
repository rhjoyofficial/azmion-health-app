<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Client\AiService;
use Illuminate\Support\Facades\Cache;

/** Does the service answer us with its own signature? Remembered for half a minute, so a page that is opened often asks seldom. */
final class ServiceState
{
    private const int REMEMBERED_SECONDS = 30;

    public function __construct(private readonly AiService $service) {}

    public function isThere(): bool
    {
        return Cache::remember('ai:service-there', self::REMEMBERED_SECONDS, fn (): string => $this->service->isThere() ? 'yes' : 'no') === 'yes';
    }
}
