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
        try {
            $done = $copy->add($since);
            $counts = ['copied' => $done['copied'], 'removed' => $copy->removeDeleted($since, $now, $book->keepDays()), 'missing' => $done['missing']];
        } catch (Throwable $broken) {
            $book->fail($run->id, 'files_copy_broke');

            throw $broken;
        }
        $book->filesAreCopied($run->id, $counts, $now);
        $this->line("copied {$counts['copied']}, removed {$counts['removed']}, missing {$counts['missing']}");

        return $counts['missing'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
