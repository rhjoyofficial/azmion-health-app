<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\Calls\Support\TalkFacts;

/**
 * Is everything heard that can be heard (plan-WP-20 decision 15)? A piece that does not come is waited for `ai.missing_piece_minutes` after
 * the end of the call; then what is there has to do, and how much is missing is said. It only reads: ask with the consult held to act on it.
 */
final class TalkProgress
{
    public function __construct(private readonly TalkFacts $talks, private readonly SettingsService $settings, private readonly Clock $clock) {}

    public function of(string $consultId): TalkNow
    {
        $talk = $this->talks->of($consultId);
        if ($talk === null || $talk['endedAt'] === null) {
            return new TalkNow($talk === null ? 'not_recorded' : 'running');
        }
        // The last task of each piece: a larger file is heard anew.
        $ends = AiJob::query()->where('consult_id', $consultId)->where('kind', AiKind::Track->value)->orderBy('id')->pluck('status', 'subject_id');
        $unasked = $unheard = [];
        $isOpen = ! $talk['isSettled'];
        foreach ($talk['sounds'] as $sound) {
            $end = $ends[$sound['id']] ?? null;
            if ($sound['isSealed'] && $end === null) {
                $unasked[] = $sound['id'];
            }
            $isOpen = $isOpen || ! $sound['isSealed'] || in_array($end, [null, 'queued', 'running'], true);
            if ($sound['isSealed'] && $end !== 'succeeded') {
                $unheard[] = [$sound['fromMs'], $sound['toMs']];
            }
        }
        if ($isOpen && $talk['endedAt']->addMinutes($this->settings->int('ai.missing_piece_minutes'))->isAfter($this->clock->now())) {
            return new TalkNow('hearing', unasked: $unasked);
        }

        return new TalkNow('heard', $talk['gapMs'] + self::length($unheard), $unasked);
    }

    /**
     * What is missing for two people at the same moment is missing once.
     *
     * @param  list<array{int, int}>  $spans
     */
    private static function length(array $spans): int
    {
        sort($spans);
        $length = $until = 0;
        foreach ($spans as [$from, $to]) {
            $length += max(0, $to - max($from, $until));
            $until = max($until, $to);
        }

        return $length;
    }
}
