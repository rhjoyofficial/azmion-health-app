<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 Risks, "riskiest step: wave 1 group A": every module reads business values through SettingsService, so
 * the per-level rule of decisions 3 and 5 is driven by 500 generated sequences (seeded) of set, clear, schedule and
 * cancel over the global, role, area, speciality and doctor levels, with random read times, each read compared with
 * the small reference model below; valuesFrom(), which the 15 cross checks read, is compared the same way. A model
 * can share the code's mistake, so two cases are written by hand with their expected numbers.
 *
 * The model (inForceModelRead): per level, the newest change in force (effective time, then write order) that was not
 * cancelled; a level whose newest such change is a clear holds nothing; the most specific level holding a value wins,
 * else the default.
 */

const IN_FORCE_MODEL_SEQUENCES = 500;
const IN_FORCE_MODEL_SEED = 20261219;
const IN_FORCE_MODEL_DEFAULT = 15;

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot('2027-01-15 06:00:00');
    $this->target = SettingsFixtures::targets();
    $this->settings = app(SettingsService::class);
});

/**
 * The reference model's read.
 *
 * @param  list<array{id: string, level: string, action: string, value: int|null, from: int, seq: int, cancelled: bool}>  $changes
 * @param  list<string>  $chain  levels, most specific first, global last
 */
function inForceModelRead(array $changes, array $chain, int $at): int
{
    foreach ($chain as $level) {
        $newest = inForceModelNewest($changes, $level, $at);
        if ($newest !== null && $newest['action'] === 'set') {
            return (int) $newest['value'];
        }
    }

    return IN_FORCE_MODEL_DEFAULT;
}

/** @param  list<array{id: string, level: string, action: string, value: int|null, from: int, seq: int, cancelled: bool}>  $changes */
function inForceModelNewest(array $changes, string $level, int $at): ?array
{
    $newest = null;
    foreach ($changes as $change) {
        if ($change['level'] === $level && ! $change['cancelled'] && $change['from'] <= $at
            && ($newest === null || [$change['from'], $change['seq']] > [$newest['from'], $newest['seq']])) {
            $newest = $change;
        }
    }

    return $newest;
}

/**
 * The model's valuesFrom(): per level the value in force at $from (none when cleared), then every set after it; global
 * falls back to the default. As sorted "scope|from|value" lines.
 *
 * @param  list<array{id: string, level: string, action: string, value: int|null, from: int, seq: int, cancelled: bool}>  $changes
 * @param  array<string, string>  $levels  level => scope label
 * @return list<string>
 */
function inForceModelValuesFrom(array $changes, array $levels, int $from): array
{
    $lines = [];
    foreach ($levels as $level => $label) {
        $newest = inForceModelNewest($changes, $level, $from);
        if ($newest !== null && $newest['action'] === 'set') {
            $lines[] = "{$label}|{$from}|{$newest['value']}";
        } elseif ($level === 'global') {
            $lines[] = "global|{$from}|".IN_FORCE_MODEL_DEFAULT;
        }
        foreach ($changes as $change) {
            if ($change['level'] === $level && ! $change['cancelled'] && $change['action'] === 'set' && $change['from'] > $from) {
                $lines[] = "{$label}|{$change['from']}|{$change['value']}";
            }
        }
    }
    sort($lines);

    return $lines;
}

/** @param  list<array{id: string, level: string, action: string, value: int|null, from: int, seq: int, cancelled: bool}>  $changes */
function inForceModelStanding(array $changes, string $level, int $now): bool
{
    $newest = inForceModelNewest($changes, $level, $now);
    if ($newest !== null && $newest['action'] === 'set') {
        return true;
    }
    foreach ($changes as $change) {
        if ($change['level'] === $level && ! $change['cancelled'] && $change['action'] === 'set' && $change['from'] > $now) {
            return true;
        }
    }

    return false;
}

function inForceModelMicros(CarbonImmutable $moment): int
{
    return (int) $moment->format('Uu');
}

/** The id of the last change written on one level: versions of a level only grow. */
function inForceModelLastChange(string $key, SettingScope $scope): string
{
    [$type, $id] = $scope->target();

    return (string) SettingChange::query()->where('key', $key)->where('scope_type', $type->value)
        ->where('scope_id', $id)->orderByDesc('version')->value('id');
}

