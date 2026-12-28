<?php

declare(strict_types=1);

namespace App\Core\Documents;

use RuntimeException;

/** No PDF came back. The message never holds a word of the page, nor an address. */
final class PdfNotMade extends RuntimeException
{
    /** @param bool $isAway the maker is down, slow or full: the next page would fail as well */
    private function __construct(string $why, public readonly bool $isAway)
    {
        parent::__construct("The PDF was not made: {$why}.");
    }

    public static function away(string $why): self
    {
        return new self($why, true);
    }

    public static function wrong(string $why): self
    {
        return new self($why, false);
    }
}
