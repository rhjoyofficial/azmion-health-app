<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Modules\Prescriptions\Support\DoseLine;

/** One line of a draft, as the checker sees it. */
final readonly class CheckedLine
{
    /**
     * @param  list<Content>  $contents
     * @param  string|null  $continues  the line it continues ("then"): one course and no double
     * @param  bool  $onList  false: a medicine of the list that has left it
     * @param  bool  $priorConfirmed  the doctor has opened the old paper of this medicine and confirmed it (RT-33)
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $contents,
        public DoseLine $dose,
        public ?string $medicineId = null,
        public ?string $continues = null,
        public bool $onList = true,
        public bool $priorConfirmed = false,
    ) {}
}
