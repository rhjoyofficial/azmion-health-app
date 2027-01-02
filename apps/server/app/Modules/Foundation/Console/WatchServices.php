<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Core\Logging\ErrorText;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Watch\Probe;
use App\Modules\Foundation\Watch\Probes;
use App\Modules\Foundation\Watch\ServiceAlarms;
use App\Modules\Foundation\Watch\WithoutDatabase;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * One look at every service, and the alarm when one has stopped (FR-FND-07, plan-WP-26 part 26g). A process of its own starts it every
 * minute (infra/server/app/start.sh watch), not the clock of our jobs: that one stands still when Valkey is away or when it died itself.
 *
 * After the questions are asked this process uses neither the cache nor the queue nor the live line of the house: what is dead cannot
 * keep it from speaking. Nothing at all happens while the app is shut (`art down`): that is a release, or somebody is at work.
 */
#[Signature('services:watch {--stuck : the last look did not end in its time}')]
#[Description('Look at every service once, and tell the admins when one has stopped')]
final class WatchServices extends Command
{
    private const string STUCK = 'a look did not end in its time';

    public function handle(Application $app, Probes $probes): int
    {
        if ($app->isDownForMaintenance()) {
            return self::SUCCESS;
        }
        // Everything else gives up after two seconds by itself; only a database that took the question and is silent can hold up a look.
        $answers = $this->option('stuck') ? [Probes::DATABASE => new Probe(self::STUCK)] : $probes->ask();
        $this->standAlone($app);

        $fault = $answers[Probes::DATABASE]->fault ?? null;
        if ($fault !== null) {
            $app->make(WithoutDatabase::class)->look($fault);

            return self::SUCCESS;
        }
        try {
            $this->writeDown($app, $answers);
        } catch (Throwable $e) {
            // It may have died in the middle of this look.
            $fault = $probes->ask()[Probes::DATABASE]->fault ?? null;
            if ($fault === null) {
                throw $e;
            }
            $app->make(WithoutDatabase::class)->look(ErrorText::message($e));
        }

        return self::SUCCESS;
    }

    /** @param  array<string, Probe>  $answers */
    private function writeDown(Application $app, array $answers): void
    {
        $alarms = $app->make(ServiceAlarms::class);
        $alone = $app->make(WithoutDatabase::class);
        $alone->cameBack();
        /** @var array<string, list<string>> $needs */
        $needs = config()->array('health.watch.needs');
        foreach ($answers as $service => $answer) {
            // What a dead service takes along is no news of its own, and nobody can say how it is.
            $isCarried = array_any($needs[$service] ?? [], fn (string $other): bool => ($answers[$other]->fault ?? null) !== null);
            if (! $isCarried) {
                $alarms->look($service, $answer);
            }
        }
        $alone->fill($app->make(SettingsService::class));
    }

    private function standAlone(Application $app): void
    {
        config(['cache.default' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'null']);
        foreach (['cache.store', 'queue.connection'] as $made) {
            $app->forgetInstance($made);
        }
        $app->forgetInstance(SettingsService::class);
    }
}
