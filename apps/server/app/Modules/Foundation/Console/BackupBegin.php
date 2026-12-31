<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Modules\Foundation\Backups\BackupBook;
use App\Modules\Foundation\Backups\BackupRefused;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Asked by the nightly program beside the app (infra/local/backup): one line of JSON, or nothing when nothing is to be done. */
#[Signature('backup:begin {what : database or drill}')]
#[Description('Which copy or restore it is now, for the program that does it')]
final class BackupBegin extends Command
{
    public function handle(BackupBook $book): int
    {
        try {
            $answer = match ($this->argument('what')) {
                'database' => $this->database($book),
                'drill' => $this->drill($book),
                default => throw new BackupRefused('what is database or drill'),
            };
        } catch (BackupRefused $no) {
            $this->components->error($no->getMessage());

            return self::FAILURE;
        }
        if ($answer !== null) {
            $this->line(json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function database(BackupBook $book): array
    {
        $run = $book->beginDatabase();

        return ['id' => $run->id, 'kind' => $run->kind, 'expire_days' => $book->expireFullAfterDays()];
    }

    /** @return array<string, mixed>|null */
    private function drill(BackupBook $book): ?array
    {
        $drill = $book->beginDrill();
        if ($drill === null) {
            return null;
        }
        $counted = $drill['copy']->row_counts;

        return ['id' => $drill['run']->id, 'kind' => $drill['run']->kind, 'label' => $drill['copy']->label, 'lsn' => $counted['lsn'] ?? null, 'taken_at' => $drill['copy']->data_until, 'expect' => ['tables' => $counted['tables'] ?? [], 'files_until' => $drill['files_until']]];
    }
}
