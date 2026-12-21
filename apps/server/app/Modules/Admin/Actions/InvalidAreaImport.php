<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** An areas import refused as a whole (plan-WP-09 decision 23): the problems, each in the words of the page. */
final class InvalidAreaImport extends RuntimeException implements ShouldntReport
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('areas import refused');
    }
}
