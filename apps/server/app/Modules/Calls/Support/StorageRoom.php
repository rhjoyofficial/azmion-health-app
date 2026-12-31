<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Files\FreeRoom;
use App\Core\Settings\SettingsService;

/**
 * Is there room on the disk for one more piece of a recording (plan-WP-16 decision 25)? The floor `recordings.min_free_gb` lies below the
 * one of the films, so films stop first, then recordings; prescriptions never ask.
 */
final class StorageRoom
{
    public function __construct(private readonly FreeRoom $room, private readonly SettingsService $settings) {}

    public function isEnough(): bool
    {
        $free = $this->room->inStore();

        return $free !== null && $free >= $this->settings->int('recordings.min_free_gb') * 1024 ** 3;
    }
}
