<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\WordsSeal;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RxFixtures;
use Tests\Support\SmallAccount;

/*
 * `prescriptions:verify` (plan-WP-17 decision 23): it finds what somebody changed in the database behind our back, with every guard of the
 * database switched off, and it says so without a word of the prescription.
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->prescription = RxFixtures::signed($this->consult);
    $this->version = $this->prescription->current_version_id;
});

/** @param  array<string, mixed>|null  $values  null deletes the row */
function behindOurBack(string $id, ?array $values, string $table = 'prescription_versions'): void
{
    SmallAccount::aside(function () use ($id, $values, $table): void {
        DB::statement('SET LOCAL session_replication_role = replica');
        $row = DB::table($table)->where('id', $id);
        expect($values === null ? $row->delete() : $row->update($values))->toBe(1);
        DB::statement('SET LOCAL session_replication_role = origin');
    });
}

/** A disk that does not do as it is told: `put` gives this answer, or throws it. */
function brokenDisk(bool|Throwable $answer): void
{
    $disk = Mockery::mock(Storage::disk('local'));
    $answer instanceof Throwable ? $disk->shouldReceive('put')->andThrow($answer) : $disk->shouldReceive('put')->andReturn($answer);
    Storage::set('local', $disk);
}

/** @return list<string> every line of every list, the oldest list first */
function linesOfTheLists(): array
{
    $files = Storage::disk('local')->files('rx-seals');
    sort($files);

    return array_merge(...array_map(static fn (string $file): array => explode("\n", trim((string) Storage::disk('local')->get($file))), $files));
}

function lineOf(string $versionId): string
{
    $version = PrescriptionVersion::query()->findOrFail($versionId);

    return "{$version->id} {$version->seal_key_id} ".bin2hex((string) $version->content_hash).' '.bin2hex((string) $version->record_hash);
}

it('is content with what we signed and cancelled ourselves', function (): void {
    expect(Artisan::call('prescriptions:verify'))->toBe(0)
        ->and(Artisan::output())->toContain('1 signatures, 0 cancels');

    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/cancel", ['reason' => 'She must not take it'])->assertOk();
    expect(Artisan::call('prescriptions:verify'))->toBe(0)
        ->and(Artisan::output())->toContain('1 signatures, 1 cancels');
});

it('finds changed words, changed hashes and a seal of another version', function (string $what): void {
    $other = PrescriptionVersion::query()->findOrFail(RxFixtures::signed(RxFixtures::writing()[0])->current_version_id);
    $false = json_encode(['format' => 1, 'diagnosis' => 'Something else'], JSON_THROW_ON_ERROR);
    behindOurBack($this->version, match ($what) {
        'the words of the patient' => ['patient_words_enc' => encrypt($false, false)],
        'words and hash together' => ['patient_words_enc' => encrypt($false, false), 'content_hash' => DB::raw("decode('".hash('sha256', $false)."', 'hex')")],
        'the words of the record' => ['record_words_enc' => encrypt($false, false)],
        'the seal' => ['seal' => DB::raw("(SELECT seal FROM prescription_versions WHERE id = '{$other->id}')")],
        default => ['seal_key_id' => 'nobody'],
    });
    Log::spy();

    expect(Artisan::call('prescriptions:verify'))->toBe(1);
    expect(Artisan::output())->toContain($this->version)->not->toContain($other->id)->not->toContain('Something else');
    Log::shouldHaveReceived('critical')->once();
})->with(['the words of the patient', 'words and hash together', 'the words of the record', 'the seal', 'the number of the key']);

it('finds a cancelled prescription that was made valid again, which no seal can tell', function (): void {
    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/cancel", ['reason' => 'She must not take it'])->assertOk();
    behindOurBack($this->version, ['status' => 'signed', 'cancelled_at' => null, 'cancelled_by' => null, 'cancel_reason' => null]);

    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain("version {$this->version}: was cancelled and is signed now");
});

it('finds a prescription that was made valid again beside its cancelled version', function (string $what): void {
    $other = RxFixtures::signed(RxFixtures::writing()[0])->current_version_id;
    RxFixtures::freshLogin($this->doctor);
    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/cancel", ['reason' => 'She must not take it'])->assertOk();
    behindOurBack($this->prescription->id, $what === 'its state' ? ['status' => 'signed'] : ['current_version_id' => $other], 'prescriptions');

    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain("version {$this->version}: was cancelled, but its prescription does not say so");
})->with(['its state', 'the version it points to']);

