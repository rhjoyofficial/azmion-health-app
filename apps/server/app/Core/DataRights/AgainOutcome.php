<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/** What became of a record that should be buried a second time (ErasesAgain). */
final readonly class AgainOutcome
{
    private function __construct(public string $state, public ?string $why = null) {}

    public static function buried(): self
    {
        return new self('buried');
    }

    /** A legal hold stands in the way, nothing was erased. */
    public static function held(): self
    {
        return new self('held');
    }

    /**
     * Something of theirs is open in the copy, and nobody can close it while the app is shut. The ordinary job of the module erases them later.
     *
     * @param  string  $why  our words for what is open, like live_order
     */
    public static function waiting(string $why): self
    {
        return new self('waiting', $why);
    }

    public function isBuried(): bool
    {
        return $this->state === 'buried';
    }
}
