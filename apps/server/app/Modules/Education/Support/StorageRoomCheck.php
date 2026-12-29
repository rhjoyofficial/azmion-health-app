<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Files\FreeRoom;
use App\Core\Health\HealthCheck;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The health page is red while no film is taken for want of room (plan-WP-23 decision 4). The page knows only red and green, so
 * "below twice the floor" is a warning in the log.
 */
final class StorageRoomCheck implements HealthCheck
{
    public function __construct(
        private readonly FreeRoom $room,
        private readonly FilmRoom $films,
    ) {}

    public function name(): string
    {
        return 'film_room';
    }

    public function run(): void
    {
        $free = $this->room->bytes();
        if ($free === null) {
            throw new RuntimeException('Nobody knows how much room the file store has left.');
        }
        $floor = $this->films->floorBytes();
        if ($free < $floor) {
            throw new RuntimeException("The file store has {$free} bytes left, below the floor of {$floor}: no film is taken.");
        }
        if ($free < 2 * $floor) {
            Log::warning('The file store is filling up.', ['free_bytes' => $free, 'floor_bytes' => $floor]);
        }
    }
}
