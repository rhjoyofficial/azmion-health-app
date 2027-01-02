<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * The health records in the copy of the data (plan-WP-18 decision 51), read from the finished zip. What a copy must never do
 * is hold a paper of somebody else, however near the two people are. How a file gets into the zip is ExportFilesTest.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    Queue::fake([ExportDataJob::class]);
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => 'en']);
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** The files of the copy of $person that $user asked for. @return array<string, string> */
function vexCopy(User $user, Person $person): array
{
    $job = RightsFixtures::export($user, $person)[1];
    app()->forgetScopedInstances();
    app()->call([new ExportDataJob($job->id), 'handle']);

    return RightsFixtures::zip((string) $job->refresh()->file_id);
}

/** The resources of one type in data.json. @param array<string, string> $copy @return list<array<string, mixed>> */
function vexResources(array $copy, string $type): array
{
    $all = array_column(json_decode($copy['data.json'], true, flags: JSON_THROW_ON_ERROR)['entry'], 'resource');

    return array_values(array_filter($all, fn (array $resource): bool => $resource['resourceType'] === $type));
}

/** The pictures and PDFs of the copy. @param array<string, string> $copy @return array<string, string> */
function vexFiles(array $copy): array
{
    return array_filter($copy, fn (string $name): bool => str_starts_with($name, 'files/'), ARRAY_FILTER_USE_KEY);
}

/** A paper with these pages. @param list<string> $pages @param array<string, mixed> $values */
function vexPaper(Person $person, array $pages, string $title, array $values = []): VaultItem
{
    $files = array_map(fn (string $bytes): string => VaultPapers::file($person->id, $bytes, str_starts_with($bytes, 'png') ? 'image/png' : 'image/jpeg')->id, $pages);
    $item = VaultFixtures::item($person, $values + ['title' => $title, 'file_id' => $files[0] ?? null]);
    foreach ($files as $index => $file) {
        VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'page_no' => $index + 1, 'file_id' => $file]);
    }

    return $item;
}

it('holds every page and the original PDF byte for byte, and names each paper in the page to read', function (): void {
    [$one, $two, $pdf] = [random_bytes(70_000), 'png '.random_bytes(500), "%PDF-1.7\n".random_bytes(40_000)];
    $older = vexPaper($this->person, ['the other page'], 'Old prescription', ['kind' => 'prescription', 'occurred_on' => '2026-12-01']);
    $newer = vexPaper($this->person, [$one, $two], 'Blood test <March>', ['occurred_on' => '2027-01-10', 'original_file_id' => VaultPapers::file($this->person->id, $pdf, 'application/pdf')->id]);

    $copy = vexCopy($this->user, $this->person);

    $files = vexFiles($copy);
    expect(array_keys($files))->toBe(['files/1-1.jpg', 'files/1-2.png', 'files/1-original.pdf', 'files/2-1.jpg'])
        ->and([$files['files/1-1.jpg'] === $one, $files['files/1-2.png'] === $two, $files['files/1-original.pdf'] === $pdf, $files['files/2-1.jpg'] === 'the other page'])->toBe([true, true, true, true])
        ->and($copy['summary.html'])
        ->toContain('Blood test &lt;March&gt; · report · 2027-01-10 · uploaded · pages · 2 · with the original PDF · files/1-1.jpg, files/1-2.png, files/1-original.pdf')
        ->toContain('Old prescription · paper prescription · 2026-12-01 · uploaded · pages · 1 · files/2-1.jpg')
        ->and(array_column(vexResources($copy, 'DocumentReference'), 'id'))->toBe([$newer->id, $older->id])
        ->and(vexResources($copy, 'DocumentReference')[0])->toMatchArray([
            'status' => 'current', 'subject' => ['reference' => "Patient/{$this->person->id}"], 'type' => ['text' => 'report'], 'description' => 'Blood test <March>',
            'context' => ['period' => ['start' => '2027-01-10', 'end' => '2027-01-10']],
        ])
        ->and(array_map(fn (array $content): array => [$content['attachment']['contentType'], $content['attachment']['url']], vexResources($copy, 'DocumentReference')[0]['content']))
        ->toBe([['image/jpeg', 'files/1-1.jpg'], ['image/png', 'files/1-2.png'], ['application/pdf', 'files/1-original.pdf']])
        ->and(FhirShape::check(json_decode($copy['data.json'], true))['errors'])->toBe([]);
});

