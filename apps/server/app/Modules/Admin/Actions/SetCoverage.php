<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Support\CachedAreaTree;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Coverage switches of AD-34 (plan-WP-09 decision 22). Coverage lives on upazilas: a division or a district switch
 * sets every upazila below it, and the stored flag of every district and division above a changed upazila is then
 * set to "an upazila below is covered". When one save names an area and an area below it, the more exact switch wins
 * (divisions first, then districts, then upazilas).
 *
 * One transaction, retried once on a serialization failure (attempts 2; partners_guard locks named upazilas with a
 * no-op UPDATE, plan-WP-05 departures 73 and 76), waiting under READ COMMITTED. The rows the page sent are checked in
 * id order against the versions it showed (ETag::check, decision 53: one stale row refuses the whole save); then
 * every row the save may change is locked in id order, written only when its flag really changes, given its new
 * version by ETag::touch(), and gets one audit row with the reason. The areas cache changes after the commit.
 */
final readonly class SetCoverage
{
    public const int MAX_CHANGES = 500;

    /** The levels the tree shows and coverage switches. */
    public const array LEVELS = ['division', 'district', 'upazila'];

    public function __construct(private AuditLogger $audit, private CachedAreaTree $areas) {}

    /**
     * @param  list<array{area_id: string, in_coverage: bool, version: string}>  $changes  one per area
     * @return int the number of areas whose flag changed
     *
     * @throws StaleWrite a sent version is not the row's any more
     * @throws InvalidArgumentException an area that is not a division, district or upazila, or named twice
     */
    public function handle(array $changes, string $reason): int
    {
        $sent = [];
        foreach ($changes as $change) {
            $id = strtolower($change['area_id']);
            if (isset($sent[$id])) {
                throw new InvalidArgumentException('SetCoverage: an area is named twice.');
            }
            $sent[$id] = $change;
        }
        ksort($sent);

        return DB::transaction(function () use ($sent, $reason): int {
            foreach ($sent as $id => $change) {
                ETag::check('areas', $id, $change['version']);
            }

            /** @var array<string, stdClass> $named */
            $named = DB::table('areas')->whereIn('id', array_keys($sent))->get(['id', 'level'])->keyBy('id')->all();
            $wanted = [];
            foreach (self::LEVELS as $level) {
                foreach ($sent as $id => $change) {
                    $area = $named[$id] ?? null;
                    if ($area === null || ! in_array($area->level, self::LEVELS, true)) {
                        throw new InvalidArgumentException('SetCoverage: only a division, a district or an upazila is switched.');
                    }
                    if ($area->level === $level) {
                        foreach ($this->upazilasBelow($id, $level) as $upazila) {
                            $wanted[$upazila] = (bool) $change['in_coverage'];
                        }
                    }
                }
            }

            [$districts, $divisions] = $this->above(array_keys($wanted), $named);
            $rows = DB::table('areas')
                ->whereIn('id', [...array_keys($wanted), ...$districts, ...$divisions])
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'in_coverage'])
                ->keyBy('id');

            $changed = 0;
            foreach ($wanted as $id => $on) {
                $changed += $this->write($id, (bool) $rows[$id]->in_coverage, $on, $reason);
            }
            foreach ([['district', $districts, 'upazila'], ['division', $divisions, 'district']] as [, $ids, $below]) {
                foreach ($ids as $id) {
                    $on = DB::table('areas')->where('parent_id', $id)->where('level', $below)->where('in_coverage', true)->exists();
                    $changed += $this->write($id, (bool) $rows[$id]->in_coverage, $on, $reason);
                }
            }

            if ($changed > 0) {
                $this->areas->changing();
            }

            return $changed;
        }, 2);
    }

    /** @return list<string> the upazilas a switch of this area sets */
    private function upazilasBelow(string $id, string $level): array
    {
        return array_values(match ($level) {
            'upazila' => [$id],
            'district' => DB::table('areas')->where('parent_id', $id)->where('level', 'upazila')->orderBy('id')
                ->pluck('id')->map(fn (mixed $v): string => (string) $v)->all(),
            default => DB::table('areas as u')->join('areas as d', 'd.id', '=', 'u.parent_id')
                ->where('d.parent_id', $id)->where('d.level', 'district')->where('u.level', 'upazila')
                ->orderBy('u.id')->pluck('u.id')->map(fn (mixed $v): string => (string) $v)->all(),
        });
    }

    /**
     * The districts and divisions whose stored flag follows the changed upazilas: those above them, and the sent
     * districts and divisions themselves (a district with no upazila below stays off).
     *
     * @param  list<string>  $upazilas
     * @param  array<string, stdClass>  $named
     * @return array{0: list<string>, 1: list<string>}
     */
    private function above(array $upazilas, array $named): array
    {
        $districts = DB::table('areas')->whereIn('id', $upazilas)->distinct()->pluck('parent_id')->all();
        foreach ($named as $id => $area) {
            if ($area->level === 'district') {
                $districts[] = $id;
            }
        }
        $districts = array_values(array_unique(array_map(strval(...), $districts)));
        sort($districts);

        $divisions = DB::table('areas')->whereIn('id', $districts)->distinct()->pluck('parent_id')->all();
        foreach ($named as $id => $area) {
            if ($area->level === 'division') {
                $divisions[] = $id;
            }
        }
        $divisions = array_values(array_unique(array_map(strval(...), $divisions)));
        sort($divisions);

        return [$districts, $divisions];
    }

    /** @return int 1 when the flag changed (written, new version, audit row), else 0 */
    private function write(string $id, bool $was, bool $on, string $reason): int
    {
        if ($was === $on) {
            return 0;
        }

        DB::table('areas')->where('id', $id)->update(['in_coverage' => $on]);
        ETag::touch('areas', $id);
        $this->audit->audit('area.coverage_changed', self::subject($id), ['in_coverage' => $was], ['in_coverage' => $on], $reason);

        return 1;
    }

    private static function subject(string $id): Area
    {
        $area = new Area;
        $area->setAttribute('id', $id);
        $area->exists = true;

        return $area;
    }
}
