<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Models\User;
use App\Modules\Foundation\Backups\BackupRefused;
use App\Modules\Foundation\Backups\OutsideLogAway;
use App\Modules\Foundation\Backups\OutsideLogBroken;
use App\Modules\Foundation\Backups\Replay;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;

#[Signature('restore:replay {--stopped-at= : when the lost system took its last request, as 2027-01-15T14:05+06:00}
    {--by= : mail address of the admin who opens although something is unknown or left} {--reason= : why, for the audit log}')]
#[Description('After a restore: delete again what was deleted since the copy, then open the app')]
final class RestoreReplay extends Command
{
    public function handle(Replay $replay, Application $app): int
    {
        if (! $app->isDownForMaintenance()) {
            $this->components->error('The app is open. Shut it first: php artisan down');

            return self::INVALID;
        }
        try {
            $stoppedAt = CarbonImmutable::createFromFormat('!Y-m-d\TH:iP', (string) $this->option('stopped-at'));
        } catch (InvalidFormatException) {
            $stoppedAt = null;
        }
        if ($stoppedAt === null) {
            $this->components->error('Say --stopped-at, for example 2027-01-15T14:05+06:00. Not known exactly: take the later time.');

            return self::INVALID;
        }
        $confirmed = $this->confirmed();
        if ($confirmed === false) {
            $this->components->error('--by is the mail address of an active admin, and --reason says why in ten letters or more.');

            return self::INVALID;
        }
        try {
            $result = $replay->run($stoppedAt, $confirmed);
        } catch (OutsideLogBroken|OutsideLogAway|BackupRefused $no) {
            $this->components->error($no->getMessage());
            $this->line('The app stays shut.');

            return self::FAILURE;
        }
        $this->line(json_encode($result->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        if (! $result->opens) {
            $this->components->error('The app stays shut.'.($result->mayBeConfirmed() ? ' An admin may open it with --by and --reason.' : ''));

            return self::FAILURE;
        }
        $this->call('up');

        return self::SUCCESS;
    }

    /** @return array{by: User, reason: string}|false|null null: nobody confirms anything */
    private function confirmed(): array|false|null
    {
        $reason = trim((string) $this->option('reason'));
        $mail = strtolower(trim((string) $this->option('by')));
        if ($reason === '' && $mail === '') {
            return null;
        }
        $admin = array_find(SecurityNotices::activeAdmins(), static fn (User $admin): bool => $mail !== '' && strtolower((string) $admin->email) === $mail);

        return $admin === null || mb_strlen($reason) < 10 ? false : ['by' => $admin, 'reason' => $reason];
    }
}
