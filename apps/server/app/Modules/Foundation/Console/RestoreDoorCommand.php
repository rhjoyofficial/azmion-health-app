<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Modules\Foundation\Backups\DoorState;
use App\Modules\Foundation\Backups\RestoreDoor;
use App\Modules\Foundation\Jobs\WatchBackupsJob;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;

/** Every minute, and before a web server or a worker starts on a server: exit code 1 means it must not start. */
#[Signature('restore:door {--start : a server is about to start: also a list that cannot be reached is a no}')]
#[Description('Shut the app when its database came back from a copy, or when the list of deletions outside is not whole')]
final class RestoreDoorCommand extends Command
{
    public function handle(RestoreDoor $door, Application $app, Dispatcher $bus): int
    {
        $state = $door->look();
        if ($state === DoorState::Away) {
            // WatchBackupsJob tells the admins; a clinic that works is not shut for a disk that is away for a moment.
            Log::error('The list of deletions outside cannot be reached.');
            $this->components->error('The list of deletions outside cannot be reached.');

            return (bool) $this->option('start') ? self::FAILURE : self::SUCCESS;
        }
        if (! $state->isShut()) {
            return self::SUCCESS;
        }
        $why = $state === DoorState::Broken ? 'The list of deletions outside is not whole' : 'The database came back from a copy';
        if (! $app->isDownForMaintenance()) {
            Log::critical("{$why}: the app is shut.");
            // Before the workers stop with the app. Whatever comes of it, the door shuts.
            rescue(static fn () => $bus->dispatchSync(new WatchBackupsJob));
            $this->call('down');
        }
        $this->components->error($why.($state === DoorState::Broken ? '. Bring the missing file back from the second place.' : '. Run restore:replay.'));

        return self::FAILURE;
    }
}
