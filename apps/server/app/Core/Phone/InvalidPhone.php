<?php

declare(strict_types=1);

namespace App\Core\Phone;

use InvalidArgumentException;

/**
 * The typed text is not a Bangladesh mobile number (plan-WP-07 decision 4): the HTTP layer answers 422 `phone_invalid`.
 * The message never repeats what was typed (spec/03 8.6: no full phone number in a log or an exception).
 */
final class InvalidPhone extends InvalidArgumentException
{
    public readonly string $problemCode;

    public function __construct()
    {
        parent::__construct('phone_invalid: not a Bangladesh mobile number');
        $this->problemCode = 'phone_invalid';
    }
}