it('agrees with the reference model over 500 generated sequences of set, clear, schedule and cancel', function (): void {
    $key = SettingsFixtures::KEY;
    $scopes = [
        'global' => SettingScope::global(),
        'role' => SettingScope::role($this->target['role']),
        'area' => SettingScope::area($this->target['area']),
        'speciality' => SettingScope::speciality($this->target['speciality']),
        'doctor' => SettingScope::doctor($this->target['doctor']),
    ];
    $labels = [
        'global' => 'global',
        'role' => 'role '.$this->target['role'],
        'area' => 'area '.$this->target['area'],
        'speciality' => 'speciality '.$this->target['speciality'],
        'doctor' => 'doctor '.$this->target['doctor'],
    ];
    $chains = [
        'doctor > speciality > area > role > global' => [
            SettingScope::lookup(doctor: $this->target['doctor'], speciality: $this->target['speciality'], area: $this->target['area'], role: $this->target['role']),
            ['doctor', 'speciality', 'area', 'role', 'global'],
        ],
        'speciality > role > global' => [
            SettingScope::lookup(speciality: $this->target['speciality'], role: $this->target['role']),
            ['speciality', 'role', 'global'],
        ],
        'area > global' => [SettingScope::lookup(area: $this->target['area']), ['area', 'global']],
        'global' => [SettingScope::global(), ['global']],
    ];

    mt_srand(IN_FORCE_MODEL_SEED);
    $reads = 0;
    for ($sequence = 1; $sequence <= IN_FORCE_MODEL_SEQUENCES; $sequence++) {
        $this->clock->set('2027-01-15 06:00:00');
        DB::beginTransaction();
        $changes = [];
        $log = [];
        $seq = 0;
        try {
            $steps = mt_rand(3, 9);
            for ($step = 0; $step < $steps; $step++) {
                $now = $this->clock->now();
                $nowUs = inForceModelMicros($now);
                $level = array_rand($scopes);
                $later = mt_rand(0, 2) === 0 ? $now->addMinutes(mt_rand(1, 120)) : null;
                $op = mt_rand(1, 10);

                if ($op <= 5) {
                    $value = mt_rand(1, 1000);
                    $this->settings->set($key, $value, $scopes[$level], "seq {$sequence}", $later);
                    $id = inForceModelLastChange($key, $scopes[$level]);
                    $changes[] = ['id' => $id, 'level' => $level, 'action' => 'set', 'value' => $value,
                        'from' => inForceModelMicros($later ?? $now), 'seq' => ++$seq, 'cancelled' => false];
                    $log[] = "set {$level} {$value}".($later === null ? '' : ' at +'.$now->diffInMinutes($later).'m');
                } elseif ($op <= 7 && $level !== 'global') {
                    $standing = inForceModelStanding($changes, $level, $nowUs);
                    try {
                        $this->settings->clear($key, $scopes[$level], "seq {$sequence}", $later);
                        $cleared = true;
                    } catch (InvalidSettingValue) {
                        $cleared = false;
                    }
                    expect($cleared)->toBe($standing, "sequence {$sequence}: clear {$level} after ".implode('; ', $log));
                    if ($cleared) {
                        $id = inForceModelLastChange($key, $scopes[$level]);
                        $changes[] = ['id' => $id, 'level' => $level, 'action' => 'clear', 'value' => null,
                            'from' => inForceModelMicros($later ?? $now), 'seq' => ++$seq, 'cancelled' => false];
                    }
                    $log[] = "clear {$level}".($later === null ? '' : ' at +'.$now->diffInMinutes($later).'m').($cleared ? '' : ' (refused)');
                } elseif ($op <= 8) {
                    $open = array_keys(array_filter($changes, fn (array $c): bool => ! $c['cancelled'] && $c['from'] > $nowUs));
                    if ($open !== []) {
                        $index = $open[mt_rand(0, count($open) - 1)];
                        $this->settings->cancel($changes[$index]['id'], "seq {$sequence}");
                        $changes[$index]['cancelled'] = true;
                        $seq++;
                        $log[] = "cancel {$changes[$index]['action']} {$changes[$index]['level']}";
                    }
                } else {
                    $this->clock->advance(mt_rand(1, 90).' minutes');
                    $log[] = 'advance';
                }

                // Reads: now (through get(), the cached path, and fresh()) and at random later moments.
                $now = $this->clock->now();
                foreach ($chains as $name => [$scope, $chain]) {
                    $want = inForceModelRead($changes, $chain, inForceModelMicros($now));
                    expect($this->settings->int($key, $scope))->toBe($want, "sequence {$sequence}, {$name}, now, after ".implode('; ', $log))
                        ->and($this->settings->fresh($key, $scope))->toBe($want, "sequence {$sequence}, {$name}, fresh now");
                    $at = $now->addMinutes(mt_rand(0, 180))->addSeconds(mt_rand(0, 59));
                    expect($this->settings->fresh($key, $scope, $at))
                        ->toBe(inForceModelRead($changes, $chain, inForceModelMicros($at)), "sequence {$sequence}, {$name}, at {$at}, after ".implode('; ', $log));
                    $reads += 3;
                }

                // The same again from what is read ahead: named once with every level, read by each scope (speed package).
                $this->settings->readAhead([$key], $chains['doctor > speciality > area > role > global'][0]);
                foreach ($chains as $name => [$scope, $chain]) {
                    expect($this->settings->int($key, $scope))
                        ->toBe(inForceModelRead($changes, $chain, inForceModelMicros($now)), "sequence {$sequence}, {$name}, read ahead, after ".implode('; ', $log));
                    $reads++;
                }
                $this->settings->forget([$key]); // the next step reads for itself again
            }

            foreach ([$this->clock->now(), $this->clock->now()->addMinutes(mt_rand(1, 150))] as $from) {
                $actual = array_map(fn (array $v): string => $v['scope'].'|'.inForceModelMicros($v['from']).'|'.$v['value'], $this->settings->valuesFrom($key, $from));
                sort($actual);
                expect($actual)->toBe(inForceModelValuesFrom($changes, $labels, inForceModelMicros($from)), "sequence {$sequence}, valuesFrom at {$from}, after ".implode('; ', $log));
            }
        } finally {
            DB::rollBack();
        }
    }

    expect($reads)->toBeGreaterThan(IN_FORCE_MODEL_SEQUENCES * 16);
});

