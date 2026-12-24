<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The slot rule in plain PHP (plan-WP-11 decisions 33 and 38): the twin of SlotRule, for tests only. The app asks
 * SlotRule. SlotRuleAgreesTest runs both on the same rows and expects the same slots, so a mistake has to be made twice,
 * in two languages, to pass.
 *
 * @phpstan-type Block array{id: string, weekday: int, start_time: string, end_time: string, slot_minutes: int, modes: list<string>, speciality_id: string|null, valid_from: string, valid_to: string|null}
 * @phpstan-type Exception array{id: string, kind: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, slot_minutes: int|null, modes: list<string>|null, speciality_id: string|null}
 * @phpstan-type Shift array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, status: string, published: bool}
 * @phpstan-type Fee array{speciality_id: string, booking_kind: string, mode: string, doctor_id: string|null, valid_from: CarbonImmutable, valid_to: CarbonImmutable|null}
 * @phpstan-type Plan array{doctor_id: string, primary: string|null, valid_until: string|null, blocks: list<Block>, exceptions: list<Exception>, shifts: list<Shift>, fees: list<Fee>, switched_off?: list<string>, specialities?: list<string>}
 * @phpstan-type Wanted array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, modes: list<string>, speciality_id: string, template_id: string|null}
 */
final class SlotMath
{
    /**
     * The slots the plan asks for on the Dhaka days $fromDay to $toDay (both included), by start time.
     *
     * @param  Plan  $plan
     * @return list<Wanted>
     */
    public static function wanted(array $plan, string $fromDay, string $toDay, CarbonImmutable $now): array
    {
        if ($plan['valid_until'] === null) {
            return [];
        }

        $fromDay = max($fromDay, DhakaTime::date($now));
        $lastDay = min($toDay, $plan['valid_until']);
        $rows = [];

        for ($day = $fromDay; $day <= $lastDay; $day = self::plusDays($day, 1)) {
            foreach ($plan['blocks'] as $block) {
                if ($block['weekday'] !== self::weekday($day) || $day < $block['valid_from'] || ($block['valid_to'] !== null && $day > $block['valid_to'])) {
                    continue;
                }
                $step = $block['slot_minutes'] * 60;
                for ($at = self::seconds($block['start_time']); $at + $step <= self::seconds($block['end_time']); $at += $step) {
                    $rows[] = self::row(0, $block['id'], self::instant($day, $at), $block['slot_minutes'], $block['modes'], $block['speciality_id'] ?? $plan['primary']);
                }
            }
        }
        foreach ($plan['exceptions'] as $extra) {
            if ($extra['kind'] !== 'extra_hours' || $extra['slot_minutes'] === null) {
                continue;
            }
            for ($at = $extra['starts_at']; $at->addMinutes($extra['slot_minutes']) <= $extra['ends_at']; $at = $at->addMinutes($extra['slot_minutes'])) {
                $rows[] = self::row(1, $extra['id'], $at, $extra['slot_minutes'], $extra['modes'] ?? [], $extra['speciality_id'] ?? $plan['primary']);
            }
        }

        $kept = [];
        foreach ($rows as $row) {
            $row['modes'] = array_values(array_filter($row['modes'], fn (string $mode): bool => self::isPriced($plan, $row['speciality_id'], $mode, $now)));
            sort($row['modes']);
            if ($row['modes'] !== []
                && ! in_array($row['speciality_id'], $plan['switched_off'] ?? [], true)
                && (! isset($plan['specialities']) || in_array($row['speciality_id'], $plan['specialities'], true))
                && $row['starts_at'] > $now
                && $row['starts_at'] >= DhakaTime::dayStart($fromDay)
                && $row['starts_at'] < DhakaTime::dayEnd($toDay)
                && $row['ends_at'] <= DhakaTime::dayEnd($plan['valid_until'])
                && ! self::isClosed($plan, $row['starts_at'], $row['ends_at'])) {
                $kept[] = $row;
            }
        }

        return self::withoutOverlaps($kept);
    }

