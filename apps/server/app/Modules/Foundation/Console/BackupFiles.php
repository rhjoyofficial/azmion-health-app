<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Core\Time\Clock;
use App\Modules\Foundation\Backups\BackupBook;
use App\Modules\Foundation\Backups\BackupRefused;
use App\Modules\Foundation\Backups\FilesCopy;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('backup:files')]
#[Description('Copy new files, sealed as they are, to the second place')]
final class BackupFiles extends Command
{
    public function handle(BackupBook $book, FilesCopy $copy, Clock $clock): int
    {
        $since = $book->lastGood(BackupBook::FILES)?->started_at;
        $now = $clock->now();
        try {
            $run = $book->begin(BackupBook::FILES, 'files');
        } catch (BackupRefused $no) {
            $this->components->error($no->getMessage());

            return self::FAILURE;
        }
        $said = null;
        $moves = function () use ($book, $clock, $run, &$said): void {
            // Once a minute is enough, however many files there are.
            if ($said === null || $said->lessThan($clock->now()->subMinute())) {
                $book->stillGoing($run->id);
                $said = $clock->now();
            }
        };
        try {
            $done = $copy->add($since, $moves);
            $counts = ['copied' => $done['copied'], 'removed' => $copy->removeDeleted($since, $now, $book->keepDays(), $moves), 'missing' => $done['missing']];
        } catch (BackupRefused $taken) {
            $this->components->error($taken->getMessage());

            return self::FAILURE;
        } catch (Throwable $broken) {
            $book->fail($run->id, 'files_copy_broke');

            throw $broken;
        }
        $book->filesAreCopied($run->id, $counts, $now);
        $this->line("copied {$counts['copied']}, removed {$counts['removed']}, missing {$counts['missing']}");

        return $counts['missing'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
