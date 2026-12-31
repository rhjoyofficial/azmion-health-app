<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\Calls\Support\TalkFacts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every minute: calls that are over and whose drafts nobody has begun (plan-WP-20 decision 15), or that have a piece of sound the drafts do
 * not know of. A worker was lost, a piece of the recording failed, never came or came late. After a day nobody waits for them any more.
 */
final class DueDraftsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    private const int HOURS = 24;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance->value);
    }

    public function handle(TalkFacts $talks, Clock $clock): void
    {
        foreach ($talks->endedSince($clock->now()->subHours(self::HOURS))->chunk(self::AT_ONCE) as $some) {
            $ids = array_values($some->all());
            $begun = self::begun($ids);
            foreach ([...array_diff($ids, $begun), ...self::withNewSound($talks, $begun)] as $consultId) {
                WriteDraftsJob::dispatch($consultId);
            }
        }
    }

    /**
     * All three drafts were asked for, and no piece was heard after that.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function begun(array $ids): array
    {
        $kinds = array_map(static fn (AiKind $kind): string => $kind->value, AiKind::drafts());
        $isDraft = 'kind IN ('.implode(',', array_fill(0, count($kinds), '?')).") AND status <> 'unavailable'";

        return array_values(AiJob::query()->toBase()->whereIn('consult_id', $ids)->whereIn('kind', [AiKind::Track->value, ...$kinds])->groupBy('consult_id')
            ->havingRaw("count(DISTINCT kind) FILTER (WHERE {$isDraft}) = ?", [...$kinds, count($kinds)])
            ->havingRaw("coalesce(max(finished_at) FILTER (WHERE kind = ? AND status = 'succeeded') <= max(created_at) FILTER (WHERE {$isDraft}), true)", [AiKind::Track->value, ...$kinds])
            ->pluck('consult_id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * A piece lies there that no task was ever made for: it came late, and the word about it was lost.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function withNewSound(TalkFacts $talks, array $ids): array
    {
        $sounds = $ids === [] ? [] : $talks->sealedSounds($ids);
        $asked = $sounds === [] ? [] : AiJob::query()->toBase()->whereIn('consult_id', array_keys($sounds))->where('kind', AiKind::Track->value)->pluck('subject_id')->all();

        return array_keys(array_filter($sounds, static fn (array $pieces): bool => array_diff($pieces, $asked) !== []));
    }
}
