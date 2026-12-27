<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Support\Facades\DB;

/**
 * The SMS parts of one Dhaka day per pot (plan-WP-15 decision 6), ceilings in the setting `sms.daily_parts`.
 *
 * take() is one statement with the ceiling in its WHERE, so two workers never pass it together. It is the last thing a
 * transaction does (lock order 26): every message of the pot waits for this row.
 */
final class Pots
{
    /** From this share on the staff are told, and the code page tells everybody that many people are asking. */
    private const int NEARLY_FULL_PERCENT = 80;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * Takes the parts of one message. False = the pot is empty, and nothing was taken.
     *
     * @param  bool  $mayExceed  counted, never refused: the messages a person must get in any case (decision 7), and the code for a known device
     */
    public function take(Pot $pot, int $parts, bool $mayExceed = false): bool
    {
        $ceiling = $mayExceed || $pot->onlyAlarms() ? null : $this->ceiling($pot);
        $day = DhakaTime::date($this->clock->now());

        // The row of the day, first: the statement below then finds it whoever comes first.
        DB::statement('INSERT INTO sms_day_pots (day, pot) VALUES (?, ?) ON CONFLICT (day, pot) DO NOTHING', [$day, $pot->value]);

        $taken = DB::update(
            'UPDATE sms_day_pots SET parts = parts + ?, messages = messages + 1 WHERE day = ? AND pot = ? AND (?::integer IS NULL OR parts + ? <= ?::integer)',
            [$parts, $day, $pot->value, $ceiling, $parts, $ceiling],
        );
        if ($taken === 0) {
            DB::update('UPDATE sms_day_pots SET refused = refused + 1 WHERE day = ? AND pot = ?', [$day, $pot->value]);
        }

        return $taken === 1;
    }

    /** Asked before a code is made, so that a refusal does not end the one the person has. take() still decides. */
    public function hasRoom(Pot $pot, int $parts): bool
    {
        return $pot->onlyAlarms() || $this->today()[$pot->value]['parts'] + $parts <= $this->ceiling($pot);
    }

    /** A message that was not even begun, because hasRoom() said no. */
    public function countRefused(Pot $pot): void
    {
        DB::statement('INSERT INTO sms_day_pots (day, pot, refused) VALUES (?, ?, 1) ON CONFLICT (day, pot) DO UPDATE SET refused = sms_day_pots.refused + 1',
            [DhakaTime::date($this->clock->now()), $pot->value]);
    }

    public function isNearlyFull(Pot $pot): bool
    {
        $count = $this->today()[$pot->value];

        return $count['parts'] * 100 >= $count['ceiling'] * self::NEARLY_FULL_PERCENT;
    }

    /** @return array<string, array{parts: int, messages: int, refused: int, ceiling: int}> by pot, every pot */
    public function today(): array
    {
        $rows = DB::table('sms_day_pots')->where('day', DhakaTime::date($this->clock->now()))->get(['pot', 'parts', 'messages', 'refused'])->keyBy('pot');
        $pots = [];
        foreach (Pot::cases() as $pot) {
            $row = $rows->get($pot->value);
            $pots[$pot->value] = [
                'parts' => (int) ($row->parts ?? 0), 'messages' => (int) ($row->messages ?? 0), 'refused' => (int) ($row->refused ?? 0),
                'ceiling' => $this->ceiling($pot),
            ];
        }

        return $pots;
    }

    private function ceiling(Pot $pot): int
    {
        return (int) $this->settings->json('sms.daily_parts')[$pot->value];
    }
}
