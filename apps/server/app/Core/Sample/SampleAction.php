<?php

declare(strict_types=1);

namespace App\Core\Sample;

enum SampleAction: string
{
    case Seed = 'seed';
    case Reset = 'reset';
}
