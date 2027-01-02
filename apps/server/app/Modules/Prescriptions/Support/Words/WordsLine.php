<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support\Words;

use App\Modules\Prescriptions\Support\DoseLine;

/** One medicine in the signed words: the fields it is drawn from, and the sentences that were printed. */
final readonly class WordsLine
{
    /** @param  list<array{name: string, strength: string|null}>  $contents */
    public function __construct(
        public string $name,
        public array $contents,
        public ?string $strength,
        public string $route,
        public bool $typedByDoctor,
        public bool $continues,
        public DoseLine $dose,
        public string $sentenceBn,
        public string $sentenceEn,
        public ?string $ownWords,
    ) {}
}
