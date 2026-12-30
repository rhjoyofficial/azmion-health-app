<?php

declare(strict_types=1);

namespace App\Modules\AI\Client;

use App\Modules\AI\Enums\Trouble;
use RuntimeException;

/** The AI service gave no usable answer. The message is a word of ours, never something it sent or the address that was called. */
final class ServiceTrouble extends RuntimeException
{
    public function __construct(public readonly Trouble $trouble)
    {
        parent::__construct("ai service: {$trouble->value}");
    }
}