    /**
     * A wall-clock time of a Dhaka day as the moment PostgreSQL makes of it (docs, appendix B.2): a time that does not
     * exist (the clock jumped forward over it) is read with the offset from before the jump, a time that exists twice is
     * the second of the two.
     */
    public static function instant(string $day, int $secondsOfDay): CarbonImmutable
    {
        $zone = new DateTimeZone(DhakaTime::ZONE);
        $wall = CarbonImmutable::parse($day.' 00:00:00', 'UTC')->getTimestamp() + $secondsOfDay;
        $before = self::offset($zone, $wall - 86_400);
        $after = self::offset($zone, $wall + 86_400);

        $moments = array_filter([$wall - $before, $wall - $after], fn (int $moment): bool => $moment + self::offset($zone, $moment) === $wall);

        return CarbonImmutable::createFromTimestampUTC($moments === [] ? $wall - $before : max($moments));
    }

    /** @param  Plan  $plan */
    private static function isPriced(array $plan, ?string $specialityId, string $mode, CarbonImmutable $now): bool
    {
        foreach ($plan['fees'] as $fee) {
            if ($fee['booking_kind'] === 'scheduled' && $fee['speciality_id'] === $specialityId && $fee['mode'] === $mode
                && in_array($fee['doctor_id'], [null, $plan['doctor_id']], true)
                && $fee['valid_from'] <= $now && ($fee['valid_to'] === null || $fee['valid_to'] > $now)) {
                return true;
            }
        }

        return false;
    }

    /** @param  Plan  $plan */
    private static function isClosed(array $plan, CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        $closed = [
            ...array_filter($plan['exceptions'], fn (array $exception): bool => $exception['kind'] !== 'extra_hours'),
            ...array_filter($plan['shifts'], fn (array $shift): bool => $shift['published'] && in_array($shift['status'], ['planned', 'active'], true)),
        ];
        foreach ($closed as $range) {
            if ($range['starts_at'] < $endsAt && $range['ends_at'] > $startsAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * Of two rows that overlap the one that comes first stays: the weekly plan before extra hours, then the earlier start.
     * Each pair is judged by itself.
     *
     * @param  list<array{rank: int, source: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, modes: list<string>, speciality_id: string|null}>  $rows
     * @return list<Wanted>
     */
    private static function withoutOverlaps(array $rows): array
    {
        $order = fn (array $row): array => [$row['rank'], $row['starts_at']->getTimestampMs(), $row['source']];
        $wanted = [];
        foreach ($rows as $row) {
            foreach ($rows as $other) {
                if (($order($other) <=> $order($row)) < 0 && $other['starts_at'] < $row['ends_at'] && $other['ends_at'] > $row['starts_at']) {
                    continue 2;
                }
            }
            $wanted[] = [
                'starts_at' => $row['starts_at'], 'ends_at' => $row['ends_at'], 'modes' => $row['modes'],
                'speciality_id' => (string) $row['speciality_id'], 'template_id' => $row['rank'] === 0 ? $row['source'] : null,
            ];
        }
        usort($wanted, fn (array $a, array $b): int => $a['starts_at'] <=> $b['starts_at']);

        return $wanted;
    }

    /**
     * @param  list<string>  $modes
     * @return array{rank: int, source: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, modes: list<string>, speciality_id: string|null}
     */
    private static function row(int $rank, string $source, CarbonImmutable $startsAt, int $minutes, array $modes, ?string $specialityId): array
    {
        return ['rank' => $rank, 'source' => $source, 'starts_at' => $startsAt, 'ends_at' => $startsAt->addMinutes($minutes), 'modes' => $modes, 'speciality_id' => $specialityId];
    }

    private static function offset(DateTimeZone $zone, int $timestamp): int
    {
        return $zone->getOffset(new DateTimeImmutable('@'.$timestamp));
    }

    private static function seconds(string $time): int
    {
        [$hours, $minutes] = explode(':', $time);

        return (int) $hours * 3600 + (int) $minutes * 60;
    }

    /** ISO: 1 = Monday. */
    private static function weekday(string $day): int
    {
        return CarbonImmutable::parse($day, 'UTC')->dayOfWeekIso;
    }

    private static function plusDays(string $day, int $days): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDays($days)->format('Y-m-d');
    }
}
