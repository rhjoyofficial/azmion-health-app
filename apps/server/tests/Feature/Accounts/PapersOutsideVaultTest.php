<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\Export\CarriedFiles;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Papers\RenderPaper;
use App\Modules\Payments\Jobs\RenderPaperJob;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Prescriptions\Actions\Paper\MakePaper;
use App\Modules\Prescriptions\Jobs\MakePapersJob;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\RxFixtures;

/*
 * The papers we make for a person lie in the bucket of clinical papers and not in the vault. The copy of the data carries the PDF of every
 * signed prescription (spec/03 section 9.3), and a deletion leaves prescriptions and invoices where the law wants them, for their own
 * years, and says so (person-data map). Both with the map as it really is and with a prescription that is really signed. Whatever else lies
 * in that bucket for a person still stops both.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake([MakePapersJob::class, RenderPaperJob::class]);
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    $this->maker = Papers::maker();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => 'en']);
});

afterEach(fn () => RightsFixtures::cleanFiles());

/** A prescription signed through the routes after the call is over, with its paper made. */
function pov_signed(Person $person): PrescriptionVersion
{
    [$consult] = RxFixtures::writing(person: $person);
    RxFixtures::callOver($consult);
    $version = PrescriptionVersion::query()->findOrFail(RxFixtures::signed($consult)->current_version_id);
    expect(app(MakePaper::class)->handle($version->id))->toBeTrue();

    return $version->refresh();
}

/** The receipt of a paid consult, with its PDF made. */
function pov_receipt(User $payer, Person $person): Invoice
{
    $paper = app(IssuePaper::class)->ofBasket(Papers::bought(basket: ['payer_user_id' => $payer->id, 'person_id' => $person->id])->id)[0];
    expect(app(RenderPaper::class)->handle($paper->id))->toBeTrue();

    return $paper->refresh();
}

/** What the accept says about a deletion request of this person: [refusal, blockers], or null when it may go on. */
function pov_accept(): ?array
{
    app()->forgetScopedInstances();
    $request = DeletionFixtures::asked(test()->person, test()->user);
    $stop = DB::transaction(fn () => app(DeletionChecks::class)->atAccept($request, test()->admin));
    $request->forceFill(['status' => 'cancelled'])->save();

    return $stop === null ? null : [$stop->refusal, $stop->blockers];
}

function pov_lives(?string $fileId): bool
{
    return StoredFile::query()->whereKey($fileId)->whereNull('deleted_at')->exists();
}

it('gives the copy of the data to somebody with a signed prescription, with the PDF in it', function (): void {
    pov_signed($this->person);

    [, $job] = RightsFixtures::export($this->user, $this->person);

    expect($job->status)->toBe('ready');
    $pdfs = array_filter(RightsFixtures::zip((string) $job->file_id), static fn (string $name): bool => str_ends_with($name, '.pdf'), ARRAY_FILTER_USE_KEY);
    expect($pdfs)->toBe(['files/1-1.pdf' => Papers::pdf('paper 1')]);
});

it('lets somebody with a signed prescription go, and keeps the prescription with its paper for its years', function (): void {
    $version = pov_signed($this->person);
    expect(pov_accept())->toBe(null);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect([$request->status, $request->stopped_by])->toBe(['done', null])
        ->and($this->person->refresh()->erased_at)->not->toBeNull()
        ->and($version->refresh()->signed_at)->not->toBeNull()
        ->and(pov_lives($version->pdf_file_id))->toBeTrue()
        ->and(implode("\n", ErasureFixtures::outcome($request)['files']))->toContain('1 kept (', 'retention.health_records.years_after_last_activity');
});

it('lets somebody go who has a receipt, and keeps the receipt with its paper for its years', function (): void {
    $paper = pov_receipt($this->user, $this->person);
    expect(pov_accept())->toBe(null);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect([$request->status, $request->stopped_by])->toBe(['done', null])
        ->and($paper->refresh()->pdf_file_id)->not->toBeNull()
        ->and(pov_lives($paper->pdf_file_id))->toBeTrue()
        ->and(implode("\n", ErasureFixtures::outcome($request)['files']))->toContain('1 kept (', 'retention.finance.years');
});

it('names a receipt in the copy with its number, and does not fail because of its paper', function (): void {
    $paper = pov_receipt($this->user, $this->person);

    [, $job] = RightsFixtures::export($this->user, $this->person);

    expect($job->status)->toBe('ready')
        ->and(RightsFixtures::zip((string) $job->file_id)['summary.html'])->toContain($paper->number);
});

it('stops a deletion for a file among the papers that no signed prescription and no invoice of this person names', function (Closure $file): void {
    $file->call($this);

    expect(pov_accept())->toBe(['erasure_blocked', ['unhandled_files']])
        ->and(app(PersonDataRegistry::class)->blockersFor($this->person->id))->toBe(['unhandled_files']);
})->with([
    'one that nobody names, in the place of a prescription' => [fn () => app(FileStore::class)
        ->storeGenerated(ObjectPath::prescription((string) Str::uuid7(), 1), Papers::pdf('stray'), 'application/pdf', 'stray.pdf', $this->person->id)],
    'one that nobody names, in the place of an invoice' => [fn () => app(FileStore::class)
        ->storeGenerated(ObjectPath::invoice(), Papers::pdf('stray'), 'application/pdf', 'stray.pdf', $this->person->id)],
    'the paper of a prescription of somebody else' => [fn () => StoredFile::query()
        ->whereKey(pov_signed(PeopleFixtures::patient('Karim Ali')[1])->pdf_file_id)->update(['owner_person_id' => $this->person->id])],
    'the receipt of somebody else' => [function (): void {
        [$other, $otherPerson] = PeopleFixtures::patient('Karim Ali');
        StoredFile::query()->whereKey(pov_receipt($other, $otherPerson)->pdf_file_id)->update(['owner_person_id' => $this->person->id]);
    }],
    'one beside a right paper' => [function (): void {
        pov_signed($this->person);
        ErasureFixtures::file($this->person, 'clinical-docs');
    }],
]);

it('lets no other file of that bucket into a copy', function (Closure $file): void {
    $id = $file->call($this);

    expect(fn () => CarriedFiles::of((new ExportBundle)->addFile('vault.items', $id, 'files/1-1.pdf'), $this->person->id))
        ->toThrow(RuntimeException::class, 'the export cannot write the stored files of vault.items: one lies in another bucket than the vault');
})->with([
    'one that nobody names' => [fn (): string => ErasureFixtures::file($this->person, Bucket::ClinicalDocs->value)],
    'a receipt: the copy names it with its number (spec/03 section 9.3)' => [fn (): string => (string) pov_receipt($this->user, $this->person)->pdf_file_id],
    'the paper of a prescription of somebody else' => [function (): string {
        $id = (string) pov_signed(PeopleFixtures::patient('Karim Ali')[1])->pdf_file_id;
        StoredFile::query()->whereKey($id)->update(['owner_person_id' => $this->person->id]);

        return $id;
    }],
]);

it('does not take the paper of a prescription that belongs to another person for one of this person', function (): void {
    $id = (string) pov_signed(PeopleFixtures::patient('Karim Ali')[1])->pdf_file_id;

    expect(fn () => CarriedFiles::of((new ExportBundle)->addFile('vault.items', $id, 'files/1-1.pdf'), $this->person->id))
        ->toThrow(RuntimeException::class, 'belongs to another person or to nobody');
});
