<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\DhakaTime;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The look of every night (plan-WP-17 decision 23), in three questions:
 * - Do words, hashes and seal of every signed version still belong together?
 * - Does every line of the lists outside the database still stand in it, with the same key and hashes? No seal can tell that a row is gone, or
 *   that it was sealed anew with a stolen key. A signed version is never deleted lawfully; if that ever changes, its trace is asked here.
 * - Is everything the audit log calls cancelled still cancelled? The seal does not cover the state.
 *
 * Then it writes down what stands in no list yet. Not "the last 24 hours": so a missed night is caught up, and a signature that was being
 * written while we looked comes the night after.
 */
final readonly class SealCheck
{
    private const int AT_ONCE = 500;

    /** A signature may be on its way while the lists are written; longer than this no transaction lives. */
    private const int ON_ITS_WAY_MINUTES = 60;

    public function __construct(private WordsSeal $seal, private SealLists $lists) {}

    /** @return array{versions: int, cancelled: int, lists: int, problems: list<string>} */
    public function run(?string $since = null): array
    {
        $from = $since === null ? null : DhakaTime::dayStart($since);
        $problems = [];
        $listed = [];
        $lists = 0;
        $last = null;
        $areListsKnown = true;
        try {
            foreach ($this->lists->names() as $path => $writtenAt) {
                if ($writtenAt !== null && $from !== null && $writtenAt->lessThan($from)) {
                    continue;
                }
                $lines = $writtenAt === null ? null : $this->lists->read($path);
                if ($lines === null) {
                    $problems[] = 'the list '.basename($path).' cannot be read';

                    continue;
                }
                $lists++;
                $last = $writtenAt;
                foreach (array_chunk($lines, self::AT_ONCE, true) as $some) {
                    array_push($problems, ...$this->compare($some, basename($path)));
                }
                foreach (array_keys($lines) as $id) {
                    $listed[self::short($id)] = true;
                }
            }
        } catch (Throwable $broken) {
            // The kind of the fault only: its words may hold an address or a key of the disk.
            $problems[] = 'the lists cannot be read ('.class_basename($broken).')';
            $areListsKnown = false;
        }

        [$versions, $new] = $this->look($from, $listed, $last, $areListsKnown, $problems);
        $cancelled = $this->lookAtCancels($from, $problems);
        // Without the old lists nobody knows what is new: then nothing is written, and the next night does it.
        if ($areListsKnown && $new !== [] && ! $this->lists->write($new)) {
            $problems[] = 'the list of this night was not written';
        }

        return ['versions' => $versions, 'cancelled' => $cancelled, 'lists' => $lists, 'problems' => $problems];
    }

    /**
     * @param  array<string, string>  $lines  of one list
     * @return list<string>
     */
    private function compare(array $lines, string $name): array
    {
        $problems = [];
        $rows = PrescriptionVersion::query()->whereKey(array_keys($lines))->get(['id', 'seal_key_id', 'content_hash', 'record_hash'])->keyBy('id');
        foreach ($lines as $id => $line) {
            $row = $rows->get($id);
            if ($row === null) {
                $problems[] = "version {$id}: stands in the list of {$name} and is gone from the database";
            } elseif (self::line($row) !== $line) {
                $problems[] = "version {$id}: has other hashes than in the list of {$name}";
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, true>  $listed
     * @param  list<string>  $problems
     * @return array{0: int, 1: array<string, string>} how many were looked at, and the lines that stand in no list yet
     */
    private function look(?CarbonImmutable $from, array $listed, ?CarbonImmutable $last, bool $areListsKnown, array &$problems): array
    {
        $versions = 0;
        $new = [];
        $settled = $last?->subMinutes(self::ON_ITS_WAY_MINUTES);
        foreach (PrescriptionVersion::query()->whereNotNull('signed_at')->when($from !== null, static fn ($q) => $q->where('signed_at', '>=', $from))
            ->lazyById(self::AT_ONCE) as $version) {
            $versions++;
            if (! $this->seal->holds($version)) {
                $problems[] = "version {$version->id}: the seal does not fit the words";
            }
            if (! $areListsKnown || isset($listed[self::short($version->id)])) {
                continue;
            }
            $new[$version->id] = self::line($version);
            if ($settled !== null && $version->signed_at?->lessThan($settled) === true) {
                $problems[] = "version {$version->id}: was signed before the last list and stands in none";
            }
        }

        return [$versions, $new];
    }

    /** @param  list<string>  $problems */
    private function lookAtCancels(?CarbonImmutable $from, array &$problems): int
    {
        $cancelled = 0;
        foreach (DB::table('audit_logs as a')->leftJoin('prescription_versions as v', 'v.id', '=', 'a.subject_id')
            ->leftJoin('prescriptions as p', 'p.id', '=', 'v.prescription_id')
            ->where('a.subject_type', 'prescription_versions')->where('a.action', 'prescription.cancelled')
            ->when($from !== null, static fn ($q) => $q->where('a.occurred_at', '>=', $from))
            ->select(['a.id', 'a.subject_id', 'v.status', 'v.cancelled_at', 'p.status as prescription_status', 'p.current_version_id'])
            ->orderBy('a.id')->lazy(self::AT_ONCE) as $row) {
            $cancelled++;
            if ($row->status !== 'cancelled' || $row->cancelled_at === null) {
                $problems[] = "version {$row->subject_id}: was cancelled and is ".($row->status ?? 'gone').' now';
            } elseif ($row->prescription_status !== 'cancelled' || $row->current_version_id !== $row->subject_id) {
                $problems[] = "version {$row->subject_id}: was cancelled, but its prescription does not say so";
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