it('writes the hashes of what was signed into a list, once, and no word', function (): void {
    Artisan::call('prescriptions:verify');
    expect(linesOfTheLists())->toBe([lineOf($this->version)]);

    $this->clock->advance('2 days');
    Artisan::call('prescriptions:verify');
    expect(Storage::disk('local')->files('rx-seals'))->toHaveCount(1);
});

it('writes in the same second a second list beside the first', function (): void {
    Artisan::call('prescriptions:verify');
    $second = RxFixtures::signed(RxFixtures::writing()[0])->current_version_id;
    Artisan::call('prescriptions:verify');

    expect(linesOfTheLists())->toEqualCanonicalizing([lineOf($this->version), lineOf($second)])
        ->and(Storage::disk('local')->files('rx-seals'))->toHaveCount(2);
});

it('cries when the list was not written, and catches the missed nights up', function (bool|Throwable $answer): void {
    $whole = Storage::disk('local');
    brokenDisk($answer);
    Log::spy();
    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain('the list of this night was not written');
    Log::shouldHaveReceived('critical')->once();
    expect(DB::table('audit_logs')->where('action', 'prescription.seal_list_written')->count())->toBe(0);

    Storage::set('local', $whole);
    $this->clock->advance('3 days');
    expect(Artisan::call('prescriptions:verify'))->toBe(0)
        ->and(linesOfTheLists())->toBe([lineOf($this->version)]);
})->with(['the disk says no' => [false], 'the disk throws' => [new RuntimeException('no room')], 'the disk says yes and wrote nothing' => [true]]);

it('finds a signed version that is gone from the database, or stands there with other hashes or another key', function (?array $values, string $words): void {
    Artisan::call('prescriptions:verify');
    behindOurBack($this->version, $values);

    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain("version {$this->version}: {$words}");
})->with([
    'gone' => [null, 'stands in the list of'],
    'other words of the patient' => [['content_hash' => str_repeat('a', 32)], 'has other hashes than in the list of'],
    'other words of the record' => [['record_hash' => str_repeat('a', 32)], 'has other hashes than in the list of'],
    'another key' => [['seal_key_id' => 'nobody'], 'has other hashes than in the list of'],
]);

