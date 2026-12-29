<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** The page of the payment company for one attempt. */
final readonly class BankPage
{
    public function __construct(public string $sessionKey, public string $address) {}
}
