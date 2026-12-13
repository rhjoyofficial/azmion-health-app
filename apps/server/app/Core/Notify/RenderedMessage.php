<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** One channel's text, filled in, and the template version and language it came from. */
final readonly class RenderedMessage
{
    public function __construct(
        public string $locale,
        public int $templateVersion,
        public ?string $title,
        public string $body,
    ) {}
}
