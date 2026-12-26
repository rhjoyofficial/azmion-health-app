<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Danger;

use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * An answer to the danger questions could not be stored. It names the kind of the failure and nothing else, and carries no
 * previous exception on purpose: the message of a QueryException holds the ticked signs and the person.
 */
final class DangerCheckNotStored extends RuntimeException
{
    public static function because(Throwable $cause): self
    {
        $state = $cause instanceof QueryException ? ' SQLSTATE '.$cause->getCode() : '';

        return new self('a danger check was not stored: '.class_basename($cause).$state);
    }
}
