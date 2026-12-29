<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Exception;
use Override;
use Throwable;

/**
 * Stands in for the exception of a failed job where the framework stores `(string) $exception`: it says no more than ErrorText, and
 * it has no context() that could be stored along with it.
 */
final class SafeFailure extends Exception
{
    private readonly string $text;

    public function __construct(Throwable $thrown)
    {
        $this->text = ErrorText::toText($thrown);
        parent::__construct(ErrorText::message($thrown));
    }

    #[Override]
    public function __toString(): string
    {
        return $this->text;
    }
}
