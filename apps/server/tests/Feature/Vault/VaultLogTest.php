<?php

declare(strict_types=1);

use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decision 17: the title of a paper and a search word never enter a log line. The framework writes the values of a
 * statement into the message of a database error, so a full disk alone would have been enough. Through the real routes, read
 * from a real log file.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->url = "/api/v1/profiles/{$this->person->id}/vault-items";
    $this->file = sys_get_temp_dir().'/vault-log-'.Str::random(8).'.log';
    // As in production: with debug on, the framework itself puts the statement into the answer.
    config(['app.debug' => false, 'logging.default' => 'single', 'logging.channels.single.path' => $this->file]);
    Log::forgetChannel('single');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
    Log::forgetChannel('single');
    @unlink($this->file);
});

/** The database has no room for a new paper. */
function vloDiskFull(): void
{
    DB::unprepared("CREATE FUNCTION vlo_full() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'could not extend file: No space left on device' USING ERRCODE = '53100', DETAIL = 'Failing row contains ' || NEW.title; END \$\$;
        CREATE TRIGGER vlo_full BEFORE INSERT ON vault_items FOR EACH ROW EXECUTE FUNCTION vlo_full();");
}

/** What stands in the log after an answer of 500 that says nothing of it either. */
function vloLogAfter(TestResponse $answer, string $file, string $word): string
{
    expect($answer->status())->toBe(500)->and((string) $answer->getContent())->not->toContain($word);

    return (string) file_get_contents($file);
}

it('writes no title into the log when a paper cannot be saved', function (): void {
    vloDiskFull();
    $upload = VaultPapers::upload($this->user, $this->person);

    $answer = PeopleFixtures::api('POST', $this->url, ['upload_id' => $upload->id, 'kind' => 'report', 'title' => 'HIV test positive', 'occurred_on' => '2027-01-10'],
        PeopleFixtures::app($this->user) + ['Idempotency-Key' => (string) Str::uuid()]);
    $log = vloLogAfter($answer, $this->file, 'HIV');

    expect($log)->toContain('SQLSTATE[53100]')->toContain('vault_items')->not->toContain('HIV')
        ->and(VaultItem::query()->count())->toBe(0);
});

it('writes no search word into the log when the list cannot be read', function (): void {
    // In a part of its own: the read that fails would end the transaction the whole test runs in.
    DB::beginTransaction();
    DB::unprepared('ALTER TABLE vault_items RENAME COLUMN occurred_on TO occurred_on_gone');

    $answer = PeopleFixtures::api('GET', $this->url, [], PeopleFixtures::app($this->user) + ['X-Dorodi-Search' => 'syphilis']);
    DB::rollBack();
    $log = vloLogAfter($answer, $this->file, 'syphilis');

    expect($log)->toContain('SQLSTATE[42703]')->toContain('vault_items')->not->toContain('syphilis');
});

it('writes no title into the log when the error itself is the message of the line', function (): void {
    vloDiskFull();
    $failed = null;
    try {
        DB::transaction(fn () => VaultPapers::paper($this->person, 1, ['title' => 'HIV test positive']));
    } catch (Throwable $error) {
        $failed = $error;
    }

    Log::error((string) $failed?->getMessage(), ['exception' => $failed]);
    $log = (string) file_get_contents($this->file);

    expect($failed)->not->toBeNull()->and($log)->toContain('SQLSTATE[53100]')->not->toContain('HIV');
});
