<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\PushSender;

final class NoPush implements PushSender
{
    public function available(): bool
    {
        return false;
    }
}
