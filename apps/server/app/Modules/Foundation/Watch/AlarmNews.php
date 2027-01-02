<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Watch;

/** What a message of the watch says; the value stands in `service_alarm_notices.what`. */
enum AlarmNews: string
{
    case Red = 'red';
    case Well = 'well';

    public function words(): string
    {
        return "staff.service_{$this->value}";
    }
}
