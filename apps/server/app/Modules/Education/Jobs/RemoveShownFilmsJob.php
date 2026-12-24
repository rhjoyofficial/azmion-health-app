<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\FilmRemoval;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Removes the films that show a person who may not be shown (plan-WP-23 decision 31).
 *
 * Sent by ShownPerson::mark() and once an hour besides: a store that did not answer, or a legal hold that has ended, is met by the
 * next run. An open report does not hold these files. Nobody can play them meanwhile, so late does no harm.
 */
final class RemoveShownFilmsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 100;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct()
    {
        $this->onQueue(QueueName::Media);
    }

    public function handle(FilmRemoval $removal): void
    {
        HealthVideo::query()->whereNotNull('person_shown_at')->whereNull('files_removed_at')->select('id')
            ->chunkById(self::AT_ONCE, function ($videos) use ($removal): void {
                foreach ($videos as $video) {
                    try {
                        $removal->remove($video->id, 'person_shown', fn (HealthVideo $locked): bool => $locked->person_shown_at !== null);
                    } catch (Throwable $e) {
                        // The next hour tries this one again; the others do not wait for it.
                        report($e);
                    }
                }
            });
    }
}
