<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Modules\Foundation\Backups\RestoreDoor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;

/** Every minute, and before a web server or a worker starts on a server: exit code 1 means it must not start. */
#[Signature('restore:door')]
#[Description('Shut the app when its database came back from a copy and the deletions since are not repeated yet')]
final class RestoreDoorCommand extends Command
{
    public function handle(RestoreDoor $door, Application $app): int
    {
        if (! $door->isShut()) {
            return self::SUCCESS;
        }
        if (! $app->isDownForMaintenance()) {
            Log::critical('The database came back from a copy: the app is shut until restore:replay has run.');
            $this->call('down');
        }
        $this->components->error('The database came back from a copy. Run restore:replay.');

        return self::FAILURE;
    }
}