it('holds a paper the person hid, and neither a deleted one nor an upload that was not saved', function (): void {
    VaultFixtures::hide(vexPaper($this->person, ['the hidden page'], 'Hidden test'));
    vexPaper($this->person, ['the deleted page'], 'Deleted test', ['status' => 'deleted', 'deleted_at' => now()]);
    VaultPapers::upload($this->user, $this->person, [1], withBytes: true);

    $copy = vexCopy($this->user, $this->person);

    expect(vexFiles($copy))->toBe(['files/1-1.jpg' => 'the hidden page'])
        ->and($copy['summary.html'])->toContain('Hidden test')->not->toContain('Deleted test');
});

it('holds a paper that has no file, with what is known of it', function (): void {
    vexPaper($this->person, [], 'Note of the consult', ['kind' => 'consult_note', 'source' => 'consult', 'occurred_on' => '2027-01-10']);

    $copy = vexCopy($this->user, $this->person);

    expect(vexFiles($copy))->toBe([])
        ->and($copy['summary.html'])->toContain('Note of the consult · consult note · 2027-01-10 · from a consult')->not->toContain('pages · 0')
        ->and(FhirShape::check(json_decode($copy['data.json'], true))['errors'])->toBe([]);
});

it('says that there is nothing when there is no paper', function (): void {
    expect(vexCopy($this->user, $this->person)['summary.html'])->toMatch('~<h2>Health records</h2>\s*<p>Nothing here\.</p>~');
});

// ---- the papers of other people ----

it('gives a child of two guardians its own papers, whoever added them, and none of theirs', function (): void {
    [$father, $fatherPerson] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($this->person);
    PeopleFixtures::adult($group, $fatherPerson);
    $child = PeopleFixtures::dependant($group, 'Tuni');
    vexPaper($this->person, ['a page of the mother'], 'Paper of the mother');
    vexPaper($fatherPerson, ['a page of the father'], 'Paper of the father');
    vexPaper($child, ['added by the mother'], 'Vaccine card', ['uploaded_by' => $this->user->id, 'occurred_on' => '2027-01-10']);
    vexPaper($child, ['added by the father'], 'School check', ['uploaded_by' => $father->id, 'occurred_on' => '2027-01-09']);
    $texts = fn (array $copy): string => $copy['summary.html'].$copy['data.json'];

    $ofChild = vexCopy($father, $child);
    $ofMother = vexCopy($this->user, $this->person);
    $ofFather = vexCopy($father, $fatherPerson);

    expect(vexFiles($ofChild))->toBe(['files/1-1.jpg' => 'added by the mother', 'files/2-1.jpg' => 'added by the father'])
        ->and($texts($ofChild))->toContain('Vaccine card')->toContain('School check')->not->toContain('Paper of the')
        ->and(vexFiles($ofMother))->toBe(['files/1-1.jpg' => 'a page of the mother'])
        ->and($texts($ofMother))->not->toContain('Vaccine card')->not->toContain('School check')->not->toContain('Paper of the father')
        ->and(vexFiles($ofFather))->toBe(['files/1-1.jpg' => 'a page of the father'])
        ->and($texts($ofFather))->not->toContain('Vaccine card')->not->toContain('School check')->not->toContain('Paper of the mother');
});

it('leaves out what somebody else shared with this person, and what this person cares for', function (): void {
    [, $wife] = PeopleFixtures::patient('Salma Akter');
    PeopleFixtures::adult(PeopleFixtures::group($wife), $this->person, manages: false);
    PeopleFixtures::share($wife, $this->user, ['vault_all']);
    vexPaper($wife, ['a shared page'], 'Shared paper');
    vexPaper($this->person, ['my own page'], 'My own paper');

    $copy = vexCopy($this->user, $this->person);

    expect(vexFiles($copy))->toBe(['files/1-1.jpg' => 'my own page'])
        ->and($copy['summary.html'].$copy['data.json'])->not->toContain('Shared paper');
});

it('puts a paper that a caregiver added into the copy of the person it is about, and not into the copy of the caregiver', function (): void {
    $nurse = ActingFor::asCaregiver($this->person, ['vault_all']);
    vexPaper($this->person, ['added by the nurse'], 'Paper of the patient', ['uploaded_by' => $nurse->id]);

    $own = vexCopy($this->user, $this->person);
    $hers = vexCopy($nurse, Person::query()->where('user_id', $nurse->id)->sole());

    expect(vexFiles($own))->toBe(['files/1-1.jpg' => 'added by the nurse'])
        ->and(vexFiles($hers))->toBe([])
        ->and($hers['summary.html'].$hers['data.json'])->not->toContain('Paper of the patient');
});

