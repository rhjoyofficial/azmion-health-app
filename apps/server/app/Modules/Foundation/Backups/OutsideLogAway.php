<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use RuntimeException;

/** The place outside does not answer, or is empty although we wrote there. Nothing is known then: neither that all is well nor that something is wrong. */
final class OutsideLogAway extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('the deletion log outside cannot be reached');
    }
}
