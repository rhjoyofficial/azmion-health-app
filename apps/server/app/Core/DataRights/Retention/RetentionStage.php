<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

/** The order of the night (plan-WP-25 decision 7, spec/03 9.1): what holds the content goes before what holds the name. */
enum RetentionStage: int
{
    case Files = 1;
    case HealthRecord = 2;
    case Contact = 3;
    case Login = 4;
}
