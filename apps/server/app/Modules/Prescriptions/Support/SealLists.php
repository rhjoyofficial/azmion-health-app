<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Factory as Disks;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The lists of what was signed, outside the database (plan-WP-17 decision 23): one line for each version with its key and both hashes. A list is
 * written once and never touched again. The audit log, which nobody can change unseen, holds the name and the hash of each one: a list
 * that is gone, changed or not ours is seen by that. The disks do not throw, they answer false, so every answer is looked at.
 */
final readonly class SealLists
{
    private const string FOLDER = 'rx-seals';

    private const string WRITTEN = 'prescription.seal_list_written';

    private const string TIME = 'Y-m-d-His';

    public function __construct(private Disks $disks, private AuditLogger $audit) {}

    /** @return array<string, string> name => hash of every list we wrote, the oldest first */
    public function written(): array
    {
        $lists = [];
        foreach (DB::table('audit_logs')->where('subject_type', 'prescription_versions')->where('action', self::WRITTEN)->orderBy('id')->pluck('after') as $after) {
            /** @var array{list_file: string, list_sha256: string} $list */
            $list = json_decode((string) $after, true, flags: JSON_THROW_ON_ERROR);
            $lists[$list['list_file']] = $list['list_sha256'];
        }

        return $lists;
    }

    /** @return list<string> the names of what lies there, ours or not */
    public function onDisk(): array
    {
        return array_values(array_map(basename(...), $this->disk()->files(self::FOLDER)));
    }

    /** When the look began that wrote this list; null when the name is none of ours. */
    public function timeOf(string $name): ?CarbonImmutable
    {
        return preg_match('/\A(\d{4}-\d{2}-\d{2}-\d{6})-[a-z0-9]{8}\.txt\z/', $name, $time) === 1
            ? CarbonImmutable::createFromFormat(self::TIME, $time[1], 'UTC') : null;
    }

    /** @return array<string, string>|null id of the version => key and hashes; null when this is not the text we wrote */
    public function read(string $name, string $hash): ?array
    {
        $text = $this->disk()->get(self::FOLDER.'/'.$name);
        if ($text === null || ! hash_equals($hash, hash('sha256', $text))) {
            return null;
        }
        $lines = [];
        foreach (explode("\n", rtrim($text, "\n")) as $line) {
            [$id, $rest] = explode(' ', $line, 2);
            $lines[$id] = $rest;
        }

        return $lines;
    }

    /**
     * Writes a new list, reads it back and puts its hash into the audit log: all of it or nothing.
     *
     * @param  non-empty-array<string, string>  $lines  id of the version => key and hashes
     * @param  CarbonImmutable  $begun  when the look began: what was signed later may stand in it, what was signed before does
     *
     * @throws Throwable the list is not there
     */
    public function write(array $lines, CarbonImmutable $begun): void
    {
        $text = implode('', array_map(static fn (string $id, string $line): string => "{$id} {$line}\n", array_keys($lines), $lines));
        $name = $begun->utc()->format(self::TIME).'-'.strtolower(Str::random(8)).'.txt';
        $path = self::FOLDER.'/'.$name;
        try {
            DB::transaction(function () use ($lines, $text, $name, $path): void {
                // The log knows subjects with a row only: the last version of the list stands for it.
                $subject = PrescriptionVersion::query()->findOrFail(array_key_last($lines));
                $this->audit->audit(self::WRITTEN, $subject, after: ['list_file' => $name, 'list_line_count' => count($lines), 'list_sha256' => hash('sha256', $text)]);
                if ($this->disk()->put($path, $text) !== true || $this->disk()->get($path) !== $text) {
                    throw new RuntimeException('the disk did not take the list');
                }
            });
        } catch (Throwable $broken) {
            // A half list would be reported as not ours. Where nothing can be deleted it stays, and is reported.
            rescue(fn () => $this->disk()->delete($path), report: false);
            throw $broken;
        }
    }

    private function disk(): Filesystem
    {
        return $this->disks->disk((string) config('core.rx_seal.list_disk'));
    }
}
