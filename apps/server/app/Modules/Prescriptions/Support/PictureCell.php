<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** One cell of the row of pictures: what is drawn, the word under it, the number or word in large letters, and the boxes of a week or of days. */
final readonly class PictureCell
{
    /**
     * @param  string  $picture  as DosePlan::pictures() names it
     * @param  string|null  $drawing  the name of a file in resources/svg/rx
     * @param  list<array{text: string, on: bool}>  $boxes
     */
    public function __construct(
        public string $picture,
        public ?string $drawing,
        public ?string $label,
        public ?string $value,
        public array $boxes = [],
    ) {}
}