it('finds words that were changed and sealed anew with the right key, which the seal alone cannot tell', function (): void {
    Artisan::call('prescriptions:verify');
    $false = json_encode(['format' => 1, 'diagnosis' => 'Something else'], JSON_THROW_ON_ERROR);
    $version = PrescriptionVersion::query()->findOrFail($this->version);
    $hash = hash('sha256', $false, true);
    $seal = app(WordsSeal::class)->make($version->id, $hash, (string) $version->record_hash);
    behindOurBack($this->version, ['patient_words_enc' => encrypt($false, false), 'content_hash' => DB::raw("decode('".bin2hex($hash)."', 'hex')"), 'seal' => DB::raw("decode('".bin2hex($seal['seal'])."', 'hex')")]);

    expect(app(WordsSeal::class)->holds($version->refresh()))->toBeTrue()
        ->and(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain('has other hashes than in the list of');
});

it('writes one line into the audit log for each list: its name, how many lines, its hash, and no word', function (): void {
    Artisan::call('prescriptions:verify');
    expect(Artisan::output())->toContain('This was the first list');

    $file = basename(Storage::disk('local')->files('rx-seals')[0]);
    $entry = DB::table('audit_logs')->where('action', 'prescription.seal_list_written')->sole();
    expect(json_decode($entry->after, true))->toEqualCanonicalizing([
        'list_file' => $file, 'list_line_count' => 1, 'list_sha256' => hash('sha256', (string) Storage::disk('local')->get("rx-seals/{$file}")),
    ]);

    RxFixtures::signed(RxFixtures::writing()[0]);
    Artisan::call('prescriptions:verify');
    expect(Artisan::output())->not->toContain('This was the first list')
        ->and(DB::table('audit_logs')->where('action', 'prescription.seal_list_written')->count())->toBe(2);
});

it('finds a list that is gone or was changed, every night anew', function (string $what, string $words): void {
    Artisan::call('prescriptions:verify');
    $file = Storage::disk('local')->files('rx-seals')[0];
    match ($what) {
        'gone' => Storage::disk('local')->delete($file),
        'a line more' => Storage::disk('local')->append($file, lineOf($this->version)),
        default => Storage::disk('local')->put($file, ''),
    };

    foreach ([1, 2] as $night) {
        $this->clock->advance('1 day');
        expect(Artisan::call('prescriptions:verify'))->toBe(1)
            ->and(Artisan::output())->toContain('the list '.basename($file)." {$words}")->not->toContain('This was the first list');
    }
    expect(DB::table('audit_logs')->where('action', 'prescription.seal_list_written')->count())->toBe(1);
})->with(['gone, and it was the only one' => ['gone', 'is gone'], 'a line more' => ['a line more', 'was changed'], 'emptied' => ['emptied', 'was changed']]);

it('does not believe a list that it did not write', function (): void {
    Artisan::call('prescriptions:verify');
    $second = RxFixtures::signed(RxFixtures::writing()[0])->current_version_id;
    $false = 'rx-seals/'.$this->clock->now()->utc()->format('Y-m-d-His').'-abcdefgh.txt';
    Storage::disk('local')->put($false, lineOf($second)."\n");

    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain('the list '.basename($false).' was not written by us');
    Storage::disk('local')->delete($false);
    expect(linesOfTheLists())->toEqualCanonicalizing([lineOf($this->version), lineOf($second)]);
});

it('keeps out of the lists what is suspicious, and says so every night', function (string $what, string $words): void {
    Artisan::call('prescriptions:verify');
    $second = RxFixtures::signed(RxFixtures::writing()[0])->current_version_id;
    behindOurBack($second, $what === 'a broken seal' ? ['seal_key_id' => 'nobody'] : ['signed_at' => $this->clock->now()->subDays(2)]);

    foreach ([1, 2] as $night) {
        expect(Artisan::call('prescriptions:verify'))->toBe(1)
            ->and(Artisan::output())->toContain("version {$second}: {$words}");
        $this->clock->advance('1 day');
    }
    expect(linesOfTheLists())->toBe([lineOf($this->version)]);
})->with(['a broken seal' => ['a broken seal', 'the seal does not fit the words'], 'dated back' => ['dated back', 'was signed before the last list and stands in none']]);

it('takes a signature that was on its way while the last list was written', function (): void {
    Artisan::call('prescriptions:verify');
    $second = RxFixtures::signed(RxFixtures::writing()[0])->current_version_id;
    behindOurBack($second, ['signed_at' => $this->clock->now()->subMinutes(5)]);

    expect(Artisan::call('prescriptions:verify'))->toBe(0)
        ->and(linesOfTheLists())->toEqualCanonicalizing([lineOf($this->version), lineOf($second)]);
});

it('writes nothing when it looks at some days only, or the older ones would seem forgotten', function (): void {
    $today = $this->clock->now()->setTimezone('Asia/Dhaka')->format('Y-m-d');

    expect(Artisan::call('prescriptions:verify', ['--since' => $today]))->toBe(0)
        ->and(Storage::disk('local')->files('rx-seals'))->toBe([]);
});

it('reads only the lists since a day when asked', function (): void {
    Artisan::call('prescriptions:verify');
    behindOurBack($this->version, null);
    $day = static fn ($at): string => $at->setTimezone('Asia/Dhaka')->format('Y-m-d');

    expect(Artisan::call('prescriptions:verify', ['--since' => $day($this->clock->now()->addDays(2))]))->toBe(0)
        ->and(Artisan::call('prescriptions:verify', ['--since' => $day($this->clock->now())]))->toBe(1);
});

it('looks only at the signatures since a day when asked, and refuses what is no day', function (): void {
    $tomorrow = $this->clock->now()->addDays(2)->format('Y-m-d');
    expect(Artisan::call('prescriptions:verify', ['--since' => $tomorrow]))->toBe(0)
        ->and(Artisan::output())->toContain('0 signatures')
        ->and(Artisan::call('prescriptions:verify', ['--since' => 'yesterday']))->toBe(2);
});

it('deletes the drafts only with a yes, and never a signed prescription', function (): void {
    [$consult] = RxFixtures::writing();
    RxFixtures::save($consult, [RxFixtures::lineInput()])->assertOk();

    expect(Artisan::call('prescriptions:drop-drafts'))->toBe(0)
        ->and(Artisan::output())->toContain('Never signed: 1. Signed once: 1.')
        ->and(Prescription::query()->count())->toBe(2);

    Artisan::call('prescriptions:drop-drafts', ['--yes' => true]);
    expect(Prescription::query()->sole()->id)->toBe($this->prescription->id);
});
