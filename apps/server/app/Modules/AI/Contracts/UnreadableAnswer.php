<?php

declare(strict_types=1);

namespace App\Modules\AI\Contracts;

use RuntimeException;

/** The AI answered in another form than agreed. Nothing of it is kept, and nothing of it is in this message. */
final class UnreadableAnswer extends RuntimeException
{
    public function __construct(public readonly string $what)
    {
        parent::__construct("the answer of the AI cannot be read: {$what}");
    }
}