it('by hand: schedule, cancel, set now, read after the instant gives the value set now', function (): void {
    // Platform fee 20 %; 25 % scheduled for 1 Jan; the 25 % cancelled on 15 Dec; 22 % set on 20 Dec.
    $this->clock->set('2026-12-10 09:00:00');
    $this->settings->set('payments.platform_fee_bp', 2000, SettingScope::global(), 'Fee 20 %');
    $this->clock->set('2026-12-12 09:00:00');
    $this->settings->set('payments.platform_fee_bp', 2500, SettingScope::global(), '25 % from 1 Jan', CarbonImmutable::parse('2027-01-01 00:00:00'));
    $scheduled = (string) SettingChange::query()->where('key', 'payments.platform_fee_bp')->where('version', 2)->value('id');
    $this->clock->set('2026-12-15 09:00:00');
    $this->settings->cancel($scheduled, 'Board said no');
    $this->clock->set('2026-12-20 09:00:00');
    $this->settings->set('payments.platform_fee_bp', 2200, SettingScope::global(), 'Fee 22 %');

    $at = fn (string $moment): int => $this->settings->fresh('payments.platform_fee_bp', at: CarbonImmutable::parse($moment));

    expect($at('2026-12-19 09:00:00'))->toBe(2000)
        ->and($at('2026-12-31 23:59:59'))->toBe(2200)
        ->and($at('2027-01-02 00:00:00'))->toBe(2200);

    $this->clock->set('2027-01-02 00:00:00');
    expect($this->settings->int('payments.platform_fee_bp'))->toBe(2200);
});

it('by hand: a cancelled value never refuses a save in a cross check', function (): void {
    // uploads.max_original_mb 2 scheduled for 1 Feb (check 5: uploads.target_kb below max_original_mb x 1024).
    $this->settings->set('uploads.max_original_mb', 2, SettingScope::global(), 'smaller from Feb', CarbonImmutable::parse('2027-02-01 00:00:00'));
    $scheduled = (string) SettingChange::query()->where('key', 'uploads.max_original_mb')->value('id');
    $this->clock->set('2027-01-20 09:00:00');
    $this->settings->cancel($scheduled, 'keep 50 MB');
    $this->clock->set('2027-01-20 09:00:01');

    $this->settings->set('uploads.target_kb', 3000, SettingScope::global(), 'bigger target');

    expect($this->settings->int('uploads.target_kb'))->toBe(3000)
        ->and($this->settings->fresh('uploads.max_original_mb', at: CarbonImmutable::parse('2027-02-02 00:00:00')))->toBe(50)
        ->and(array_column($this->settings->valuesFrom('uploads.max_original_mb', CarbonImmutable::parse('2027-01-20 09:00:01')), 'value'))->toBe([50]);
});
