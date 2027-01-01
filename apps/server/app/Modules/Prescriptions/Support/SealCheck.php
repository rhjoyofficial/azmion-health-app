<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Audit\AuditSubjectReader;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The look of every night (plan-WP-17 decision 23), in three questions:
 * - Do words, hashes and seal of every signed version still belong together?
 * - Is every list outside the database still the one we wrote, and does every line of it still stand in the database with the same key and
 *   hashes? No seal can tell that a row is gone, or that it was sealed anew with a stolen key. A signed version goes lawfully in one way
 *   only, with the health record years after its last activity; what that needs is asked in EndedPapers.
 * - Is everything the audit log calls cancelled still cancelled? The seal does not cover the state.
 *
 * Then it writes down what was signed since the last list. Not "the last 24 hours": so a missed night is caught up. What is suspicious never
 * gets into a list; it is reported every night until a person has cleared it up.
 */
final readonly class SealCheck
{
    private const int AT_ONCE = 500;

    /** A signature may be on its way while we look; longer than this no transaction lives. */
    private const int ON_ITS_WAY_MINUTES = 60;

    public function __construct(private WordsSeal $seal, private SealLists $lists, private AuditSubjectReader $trail, private EndedPapers $papers, private Clock $clock) {}

    /** @return array{versions: int, cancelled: int, lists: int, isFirstList: bool, ended: int, problems: list<string>} ended: how many went lawfully since the last list */
    public function run(?string $since = null): array
    {
        $begun = $this->clock->now();
        $from = $since === null ? null : DhakaTime::dayStart($since);
        $problems = [];
        $written = $this->lists->written();
        $last = $written === [] ? null : $this->lists->timeOf((string) array_key_last($written));
        $ended = 0;
        try {
            [$listed, $areWhole, $ended] = $this->lookAtLists($written, $last, $from, $problems);
        } catch (Throwable $broken) {
            // The kind of the fault only: its words may hold an address or a key of the disk.
            $problems[] = 'the lists cannot be read ('.class_basename($broken).')';
            [$listed, $areWhole] = [null, false];
        }
        // Is a list lost, then what stood in it must not slip into a new one as something that was on its way.
        $settled = $areWhole ? $last?->subMinutes(self::ON_ITS_WAY_MINUTES) : $last?->addSecond();
        [$versions, $new] = $this->lookAtVersions($from, $listed, $settled, $problems);
        if ($from === null && $listed !== null && $written !== []) {
            array_push($problems, ...$this->emptiedOutsideOfLists($listed));
        }
        $cancelled = $this->lookAtCancels($from, $problems);

        // A look at some days only writes nothing: what was signed before them would seem forgotten to the next one.
        $isWritten = $since === null && $new !== [] && $this->write($new, $begun, $problems);

        return ['versions' => $versions, 'cancelled' => $cancelled, 'lists' => count($written), 'isFirstList' => $isWritten && $written === [], 'ended' => $ended, 'problems' => $problems];
    }

    /**
     * @param  non-empty-array<string, string>  $new
     * @param  list<string>  $problems
     */
    private function write(array $new, CarbonImmutable $begun, array &$problems): bool
    {
        try {
            $this->lists->write($new, $begun);

            return true;
        } catch (Throwable $broken) {
            $problems[] = 'the list of this night was not written ('.class_basename($broken).')';

            return false;
        }
    }

    /**
     * @param  array<string, string>  $written  name => hash
     * @param  list<string>  $problems
     * @return array{0: array<string, true>, 1: bool, 2: int} the versions that stand in a list we believe, whether every list is there, and how many
     *                                                        versions ended lawfully since the last one
     */
    private function lookAtLists(array $written, ?CarbonImmutable $last, ?CarbonImmutable $from, array &$problems): array
    {
        $listed = [];
        $ended = 0;
        $areWhole = true;
        $isAsked = fn (string $name): bool => $from === null || $this->lists->timeOf($name)?->lessThan($from) !== true;
        $there = array_filter($this->lists->onDisk(), $isAsked);
        foreach (array_diff($there, array_keys($written)) as $name) {
            $problems[] = "the list {$name} was not written by us";
        }
        foreach (array_filter($written, $isAsked, ARRAY_FILTER_USE_KEY) as $name => $hash) {
            $lines = in_array($name, $there, true) ? $this->lists->read($name, $hash) : null;
            if ($lines === null) {
                $problems[] = "the list {$name} ".(in_array($name, $there, true) ? 'was changed' : 'is gone');
                $areWhole = false;

                continue;
            }
            foreach (array_chunk($lines, self::AT_ONCE, true) as $some) {
                $ended += $this->compare($some, $name, $last, $problems);
            }
            foreach (array_keys($lines) as $id) {
                $listed[self::short($id)] = true;
            }
        }

        return [$listed, $areWhole, $ended];
    }

    /**
     * @param  array<string, string>  $lines  of one list
     * @param  list<string>  $problems
     * @return int how many of them ended lawfully since the last list
     */
    private function compare(array $lines, string $name, ?CarbonImmutable $last, array &$problems): int
    {
        // Emptied ones too: what no page shows must be the paper of the list all the same.
        $rows = PrescriptionVersion::query()->withoutGlobalScopes()->whereKey(array_keys($lines))->get(['id', 'seal_key_id', 'content_hash', 'record_hash', 'emptied_at'])->keyBy('id');
        $time = $this->lists->timeOf($name);
        $asked = [];
        foreach ($lines as $id => $line) {
            $row = $rows->get($id);
            if ($row !== null && self::line($row) !== $line) {
                $problems[] = "version {$id}: has other hashes than in the list of {$name}";
            } elseif ($row?->emptied_at !== null || $row === null) {
                $asked[$id] = $time;
            }
        }
        $lawful = $this->papers->lawful($asked, array_fill_keys($rows->keys()->all(), true));
        foreach (array_keys(array_diff_key($asked, $lawful)) as $id) {
            $problems[] = $rows->has($id) ? "version {$id}: was emptied and nothing says why" : "version {$id}: stands in the list of {$name} and is gone from the database";
        }

        return $last === null ? 0 : count(array_filter($lawful, static fn (CarbonImmutable $at): bool => $at->greaterThan($last)));
    }

    /**
     * Who empties a paper before the night has it in a list would hide it: no page shows it, and no line outside misses it.
     *
     * @param  array<string, true>  $listed
     * @return list<string>
     */
    private function emptiedOutsideOfLists(array $listed): array
    {
        return array_values(DB::table('prescription_versions')->whereNotNull('emptied_at')->whereNotNull('signed_at')->orderBy('id')->pluck('id')->map(strval(...))
            ->reject(static fn (string $id): bool => isset($listed[self::short($id)]))->map(static fn (string $id): string => "version {$id}: was emptied and stands in no list")->all());
    }

    /**
     * @param  array<string, true>|null  $listed  null: nobody knows, then nothing is new
     * @param  CarbonImmutable|null  $settled  what was signed before this must stand in a list; null before the first one
     * @param  list<string>  $problems
     * @return array{0: int, 1: array<string, string>} how many were looked at, and the lines for a new list
     */
    private function lookAtVersions(?CarbonImmutable $from, ?array $listed, ?CarbonImmutable $settled, array &$problems): array
    {
        $versions = 0;
        $new = [];
        foreach (PrescriptionVersion::query()->whereNotNull('signed_at')->when($from !== null, static fn ($q) => $q->where('signed_at', '>=', $from))
            ->lazyById(self::AT_ONCE) as $version) {
            $versions++;
            if (! $this->seal->holds($version)) {
                $problems[] = "version {$version->id}: the seal does not fit the words";
            } elseif ($listed === null || isset($listed[self::short($version->id)])) {
                continue;
            } elseif ($settled !== null && $version->signed_at?->lessThan($settled) === true) {
                $problems[] = "version {$version->id}: was signed before the last list and stands in none";
            } else {
                $new[$version->id] = self::line($version);
            }
        }

        return [$versions, $new];
    }

    /** @param  list<string>  $problems */
    private function lookAtCancels(?CarbonImmutable $from, array &$problems): int
    {
        $cancelled = 0;
        foreach ($this->trail->subjects('prescription_versions', 'prescription.cancelled', $from)->chunk(self::AT_ONCE) as $cancels) {
            $ids = $cancels->pluck('at', 'id');
            $rows = DB::table('prescription_versions as v')->join('prescriptions as p', 'p.id', '=', 'v.prescription_id')->whereIn('v.id', $ids->keys()->all())
                ->get(['v.id', 'v.status', 'v.cancelled_at', 'v.emptied_at', 'p.status as prescription_status', 'p.current_version_id'])->keyBy('id');
            // Weaker than the list outside: the moment of a cancel stands in the audit log, which is a table of this database too.
            $gone = $ids->filter(static fn (CarbonImmutable $at, string $id): bool => ! $rows->has($id) || $rows->get($id)->emptied_at !== null);
            $lawful = $this->papers->lawful($gone->all(), array_fill_keys($rows->keys()->all(), true));
            foreach ($ids->keys() as $id) {
                $cancelled++;
                $row = $rows->get($id);
                if ($row === null && isset($lawful[$id])) {
                    continue;
                }
                if ($row === null || $row->status !== 'cancelled' || $row->cancelled_at === null) {
                    $problems[] = "version {$id}: was cancelled and is ".($row->status ?? 'gone').' now';
                } elseif ($row->prescription_status !== 'cancelled' || $row->current_version_id !== $id) {
                    $problems[] = "version {$id}: was cancelled, but its prescription does not say so";
                } elseif ($row->emptied_at !== null && ! isset($lawful[$id])) {
                    $problems[] = "version {$id}: was cancelled, was emptied, and nothing says why";
                }
            }
        }

        return $cancelled;
    }

    private static function line(PrescriptionVersion $version): string
    {
        return implode(' ', [$version->seal_key_id, bin2hex((string) $version->content_hash), bin2hex((string) $version->record_hash)]);
    }

    /** 16 bytes instead of 36 letters: there are many. */
    private static function short(string $id): string
    {
        return (string) hex2bin(str_replace('-', '', $id));
    }
}
