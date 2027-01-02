<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/** One content of a medicine, as the checker sees it. */
final readonly class Content
{
    public function __construct(public string $id, public string $name, public bool $neverRemote = false) {}
}
