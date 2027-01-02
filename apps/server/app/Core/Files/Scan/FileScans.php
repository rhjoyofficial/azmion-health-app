<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

use App\Core\Audit\AuditLogger;
use App\Core\Files\Events\FileScanned;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Health\Checks\ScannerCheck;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Has files scanned and writes down what was said (plan-WP-25 decision 25). Only in a worker: the web server has no way to the scanner.
 *
 * A file is claimed before it is read, so two workers never scan the same one; a worker that dies lets go of it after CLAIM_MINUTES. When the
 * scanner is away that is no failure of the file: it waits a minute and is asked again.
 */
final readonly class FileScans
{
    /** The most one file may take: to send it, and core.scanner.answer_seconds until the answer. */
    public const int MOST_SECONDS = 150;

    private const int CLAIM_MINUTES = 5;

    private const int MOST_WAIT_MINUTES = 60;

    private const string TIME = 'Y-m-d H:i:s.uP';

    public function __construct(
        private Scanner $scanner,
        private FileStore $files,
        private ScanAge $age,
        private ScannerProof $proof,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /** Scans this file now when it waits or its last look is too old, and says how it stands. */
    public function look(string $fileId): ScanState
    {
        $file = StoredFile::query()->findOrFail($fileId);
        if ($file->isDeleted() || ! $this->claim($file)) {
            return $file->refresh()->scan_state;
        }
        $signatures = null;
        try {
            $signatures = $this->signatures();
            $verdict = $this->scanner->scan($this->files->inspect($file));
        } catch (ScannerUnavailable $away) {
            // It was there a moment ago and gave up over this file: later and later, or one bad file would end it again every minute.
            $signatures === null ? $this->waitAgain($file, 1, false) : $this->waitLonger($file);
            Log::warning('files: a file waits, the scanner gave no verdict', ['file' => $file->id, 'why' => $away->getMessage()]);

            return ScanState::Waiting;
        } catch (Throwable $broken) {
            // The file itself cannot be read: later and later, and the others go on.
            $this->waitLonger($file);
            report($broken);

            return ScanState::Waiting;
        }

        return $this->keep($file, $verdict, $signatures);
    }

    /** What waits, the longest first. When the scanner is away nothing is touched. */
    public function lookAtWaiting(int $most, int $seconds): void
    {
        $began = hrtime(true);
        try {
            $this->signatures();
        } catch (ScannerUnavailable $away) {
            Log::warning('files: the scanner is not there, files wait', ['why' => $away->getMessage()]);

            return;
        }
        $ids = StoredFile::query()->where('scan_state', ScanState::Waiting->value)->whereNull('deleted_at')->where('scan_next_at', '<=', $this->now())
            ->orderBy('scan_next_at')->orderBy('id')->limit($most)->pluck('id');
        foreach ($ids as $id) {
            if (hrtime(true) - $began > $seconds * 1_000_000_000) {
                return;
            }
            $this->look((string) $id);
        }
    }

    /**
     * What the scanner knows now, written down for the health page. Signatures that are too old are as good as none, and so is a scanner that
     * passes files over.
     *
     * @throws ScannerUnavailable
     */
    private function signatures(): Signatures
    {
        $signatures = $this->scanner->signatures();
        $isSound = $this->proof->holds($this->scanner, $signatures->version);
        Cache::put(ScannerCheck::SEEN, ['at' => $this->clock->now()->getTimestamp(), 'made' => $signatures->madeAt->getTimestamp(), 'sound' => $isSound], ScannerCheck::KEPT_SECONDS);
        if (! $isSound) {
            throw new ScannerUnavailable('the scanner says clean to what it did not read to the end, or does not find the test text');
        }
        if (! $this->age->mayJudge($signatures->madeAt)) {
            throw new ScannerUnavailable('the signatures of the scanner are too old');
        }

        return $signatures;
    }

    /** One statement: whoever changes the row has the file. */
    private function claim(StoredFile $file): bool
    {
        $until = $this->clock->now()->utc()->addMinutes(self::CLAIM_MINUTES)->format(self::TIME);

        return DB::update(<<<'SQL'
            UPDATE files SET scan_state = 'waiting', scan_next_at = ?
            WHERE id = ? AND deleted_at IS NULL
              AND ((scan_state = 'waiting' AND scan_next_at <= ?) OR (scan_state = 'clean' AND scan_signatures_at < ?))
            SQL, [$until, $file->id, $this->now(), $this->age->stillGood()->format(self::TIME)]) === 1;
    }

    private function waitLonger(StoredFile $file): void
    {
        $this->waitAgain($file, min(self::MOST_WAIT_MINUTES, 2 ** min(10, $file->scan_tries + 1)), true);
    }

    private function waitAgain(StoredFile $file, int $minutes, bool $isFailure): void
    {
        DB::update("UPDATE files SET scan_next_at = ?, scan_tries = least(scan_tries + ?, 1000) WHERE id = ? AND scan_state = 'waiting'",
            [$this->clock->now()->utc()->addMinutes($minutes)->format(self::TIME), $isFailure ? 1 : 0, $file->id]);
    }

    private function keep(StoredFile $file, Verdict $verdict, Signatures $signatures): ScanState
    {
        $state = $verdict->state;
        $isFirst = $file->scanned_at === null;
        DB::transaction(function () use ($file, $verdict, $signatures, $state, $isFirst): void {
            $changed = DB::update(<<<'SQL'
                UPDATE files SET scan_state = ?, scan_next_at = NULL, scan_tries = 0, scanned_at = ?, scan_signatures = ?, scan_signatures_at = ?, scan_found = ?
                WHERE id = ? AND scan_state = 'waiting' AND deleted_at IS NULL
                SQL, [$state->value, $this->now(), $signatures->version, $signatures->madeAt->utc()->format(self::TIME), $verdict->found, $file->id]);
            if ($changed === 0) {
                return;
            }
            if ($state->isStopped()) {
                $this->audit->audit("file.{$state->value}", $file, ['scan_state' => ScanState::Waiting->value], ['scan_state' => $state->value, 'scan_found' => $verdict->found]);
            }
            DB::afterCommit(static fn () => FileScanned::dispatch($file->id, $state, $isFirst));
        });

        return $file->refresh()->scan_state;
    }

    private function now(): string
    {
        return $this->clock->now()->utc()->format(self::TIME);
    }
}
