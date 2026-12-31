<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Modules\Foundation\Backups\BackupBook;
use App\Modules\Foundation\Backups\BackupRefused;
use App\Modules\Foundation\Backups\NoQuietMoment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Told by the nightly program beside the app how its run ended. */
#[Signature('backup:end {run : the id that backup:begin gave} {--label= : the name of the copy in its store} {--size=0 : its bytes}
    {--proof= : what restore:check printed} {--failed= : one short word: why it failed}')]
#[Description('How a copy or a restore ended')]
final class BackupEnd extends Command
{
    public function handle(BackupBook $book): int
    {
        $id = (string) $this->argument('run');
        try {
            match (true) {
                is_string($this->option('failed')) => $book->fail($id, $this->option('failed')),
                is_string($this->option('proof')) => $book->restoreIsChecked($id, $this->proof($this->option('proof'))),
                is_string($this->option('label')) && $this->option('label') !== '' => $book->databaseIsCopied($id, $this->option('label'), (int) $this->option('size')),
                default => throw new BackupRefused('say --label, --proof or --failed'),
            };
        } catch (NoQuietMoment) {
            $book->fail($id, 'no_quiet_moment');
            $this->components->error('nobody stopped writing for a moment');

            return self::FAILURE;
        } catch (BackupRefused $no) {
            $this->components->error($no->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function proof(string $text): array
    {
        $proof = json_decode($text, true);

        return is_array($proof) && is_array($proof['problems'] ?? null) ? $proof : throw new BackupRefused('this is no proof of restore:check');
    }
}
