<?php

declare(strict_types=1);

namespace App\Core\Sample;

enum SampleRunStatus: string
{
    case Running = 'running';
    case Ok = 'ok';
    case Failed = 'failed';
}
