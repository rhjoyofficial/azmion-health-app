<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Whether we could come back from a lost server today (plan-WP-25 decisions 2, 6 and 19). A copy that is not made, and one that nobody has
 * tried to restore, are both no backup.
 */
final readonly class BackupsCheck implements HealthCheck
{
    public const string DATABASE = 'backup_database';

    public const string FILES = 'backup_files';

    public const string RESTORE = 'backup_restore';

    public const string DELETIONS = 'backup_deletions';

    public const array ALL = [self::DATABASE, self::FILES, self::RESTORE, self::DELETIONS];

    /** A night, and two hours for a late one. */
    private const int DATABASE_HOURS = 26;

    /** Every hour one; two may be missed while a new version goes live. */
    private const int HOURLY_HOURS = 3;

    private const int DRILL_HOURS = 8 * 24;

    public function __construct(private Clock $clock, private RestoreDoor $door) {}

    public function name(): string
    {
        return 'backups';
    }

    public function run(): void
    {
        $red = $this->red();
        if ($red !== []) {
            throw new RuntimeException('backups: '.implode(', ', $red));
        }
    }

    /** @return array<string, string> which of ALL are red, and why in a few words */
    public function red(): array
    {
        return array_filter([
            self::DATABASE => $this->runs([BackupBook::FULL, BackupBook::DIFFERENCE], self::DATABASE_HOURS, 'the copy of the database') ?? $this->runningLog(),
            self::FILES => $this->runs([BackupBook::FILES], self::HOURLY_HOURS, 'the copy of the files'),
            self::RESTORE => $this->runs([BackupBook::DRILL], self::DRILL_HOURS, 'the weekly restore'),
            self::DELETIONS => $this->deletions(),
        ]);
    }

    /** @param  list<string>  $kinds */
    private function runs(array $kinds, int $hours, string $what): ?string
    {
        $last = BackupRun::query()->whereIn('kind', $kinds)->where('status', '<>', 'running')->orderByDesc('started_at')->first();

        return match (true) {
            $last === null => "{$what} was never made",
            $last->status === 'failed' => "{$what} failed",
            $last->started_at->lessThan($this->clock->now()->subHours($hours)) => "{$what} is too old",
            default => null,
        };
    }

    /** Between two nights the log of the database carries what is new. The database itself counts what it could not hand over. */
    private function runningLog(): ?string
    {
        if (DB::scalar('SHOW archive_mode') === 'off') {
            return 'the running log is not kept';
        }

        return (bool) DB::scalar('SELECT last_failed_time IS NOT NULL AND (last_archived_time IS NULL OR last_failed_time > last_archived_time) FROM pg_stat_archiver')
            ? 'the running log does not reach the copies' : null;
    }

    private function deletions(): ?string
    {
        $until = DB::table('deletion_shipments')->max('until');

        if (! is_string($until)) {
            return 'the list of deletions was never sent out';
        }

        return match ($this->door->look()) {
            DoorState::Away => 'the list of deletions cannot be reached',
            DoorState::Broken => 'the list of deletions is not whole',
            DoorState::CameBack => 'the database came back from a copy',
            DoorState::Open => CarbonImmutable::parse($until)->lessThan($this->clock->now()->subHours(self::HOURLY_HOURS)) ? 'the list of deletions is too old' : null,
        };
    }
}
