<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Core\Files\BucketDisks;
use App\Core\Files\FileStore;
use App\Modules\Foundation\Backups\FilesCopy;
use App\Modules\Foundation\Backups\RestoreCheck;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;

/** Runs in a container of its own that reaches the restored database and the copied files, and nothing else. */
#[Signature('restore:check {expect : what backup:begin drill gave, as JSON}')]
#[Description('Look at a restored copy and print the proof')]
final class RestoreCheckCommand extends Command
{
    /** The restored database is started under this name. The living one has another, so this command never looks at it by mistake. */
    public const string CLUSTER = 'dorodi-drill';

    public function handle(Container $app): int
    {
        if (DB::scalar('SHOW cluster_name') !== self::CLUSTER) {
            $this->components->error('this is not a restored copy');

            return self::INVALID;
        }
        /** @var array{expect: array{tables: array<string, int>, files_until: string|null}, taken_at: string} $given */
        $given = json_decode((string) $this->argument('expect'), true, flags: JSON_THROW_ON_ERROR);
        $this->readFilesFromTheCopies($app);
        $until = $given['expect']['files_until'];
        $proof = $app->make(RestoreCheck::class)->run($given['expect']['tables'], CarbonImmutable::parse($given['taken_at']), $until === null ? null : CarbonImmutable::parse($until));
        $this->line(json_encode($proof, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $proof['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }

    private function readFilesFromTheCopies(Container $app): void
    {
        $root = rtrim((string) config('filesystems.disks.'.config('core.backup.outside_disk').'.root'), '/');
        foreach (FilesCopy::BUCKETS as $bucket) {
            config(["filesystems.disks.copy-{$bucket->value}" => ['driver' => 'local', 'root' => "{$root}/files/{$bucket->value}"], "core.files.disks.{$bucket->value}" => "copy-{$bucket->value}"]);
        }
        $app->forgetInstance(BucketDisks::class);
        $app->forgetInstance(FileStore::class);
    }
}
