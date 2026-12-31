<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The consent was taken back while the call ran (plan-WP-16 decision 24): the recording is shut, and what was made from it has to go. After the commit. */
final readonly class ConsentTakenBack
{
    use Dispatchable;

    public function __construct(public string $consultId) {}
}
