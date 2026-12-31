<?php

declare(strict_types=1);

use App\Core\Sheets\SheetFolder;
use App\Core\Time\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * The folder a table is written in, for as long as that takes. It may hold whole account numbers, and a process that is killed cleans nothing
 * up: so what is older than an hour goes, and only that (word of main, 31 December).
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->parent = storage_path('framework/cache/test-sheets-'.bin2hex(random_bytes(6)));
    config(['sheets.folder' => $this->parent]);
    // One that was left behind, made at this moment.
    $this->left = function (string $at, string $kind = 'bank-list'): string {
        $folder = "{$this->parent}/{$kind}-".strtolower((string) Str::uuid7(CarbonImmutable::parse($at, 'UTC')));
        File::ensureDirectoryExists("{$folder}/parts");
        file_put_contents("{$folder}/parts/sheet1.xml", '0001234567890');

        return $folder;
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->parent);
    File::deleteDirectory("{$this->parent}-other");
});

it('is there while the table is written, for nobody else to read, and gone after it', function (): void {
    $seen = app(SheetFolder::class)->during('bank-list', function (string $folder): string {
        expect(is_dir($folder))->toBeTrue()->and(dirname($folder))->toBe($this->parent)->and(basename($folder))->toMatch('/^bank-list-[0-9a-f-]{36}$/')
            ->and(fileperms($folder) & 0777)->toBe(0700)->and(fileperms($this->parent) & 0777)->toBe(0700);
        file_put_contents("{$folder}/list", '1');

        return $folder;
    });

    expect(is_dir($seen))->toBeFalse()->and(fn () => app(SheetFolder::class)->during('report', fn () => throw new RuntimeException('full')))->toThrow(RuntimeException::class)
        ->and(File::directories($this->parent))->toBe([]);
});

it('takes away what a killed process left more than an hour ago, and nothing younger', function (): void {
    $old = [($this->left)('2027-01-15 04:59:59'), ($this->left)('2027-01-14 05:00:00', 'report')];
    $young = [($this->left)('2027-01-15 05:00:01'), ($this->left)('2027-01-15 05:59:00', 'report')];
    app(SheetFolder::class)->sweep();

    expect(array_filter($old, is_dir(...)))->toBe([])->and(array_filter($young, is_dir(...)))->toBe($young);
});

it('leaves every other name alone, what lies deeper, and follows no link', function (): void {
    $id = strtolower((string) Str::uuid7(CarbonImmutable::parse('2027-01-01', 'UTC')));
    $kept = ["{$this->parent}/data", "{$this->parent}/bank-list", "{$this->parent}/my-bank-list-{$id}", "{$this->parent}/report-{$id}-2", "{$this->parent}/data/report-{$id}", "{$this->parent}-other/bank-list-{$id}"];
    array_map(static fn (string $one) => File::ensureDirectoryExists($one), $kept);
    file_put_contents("{$this->parent}-other/bank-list-{$id}/list", '1');
    file_put_contents($file = "{$this->parent}/report-{$id}", 'a file, no folder');
    symlink("{$this->parent}-other/bank-list-{$id}", "{$this->parent}/bank-list-{$id}");
    // An old one that holds a link: the link goes, what it points at stays.
    $old = ($this->left)('2027-01-01');
    symlink("{$this->parent}-other", "{$old}/out");
    app(SheetFolder::class)->sweep();

    expect(array_filter($kept, is_dir(...)))->toBe($kept)->and(is_file($file))->toBeTrue()->and(is_link("{$this->parent}/bank-list-{$id}"))->toBeTrue()
        ->and(is_dir($old))->toBeFalse()->and(is_file("{$this->parent}-other/bank-list-{$id}/list"))->toBeTrue();
});

it('has nothing to do where no table was ever written', function (): void {
    app(SheetFolder::class)->sweep();

    expect(is_dir($this->parent))->toBeFalse();
});
