<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Contracts\Filesystem\Factory as Disks;
use Illuminate\Support\Facades\DB;

/**
 * The look of every night (plan-WP-17 decision 23): do words, hashes and seal of every signed version still belong together, and is
 * everything the audit log calls cancelled still cancelled? The seal does not cover the state, so the second question is the only one
 * that finds a cancelled prescription that was made valid again in the database.
 *
 * It also writes the hashes of what was signed into a file outside the database, one line for each version. After a stolen key this list
 * says which seals were there before the theft.
 */
final readonly class SealCheck
{
    private const int AT_ONCE = 500;

    public function __construct(private WordsSeal $seal, private Disks $disks, private Clock $clock) {}

    /** @return array{versions: int, cancelled: int, problems: list<string>} */
    public function run(?string $since = null): array
    {
        $from = $since === null ? null : DhakaTime::dayStart($since);
        $problems = [];
        $versions = 0;
        $lines = [];
        $yesterday = $this->clock->now()->subDay();
        foreach (PrescriptionVersion::query()->whereNotNull('signed_at')->when($from !== null, static fn ($q) => $q->where('signed_at', '>=', $from))
            ->lazyById(self::AT_ONCE) as $version) {
            $versions++;
            if (! $this->seal->holds($version)) {
                $problems[] = "version {$version->id}: the seal does not fit the words";
            }
            if ($version->signed_at?->greaterThanOrEqualTo($yesterday) === true) {
                $lines[] = implode(' ', [$version->id, $version->seal_key_id, bin2hex((string) $version->content_hash), bin2hex((string) $version->record_hash)]);
            }
        }
        $cancelled = 0;
        foreach (DB::table('audit_logs as a')->leftJoin('prescription_versions as v', 'v.id', '=', 'a.subject_id')
            ->where('a.subject_type', 'prescription_versions')->where('a.action', 'prescription.cancelled')
            ->when($from !== null, static fn ($q) => $q->where('a.occurred_at', '>=', $from))
            ->select(['a.id', 'a.subject_id', 'v.status', 'v.cancelled_at'])->orderBy('a.id')->lazy(self::AT_ONCE) as $row) {
            $cancelled++;
            if ($row->status !== 'cancelled' || $row->cancelled_at === null) {
                $problems[] = "version {$row->subject_id}: was cancelled and is ".($row->status ?? 'gone').' now';
            }
        }
        if ($lines !== []) {
            $this->writeDown($lines);
        }

        return ['versions' => $versions, 'cancelled' => $cancelled, 'problems' => $problems];
    }

    /** @param  list<string>  $lines */
    private function writeDown(array $lines): void
    {
        $this->disks->disk((string) config('core.rx_seal.list_disk'))
            ->put('rx-seals/'.$this->clock->now()->format('Y-m-d-His').'.txt', implode("\n", $lines)."\n");
    }
}
