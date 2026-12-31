<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Audit\AuditSealer;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Backups\FilesCopy;
use App\Modules\Foundation\Backups\RestoreCheck;
use App\Modules\Foundation\Backups\TableCounts;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Core\Ledger\LedgerFixtures;
use Tests\Support\AccessFixtures;
use Tests\Support\LocalBuckets;

/*
 * What the weekly restore looks at (plan-WP-25 decision 6). Whatever would keep the app from living on the copy turns it red: the check is
 * worth nothing if it says yes to a copy with a changed row, a lost file or the wrong key. The restore itself runs in infra/local/backup.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    LocalBuckets::use();
    config(['core.backup.outside_disk' => 'outside']);
    $this->copies = Storage::fake('outside');
    $user = User::factory()->withPhone()->create();
    $this->person = Person::factory()->create(['user_id' => $user->id]);
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, 'sugar 8.1');
    rewind($stream);
    $this->file = app(FileStore::class)->storeGenerated(ObjectPath::vault($this->person->id), $stream, 'application/pdf', ownerPersonId: $this->person->id);
    Artisan::call('backup:files');
    app(AuditContext::class)->setActorRole('adm');
    app(AuditLogger::class)->audit('person.changed', $this->person, [], ['display_name' => 'x']);
    $this->clock->advance('1 day');
    app(AuditSealer::class)->sealThrough('2027-01-15');
    $this->takenAt = $this->clock->now();
    $this->tables = TableCounts::now(DB::connection());
});

/** @return array<string, mixed> */
function w25r_check(object $test): array
{
    app()->forgetInstance(FileStore::class);

    return app(RestoreCheck::class)->run($test->tables, $test->takenAt, $test->takenAt);
}

it('says yes to a whole copy, and what it looked at', function (): void {
    $proof = w25r_check($this);

    expect($proof['problems'])->toBe([])->and($proof)->toMatchArray(['tables' => count($this->tables), 'rows' => array_sum($this->tables), 'files' => 1, 'opened' => 1, 'audit_days' => 1])
        ->and($proof['columns'])->toBeGreaterThan(0);
});

it('stays right when it looks days later: the days after the copy have no seal in it', function (): void {
    $this->clock->advance('6 days');

    expect(w25r_check($this)['problems'])->toBe([]);
});

it('names the table whose rows are not all there', function (): void {
    DB::table('service_checks')->insert(['service' => 'web', 'checked_at' => '2027-01-15 06:00+00', 'ok' => true]);
    $this->tables['gone_table'] = 4;

    expect(w25r_check($this)['problems'])->toBe(['rows' => ['service_checks' => [0, 1], 'gone_table' => [4, null]]]);
});

it('sees one changed row of the audit trail', function (): void {
    DB::statement('ALTER TABLE audit_logs DISABLE TRIGGER USER');
    DB::table('audit_logs')->update(['action' => 'person.kept']);

    expect(w25r_check($this)['problems'])->toHaveKey('audit');
});

it('sees a ledger that does not add up', function (): void {
    LedgerFixtures::seedChart();
    $entry = (string) Str::uuid7();
    DB::table('journal_entries')->insert(['id' => $entry, 'book' => 'money_bdt', 'kind' => 'correction', 'source_type' => 'test', 'source_id' => $entry, 'occurred_at' => now()]);
    DB::table('journal_lines')->insert(['entry_id' => $entry, 'account_id' => LedgerFixtures::account('1000-bank'), 'debit_amount' => 5, 'credit_amount' => 0]);
    $this->tables = TableCounts::now(DB::connection());

    expect(w25r_check($this)['problems'])->toBe(['ledger' => 1]);
});

it('sees a file that is not among the copies, and one that was spoiled', function (): void {
    $path = FilesCopy::path($this->file);
    $sealed = (string) $this->copies->get($path);
    $this->copies->put($path, substr($sealed, 0, -1).chr(ord($sealed[-1]) ^ 1));
    LocalBuckets::disk($this->file->bucket)->put($this->file->object_key, (string) $this->copies->get($path));
    expect(w25r_check($this)['problems'])->toBe(['files_spoiled' => 1]);

    $this->copies->delete($path);
    expect(w25r_check($this)['problems'])->toBe(['files_missing' => 1]);
});

it('asks for no file that came after the last copy of the files', function (): void {
    $this->copies->delete(FilesCopy::path($this->file));

    expect(app(RestoreCheck::class)->run($this->tables, $this->takenAt, $this->file->created_at)['problems'])->toBe([]);
});

it('is red with the wrong key: nothing opens', function (): void {
    Crypt::swap(new Encrypter(random_bytes(32), 'aes-256-cbc'));

    expect(w25r_check($this)['problems'])->toHaveKeys(['columns', 'nothing_opened', 'files_spoiled']);
});

it('never looks at a database that is not started as a restored copy', function (): void {
    expect(Artisan::call('restore:check', ['expect' => '{}']))->toBe(2)->and(Artisan::output())->toContain('not a restored copy');
});
