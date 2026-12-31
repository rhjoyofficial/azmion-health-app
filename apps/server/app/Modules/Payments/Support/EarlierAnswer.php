<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Enums\EarlierSays;

final readonly class EarlierAnswer
{
    /**
     * @param  string|null  $bankRef  Arrived: under this number of the bank
     * @param  list<string>  $numbers  OnItsWay and Unknown: our numbers that the money waits for, newest first
     */
    public function __construct(public EarlierSays $says, public ?string $bankRef = null, public array $numbers = []) {}
}
