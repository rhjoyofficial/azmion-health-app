<?php

declare(strict_types=1);

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Documents\PrintPage;
use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\DateFormat;
use App\Modules\Calls\Models\Consult;
use App\Modules\Prescriptions\Actions\Paper\MakePaper;
use App\Modules\Prescriptions\Actions\Paper\PaperToHand;
use App\Modules\Prescriptions\Jobs\MakePapersJob;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\BrokenSeal;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IndexPlan;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\RxFixtures;

/*
 * The file of a signed prescription (plan-WP-17 decision 30): made once, stored encrypted, and from then on that file is the paper. While
 * the PDF maker is away it waits; the signature never notices. Runs against the real storage, in the bucket of the tests.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    $this->maker = Papers::maker();
    $this->signed = static fn (): PrescriptionVersion => PrescriptionVersion::query()->findOrFail(RxFixtures::signed(RxFixtures::writing()[0])->current_version_id);
    $this->make = static fn (string $versionId): bool => app(MakePaper::class)->handle($versionId);
    $this->sweep = static fn () => app()->call([new MakePapersJob, 'handle']);
    // The prescription with its first version, made; and what somebody gets who asks for this version now.
    $this->made = function (): array {
        $version = ($this->signed)();
        ($this->make)($version->id);

        return [Prescription::query()->findOrFail($version->prescription_id), $version->refresh()];
    };
    $this->hand = static fn (PrescriptionVersion $version): ?string => app(PaperToHand::class)
        ->handle(Prescription::query()->findOrFail($version->prescription_id), $version->refresh());
    $this->kept = static fn (): array => StoredFile::query()->whereNull('deleted_at')->get()->all();
});

afterEach(fn () => Papers::cleanBucket());

it('stores the file in the bucket of clinical papers, in an envelope, under its version', function (): void {
    $version = ($this->signed)();
    $prescription = Prescription::query()->findOrFail($version->prescription_id);

    expect(($this->make)($version->id))->toBeTrue();

    $file = StoredFile::query()->findOrFail($version->refresh()->pdf_file_id);
    expect([$file->bucket, $file->encryption, $file->mime, $file->owner_person_id])->toBe([Bucket::ClinicalDocs, Encryption::Envelope, 'application/pdf', $prescription->person_id])
        ->and($file->object_key)->toStartWith("prescriptions/{$prescription->id}/v1/")
        ->and(app(FileStore::class)->originalName($file))->toBe("{$prescription->number}-v1.pdf")
        ->and(Papers::stored($file))->not->toStartWith('%PDF')->not->toContain('paper 1')
        ->and(app(FileStore::class)->read($file))->toBe(Papers::pdf('paper 1'))
        ->and($this->maker->pages[0]->html)->toContain($prescription->number, 'PARACETAMOL', 'Fever');
});

it('makes it once: asked again, it is the same file', function (): void {
    $version = ($this->signed)();
    ($this->make)($version->id);
    $fileId = $version->refresh()->pdf_file_id;

    expect(($this->make)($version->id))->toBeFalse()->and($version->refresh()->pdf_file_id)->toBe($fileId)
        ->and($this->maker->pages)->toHaveCount(1)->and(($this->kept)())->toHaveCount(1);
});

it('makes nothing of a draft', function (): void {
    $draft = RxFixtures::draft(RxFixtures::ended());

    expect(($this->make)($draft->id))->toBeFalse()->and($this->maker->pages)->toBe([]);
});

it('takes the file a worker had stored before it died, instead of a second one', function (): void {
    $version = ($this->signed)();
    $prescription = Prescription::query()->findOrFail($version->prescription_id);
    $left = app(FileStore::class)->storeGenerated(ObjectPath::prescription($prescription->id, 1), Papers::pdf('left behind'), 'application/pdf', 'x.pdf', $prescription->person_id);

    expect(($this->make)($version->id))->toBeTrue()->and($version->refresh()->pdf_file_id)->toBe($left->id)->and($this->maker->pages)->toBe([]);
});

it('does not take the file of another version', function (): void {
    $version = ($this->signed)();
    $prescription = Prescription::query()->findOrFail($version->prescription_id);
    $other = app(FileStore::class)->storeGenerated(ObjectPath::prescription($prescription->id, 11), Papers::pdf('version 11'), 'application/pdf', 'x.pdf', $prescription->person_id);

    ($this->make)($version->id);

    expect($version->refresh()->pdf_file_id)->not->toBeNull()->not->toBe($other->id);
});

it('keeps the first file when two workers make one, and throws the other away', function (): void {
    $version = ($this->signed)();
    app()->instance(PdfMaker::class, new class($this->maker, $version->id) implements PdfMaker
    {
        public function __construct(private readonly PdfMaker $first, private readonly string $versionId) {}

        public function make(PrintPage $page): string
        {
            // While this one still works, the other one is done.
            app()->instance(PdfMaker::class, $this->first);
            app(MakePaper::class)->handle($this->versionId);

            return Papers::pdf('the slow one');
        }
    });

    expect(($this->make)($version->id))->toBeFalse();

    $kept = StoredFile::query()->whereNull('deleted_at')->sole();
    expect($version->refresh()->pdf_file_id)->toBe($kept->id)->and(app(FileStore::class)->read($kept))->toBe(Papers::pdf('paper 1'))
        ->and(Papers::bucket()->exists(StoredFile::query()->whereNotNull('deleted_at')->sole()->object_key))->toBeFalse();
});

it('prints nothing that nobody signed', function (): void {
    $version = ($this->signed)();
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('prescription_versions')->where('id', $version->id)->update(['content_hash' => DB::raw("decode(repeat('ab', 32), 'hex')")]);
    DB::statement('SET LOCAL session_replication_role = origin');

    expect(fn () => ($this->make)($version->id))->toThrow(BrokenSeal::class)->and($this->maker->pages)->toBe([])->and(($this->kept)())->toBe([]);
});

it('hands out the one file as long as the paper counts', function (): void {
    [, $version] = ($this->made)();
    $this->clock->advance('3 days');

    expect(($this->hand)($version))->toBe(Papers::pdf('paper 1'))->and($this->maker->pages)->toHaveCount(1);
});

it('has nothing to hand out while the paper is being made', function (): void {
    expect(($this->hand)(($this->signed)()))->toBeNull()->and($this->maker->pages)->toBe([]);
});

it('prints a cancelled paper again with a frame, and stores nothing', function (): void {
    [$prescription, $version] = ($this->made)();
    $fileId = $version->pdf_file_id;
    RxFixtures::post("/console/prescriptions/{$prescription->id}/cancel", ['reason' => 'The patient must not take this'])->assertSuccessful();
    $this->clock->advance('2 days');

    expect(($this->hand)($version))->toBe(Papers::pdf('paper 2'));
    [$day, $print] = [DateFormat::date($version->refresh()->cancelled_at), DateFormat::date($this->clock->now())];
    expect($this->maker->pages[1]->html)->toContain("CANCELLED on {$day}", "Printed again on {$print}", 'PARACETAMOL')->not->toContain('REPLACED')
        ->and($version->pdf_file_id)->toBe($fileId)->and(($this->kept)())->toHaveCount(1);
});

it('prints a replaced paper again with the day of the new signature', function (): void {
    [$prescription, $version] = ($this->made)();
    $consult = Consult::query()->findOrFail($prescription->consult_id);
    $this->clock->advance('1 day');
    RxFixtures::freshLogin(RxFixtures::doctorOf($consult));
    RxFixtures::post("/console/prescriptions/{$prescription->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    $draft = $this->getJson("/console/consults/{$consult->id}/prescription")->json('draft');
    $saved = RxFixtures::save($consult, [[...$draft['lines'][0], 'days' => 3]], $draft['version'])->assertOk();
    // While the change is only a draft, the first one counts.
    expect(($this->hand)($version))->toBe(Papers::pdf('paper 1'));

    RxFixtures::post("/console/prescriptions/{$prescription->id}/sign", ['wordsHash' => RxFixtures::hash($consult, $saved->json('version'))])->assertOk();
    $signedOn = DateFormat::date($this->clock->now());
    $this->clock->advance('2 days');

    expect(($this->hand)($version))->toBe(Papers::pdf('paper 2'))
        ->and($this->maker->pages[1]->html)->toContain("REPLACED on {$signedOn}", 'Printed again on')->not->toContain('CANCELLED');
});

it('never hands out a cancelled paper without its frame, also when the maker is away', function (): void {
    [$prescription, $version] = ($this->made)();
    RxFixtures::post("/console/prescriptions/{$prescription->id}/cancel", ['reason' => 'The patient must not take this'])->assertSuccessful();
    $this->maker->refusal = PdfNotMade::away('no answer');

    expect(fn () => ($this->hand)($version))->toThrow(PdfNotMade::class);
});

it('prints a lost paper again from the signed words, says so, and tells our people', function (): void {
    Exceptions::fake();
    [, $version] = ($this->made)();
    Papers::bucket()->delete(StoredFile::query()->findOrFail($version->pdf_file_id)->object_key);

    expect(($this->hand)($version))->toBe(Papers::pdf('paper 2'))
        ->and($this->maker->pages[1]->html)->toContain('Printed again on')->not->toContain('CANCELLED', 'REPLACED');
    Exceptions::assertReported(FileUnavailable::class);
});

it('waits while the maker is away, and nothing of the prescription changes', function (): void {
    $version = ($this->signed)();
    $this->maker->refusal = PdfNotMade::away('no answer');

    expect(fn () => ($this->make)($version->id))->toThrow(PdfNotMade::class)
        ->and($version->refresh()->pdf_file_id)->toBeNull()->and($version->status->value ?? $version->status)->toBe('signed')->and(($this->kept)())->toBe([]);

    $this->maker->refusal = null;
    expect(($this->make)($version->id))->toBeTrue();
});

it('is asked for by the signature itself, for the first version and for a change', function (): void {
    [$consult] = RxFixtures::writing();
    $prescription = RxFixtures::signed($consult);
    Queue::assertPushed(MakePapersJob::class, fn (MakePapersJob $job): bool => $job->versionId === $prescription->current_version_id);

    RxFixtures::post("/console/prescriptions/{$prescription->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    $draft = $this->getJson("/console/consults/{$consult->id}/prescription")->json('draft');
    $saved = RxFixtures::save($consult, [[...$draft['lines'][0], 'days' => 3]], $draft['version'])->assertOk();
    RxFixtures::post("/console/prescriptions/{$prescription->id}/sign", ['wordsHash' => RxFixtures::hash($consult, $saved->json('version'))])->assertOk();
    Queue::assertPushed(MakePapersJob::class, fn (MakePapersJob $job): bool => $job->versionId === $prescription->refresh()->current_version_id && $job->versionId !== null);
    Queue::assertPushed(MakePapersJob::class, 2);
});

it('sweeps up every signed version without a file, and leaves a draft alone', function (): void {
    $versions = [($this->signed)(), ($this->signed)()];
    RxFixtures::draft(RxFixtures::ended());

    ($this->sweep)();

    expect($this->maker->pages)->toHaveCount(2)->and(PrescriptionVersion::query()->whereKey(array_column($versions, 'id'))->whereNull('pdf_file_id')->count())->toBe(0);
});

it('stops asking when the maker is away, and says so once a day', function (): void {
    Exceptions::fake();
    foreach (range(1, 3) as $ignored) {
        ($this->signed)();
    }
    $this->maker->refusal = PdfNotMade::away('no answer');

    ($this->sweep)();
    expect($this->maker->pages)->toHaveCount(2);
    $this->clock->advance('5 minutes');
    ($this->sweep)();

    expect($this->maker->pages)->toHaveCount(4);
    Exceptions::assertReportedCount(1);
});

it('goes on behind a paper that can not be made, and tries that one last the next time', function (): void {
    Exceptions::fake();
    [$wrong, $right] = [($this->signed)(), ($this->signed)()];
    $number = (string) Prescription::query()->whereKey($wrong->prescription_id)->value('number');
    app()->instance(PdfMaker::class, new class($number) implements PdfMaker
    {
        public function __construct(private readonly string $wrong) {}

        public function make(PrintPage $page): string
        {
            return str_contains($page->html, $this->wrong) ? throw PdfNotMade::wrong('9 pages instead of 1') : Papers::pdf('right');
        }
    });
    $this->clock->advance('1 minute');

    ($this->sweep)();

    expect($wrong->refresh()->pdf_file_id)->toBeNull()->and($right->refresh()->pdf_file_id)->not->toBeNull()
        ->and($wrong->updated_at->equalTo($this->clock->now()))->toBeTrue();
    Exceptions::assertReportedCount(1);
});

it('finds the versions without a file by an index', function (): void {
    $asked = [];
    DB::listen(function ($query) use (&$asked): void {
        $asked[] = [$query->sql, $query->bindings];
    });
    ($this->sweep)();

    expect(IndexPlan::of(...$asked[0]))->toContain('prescription_versions_no_pdf_index');
});