it('makes no copy at all when a page of the paper is a file of somebody else', function (): void {
    $strange = VaultPapers::file(PeopleFixtures::patient('Other One')[1]->id, 'their page');
    $item = vexPaper($this->person, ['my page'], 'My paper');
    VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'page_no' => 2, 'file_id' => $strange->id]);

    expect(fn () => vexCopy($this->user, $this->person))->toThrow(RuntimeException::class, 'belongs to another person');
});

// ---- the values ----

it('holds every value with its unit, range and source, and says which one was dangerous', function (): void {
    $paper = vexPaper($this->person, ['a page'], 'Blood test');
    $normal = Observation::factory()->create(['person_id' => $this->person->id, 'vault_item_id' => $paper->id, 'observed_at' => '2027-01-10 05:00:00+00']);
    $danger = Observation::factory()->critical()->create(['person_id' => $this->person->id, 'source' => 'wellness', 'observed_at' => '2027-01-11 20:00:00+00', 'ref_low' => null, 'ref_high' => null]);
    CriticalAlert::factory()->handled('The doctor wrote this')->create(['observation_id' => $danger->id]);
    Observation::factory()->create(['person_id' => $this->person->id, 'label' => 'Dengue NS1', 'value_num' => null, 'value_text' => 'negative', 'unit' => null, 'source' => 'partner_lab',
        'ref_low' => null, 'ref_high' => null, 'observed_at' => '2027-01-09 05:00:00+00']);
    Observation::factory()->create(['person_id' => PeopleFixtures::patient('Other One')[1]->id, 'label' => 'Value of somebody else']);

    $copy = vexCopy($this->user, $this->person);

    // The day is the day in Bangladesh.
    expect($copy['summary.html'])
        ->toContain('<dt>Value</dt><dd>Potassium · 7.1 mmol/L · 2027-01-12 · measured at home · dangerous value</dd>')
        ->toContain('<dt>Value</dt><dd>Potassium · 4.2 mmol/L · 2027-01-10 · from a report · normal range · 3.5 - 5.1</dd>')
        ->toContain('<dt>Value</dt><dd>Dengue NS1 · negative · 2027-01-09 · from a lab</dd>')
        ->not->toContain('Value of somebody else')->not->toContain('The doctor wrote this');
    [$first, $second, $third] = vexResources($copy, 'Observation');
    expect($first)->toMatchArray(['id' => $danger->id, 'status' => 'final', 'valueQuantity' => ['value' => 7.1, 'unit' => 'mmol/L'], 'effectiveDateTime' => '2027-01-11T20:00:00Z'])
        ->and($first['interpretation'][0]['coding'][0]['code'])->toBe('AA')
        ->and($first)->not->toHaveKeys(['referenceRange', 'derivedFrom'])
        ->and($second)->toMatchArray(['id' => $normal->id, 'derivedFrom' => [['reference' => "DocumentReference/{$paper->id}"]],
            'referenceRange' => [['low' => ['value' => 3.5, 'unit' => 'mmol/L'], 'high' => ['value' => 5.1, 'unit' => 'mmol/L']]]])
        ->and($second)->not->toHaveKey('interpretation')
        ->and($third)->toMatchArray(['valueString' => 'negative'])
        ->and(FhirShape::check(json_decode($copy['data.json'], true))['errors'])->toBe([])
        ->and($copy['data.json'])->not->toContain('The doctor wrote this');
});

it('keeps a value whose paper was deleted, without the way to the paper', function (): void {
    $paper = vexPaper($this->person, ['a page'], 'Blood test', ['status' => 'deleted', 'deleted_at' => now()]);
    Observation::factory()->create(['person_id' => $this->person->id, 'vault_item_id' => $paper->id]);

    $values = vexResources(vexCopy($this->user, $this->person), 'Observation');

    expect($values)->toHaveCount(1)->and($values[0])->not->toHaveKey('derivedFrom');
});

it('has a word in both languages for each source of a value', function (string $locale): void {
    foreach (['label.vault_value', 'value.vault_danger', ...array_map(fn (string $source): string => "value.vault_value_source.{$source}", ['report', 'wellness', 'partner_lab', 'ocr', 'doctor'])] as $word) {
        expect(__("accounts_export.{$word}", [], $locale))->not->toContain('accounts_export');
    }
})->with(['bn', 'en']);

it('is the one section of the vault', function (): void {
    expect(app(PersonDataRegistry::class)->section('vault.items')?->tables())
        ->toBe(['vault_items', 'observations', 'timeline_entries', 'files', 'upload_sessions']);
});
