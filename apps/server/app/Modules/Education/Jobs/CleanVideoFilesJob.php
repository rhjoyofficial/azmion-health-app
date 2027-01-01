<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionRows;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\People\Contracts\HeldPeople;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Doctors\Support\ErasureHold;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\FilmRemoval;
use App\Modules\Education\Support\LeftDoctorVideos;
use App\Modules\Education\Support\VideoDeletion;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * What nobody needs any more, every night (plan-WP-23 decisions 25 to 27). A video that was ever sent keeps its row for good: the promises
 * and the reviews are the proof. A portion that is full sends itself again behind its last row, so one that fails stops no other.
 */
final class CleanVideoFilesJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * `left`: videos of a doctor who has left come off. `unsent`: never sent and long not touched, deleted whole. `off`: the files of what
     * was sent back or taken off. `original`: the first file of a published video. `reports`: answered long ago.
     */
    public const array KINDS = ['left', 'unsent', 'off', 'original', 'reports'];

    private const int AT_ONCE = 200;

    /** After so many failures one after the other the store is away: the next night goes on. */
    private const int GIVE_UP_AFTER = 3;

    public int $tries = 1;

    public int $timeout = 600;

    /** @param  string|null  $after  the last id of the portion before */
    public function __construct(private readonly string $kind, private readonly ?string $after = null)
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("CleanVideoFilesJob does not know {$kind}.");
        }
        $this->onQueue(QueueName::Media);
    }

    public function handle(SettingsService $settings, Clock $clock, FilmRemoval $removal, VideoDeletion $deletion, ErasureHold $holds, LeftDoctorVideos $left, HeldPeople $held): void
    {
        $now = $clock->now();
        $unused = $now->subDays($settings->int('videos.unused_keep_days'));
        $original = $now->subDays($settings->int('videos.source_keep_days'));

        if ($this->kind === 'reports') {
            $this->reports($held, $settings, $now);

            return;
        }

        $due = match ($this->kind) {
            'left' => LeftDoctorVideos::query(),
            'unsent' => HealthVideo::query()->whereIn('status', ['draft', 'failed', 'ready'])->whereNull('submitted_at')->whereNull('published_at')
                ->whereDoesntHave('statements')->where('updated_at', '<', $unused),
            'off' => HealthVideo::query()->whereIn('status', ['rejected', 'unpublished'])->whereNull('files_removed_at')
                ->whereNull('person_shown_at')->where('updated_at', '<', $unused)->whereNotExists(self::openReport(...)),
            default => HealthVideo::query()->where('status', 'published')->whereNull('source_removed_at')
                ->where('published_at', '<', $original)->whereNotExists(self::openReport(...)),
        };
        // Asked again on the locked row: what was read here may have changed.
        $isDue = fn (HealthVideo $video): bool => (clone $due)->whereKey($video->id)->exists();

        $this->portion($due, fn (string $id): mixed => match ($this->kind) {
            'left' => $left->takeOff($id),
            'off' => $removal->remove($id, 'unused', $isDue),
            'original' => $removal->removeSource($id, 'kept_long_enough', $isDue),
            default => DB::transaction(function () use ($id, $isDue, $holds, $deletion): void {
                $video = HealthVideo::query()->whereKey($id)->lockForUpdate()->first();
                if ($video !== null && $isDue($video) && ! $holds->blocks($video->uploaded_by)) {
                    $deletion->remove($video, HealthVideoRun::UNFINISHED);
                }
            }),
        });
    }

    /** The answered reports after their years. Who is under a legal hold keeps theirs, also when only the number of the login is theirs. */
    private function reports(HeldPeople $held, SettingsService $settings, CarbonImmutable $now): void
    {
        $setting = 'retention.video_reports.years';
        $term = new RetentionTerm($setting, $settings->int($setting), $now);
        $run = new ErasureRun('retention', $setting, (string) $term->value, strtolower((string) Str::uuid7($now)));
        $rows = new RetentionRows($held, 'health_video_reports', 'old.handled_at', login: 'old.reporter_user_id', which: "old.status IN ('dismissed', 'actioned')");
        $after = null;
        do {
            $after = $rows->sweep($term, $run, $after, 500)->last;
        } while ($after !== null);
    }

    /** An open report holds the files: whoever answers it wants to see the film. */
    private static function openReport(\Illuminate\Database\Query\Builder $query): void
    {
        $query->selectRaw('1')->from('health_video_reports as r')->whereColumn('r.video_id', 'health_videos.id')->where('r.status', 'open');
    }

    /**
     * @param  Builder<HealthVideo>  $due
     * @param  callable(string): mixed  $do
     */
    private function portion(Builder $due, callable $do): void
    {
        $ids = (clone $due)->when($this->after !== null, fn (Builder $query) => $query->where('id', '>', $this->after))
            ->orderBy('id')->limit(self::AT_ONCE)->pluck('id')->all();
        $failures = 0;
        foreach ($ids as $id) {
            try {
                $do((string) $id);
                $failures = 0;
            } catch (Throwable $e) {
                report($e);
                if (++$failures === self::GIVE_UP_AFTER) {
                    return;
                }
            }
        }

        if (count($ids) === self::AT_ONCE) {
            self::dispatch($this->kind, (string) $ids[self::AT_ONCE - 1]);
        }
    }
}
