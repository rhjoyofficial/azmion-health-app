<?php

declare(strict_types=1);

use App\Core\Documents\PdfMaker;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Prescriptions\Actions\Paper\MakePaper;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActingFor;
use Tests\Support\FactorsFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;

/*
 * Who may read a signed prescription in the patient area, and what never leaves (plan-WP-17 decisions 17, 20, 36 and 40). Every no is the 404
 * of an unknown id: a page that says "hidden" would tell what was hidden.
 */

const RXA_READERS = ['own', 'family manager', 'caregiver with prescriptions', 'adult with a share of prescriptions'];

const RXA_STRANGERS = ['caregiver with other scopes', 'adult without a share', 'adult with a share of other things', 'stranger', 'doctor'];

/** @return array{0: User, 1: Person} the reader, and whose prescription it is */
function rxaVisitor(string $kind): array
{
    [$owner, $person] = PeopleFixtures::patient();
    $beside = static function (array $scopes) use ($person): User {
        [$user, $record] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
        PeopleFixtures::adult(PeopleFixtures::group($person), $record, manages: false);
        PeopleFixtures::share($person, $user, $scopes);

        return $user;
    };

    return match ($kind) {
        'own' => [$owner, $person],
        'family manager' => [$owner, PeopleFixtures::dependant(PeopleFixtures::group($person))],
        'caregiver with prescriptions' => [ActingFor::asCaregiver($person, ['prescriptions']), $person],
        'caregiver with other scopes' => [ActingFor::asCaregiver($person, ['vault_all', 'consults', 'bookings']), $person],
        'adult with a share of prescriptions' => [$beside(['prescriptions']), $person],
        'adult with a share of other things' => [$beside(['vault_all']), $person],
        'adult without a share' => [$beside([]), $person],
        'stranger' => [PeopleFixtures::patient('Kamal Hossain')[0], $person],
        'doctor' => [FactorsFixtures::user(['DOC']), $person],
    };
}

beforeEach(function (): void {
    RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol', 'loratadine']);
    array_map(IngredientFactory::named(...), ['paracetamol', 'loratadine']);
    Papers::maker();
    $this->signedFor = static function (Person $person, string $content = 'paracetamol'): Prescription {
        [$consult] = RxFixtures::writing(person: $person);

        return RxFixtures::signed($consult, $content);
    };
    $this->reads = static fn (): int => DB::table('access_logs')->whereIn('basis', ['acting_for', 'share'])->count();
});

afterEach(fn () => Papers::cleanBucket());

it('opens the list and the paper for the person, who looks after them, and who was allowed', function (string $kind): void {
    [$viewer, $person] = rxaVisitor($kind);
    $paper = ($this->signedFor)($person);
    PeopleFixtures::web($viewer);

    [$list, $rows] = PeopleFixtures::page("/app/people/{$person->id}/prescriptions");
    [$page, $props] = PeopleFixtures::page("/app/prescriptions/{$paper->id}");

    expect($list)->toBe('patient/prescriptions/index')
        ->and(array_column($rows['prescriptions']['data'], 'id'))->toBe([$paper->id])
        ->and($page)->toBe('patient/prescriptions/show')
        ->and($props['words']['number'])->toBe($paper->number)
        ->and($props['words']['diagnosis'])->toBe('Fever')
        ->and($props['state'])->toBe('valid')
        // Who reads for somebody else leaves a line for the list and one for the paper; the person leaves none.
        ->and(($this->reads)())->toBe($kind === 'own' ? 0 : 2);
})->with(RXA_READERS);

it('is a 404 for everybody else, and nothing is written down as read', function (string $kind): void {
    [$viewer, $person] = rxaVisitor($kind);
    $paper = ($this->signedFor)($person);
    PeopleFixtures::web($viewer);

    foreach (["/app/people/{$person->id}/prescriptions", "/app/prescriptions/{$paper->id}", "/app/prescriptions/{$paper->id}/versions/1"] as $url) {
        expect(PeopleFixtures::visit($url)->status())->toBe($kind === 'doctor' ? 403 : 404, $url);
    }
    expect(($this->reads)())->toBe(0);
})->with(RXA_STRANGERS);

it('is a 404 for a draft, an unknown id and a version that was never signed', function (): void {
    [$viewer, $person] = rxaVisitor('own');
    [$consult] = RxFixtures::writing(person: $person);
    $draft = RxFixtures::save($consult, [RxFixtures::lineInput()])->assertOk()->json('prescriptionId');
    $signed = ($this->signedFor)($person);
    PeopleFixtures::web($viewer);

    foreach (["/app/prescriptions/{$draft}", '/app/prescriptions/018f0000-0000-7000-8000-000000000000', "/app/prescriptions/{$signed->id}/versions/2"] as $url) {
        expect(PeopleFixtures::visit($url)->status())->toBe(404, $url);
    }
    expect(array_column(PeopleFixtures::page("/app/people/{$person->id}/prescriptions")[1]['prescriptions']['data'], 'id'))->toBe([$signed->id]);
});

it('hides from a caregiver what was hidden from everybody or from this one person, and never says so', function (bool $fromThemAlone): void {
    [$viewer, $person] = rxaVisitor('caregiver with prescriptions');
    [$hidden, $open] = [($this->signedFor)($person), ($this->signedFor)($person, 'loratadine')];
    RxFixtures::hide($hidden, $fromThemAlone ? $viewer : null);
    PeopleFixtures::web($viewer);

    [, $rows] = PeopleFixtures::page("/app/people/{$person->id}/prescriptions");
    expect(array_column($rows['prescriptions']['data'], 'id'))->toBe([$open->id])
        ->and((string) json_encode($rows))->not->toContain($hidden->id, $hidden->number, 'hidden')
        ->and(PeopleFixtures::visit("/app/prescriptions/{$hidden->id}")->status())->toBe(404)
        ->and(PeopleFixtures::visit("/app/prescriptions/{$hidden->id}/versions/1")->status())->toBe(404);

    PeopleFixtures::web(User::query()->findOrFail($person->user_id));
    PeopleFixtures::visit("/app/prescriptions/{$hidden->id}")->assertOk();
})->with(['from everybody' => [false], 'from this one' => [true]]);

it('never gives the facts, the warnings or who asked what', function (): void {
    [$viewer, $person] = rxaVisitor('own');
    $paper = ($this->signedFor)($person);
    PeopleFixtures::web($viewer);
    [, $props] = PeopleFixtures::page("/app/prescriptions/{$paper->id}");

    expect((string) json_encode($props))->not->toMatch('/safety|facts|allerg|pregnan|warning|wordsHash|record_|seal/i')
        ->and(array_keys($props['words']))->toBe(['number', 'version', 'date', 'label', 'patient', 'doctor', 'diagnosis', 'lines', 'tests', 'adviceBn', 'adviceEn', 'followUpOn']);
});

it('shows nobody words that nobody signed', function (): void {
    [$viewer, $person] = rxaVisitor('own');
    $paper = ($this->signedFor)($person);
    DB::transaction(function () use ($paper): void {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('prescription_versions')->where('id', $paper->current_version_id)->update(['seal' => DB::raw("decode(repeat('00', 64), 'hex')")]);
    });
    Exceptions::fake();
    PeopleFixtures::web($viewer);

    expect(PeopleFixtures::visit("/app/prescriptions/{$paper->id}")->status())->toBe(500)
        ->and(PeopleFixtures::visit("/app/prescriptions/{$paper->id}")->getContent())->not->toContain('Fever', 'PARACETAMOL');
});

it('gives the file by a signed address, to the readers who may save it', function (string $kind, bool $maySave): void {
    [$viewer, $person] = rxaVisitor($kind);
    $paper = ($this->signedFor)($person);
    app(MakePaper::class)->handle((string) $paper->current_version_id);
    PeopleFixtures::web($viewer);
    [, $props] = PeopleFixtures::page("/app/prescriptions/{$paper->id}");
    expect($props['pdf']['isReady'])->toBeTrue()->and($props['pdf']['url'] !== null)->toBe($maySave);

    // Without the signature the address is worth nothing, also to the patient.
    expect(PeopleFixtures::visit("/app/prescriptions/{$paper->id}/versions/1/pdf")->status())->toBe(403);
    if ($maySave) {
        $file = PeopleFixtures::visit($props['pdf']['url'])->assertOk();
        expect($file->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($file->headers->get('Content-Disposition'))->toBe("attachment; filename={$paper->number}-v1.pdf")
            ->and($file->headers->get('Cache-Control'))->toContain('no-store')
            ->and($file->getContent())->toBe(Papers::pdf('paper 1'));
    }
})->with(['the person' => ['own', true], 'a caregiver' => ['caregiver with prescriptions', true], 'an adult who only reads' => ['adult with a share of prescriptions', false]]);

it('asks for the access again behind the signed address', function (): void {
    [$viewer, $person] = rxaVisitor('caregiver with prescriptions');
    $paper = ($this->signedFor)($person);
    app(MakePaper::class)->handle((string) $paper->current_version_id);
    PeopleFixtures::web($viewer);
    $url = PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1]['pdf']['url'];
    RxFixtures::hide($paper, $viewer);

    expect(PeopleFixtures::visit($url)->status())->toBe(404);
});

it('says that the file is still being made', function (): void {
    [$viewer, $person] = rxaVisitor('own');
    $paper = ($this->signedFor)($person);
    PeopleFixtures::web($viewer);

    expect(PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1]['pdf'])->toBe(['isReady' => false, 'url' => null])
        ->and(app(PdfMaker::class))->not->toBeNull()
        ->and(PrescriptionVersion::query()->findOrFail($paper->current_version_id)->pdf_file_id)->toBeNull();
});

it('sends the menu on to the list of the person who is picked, else to the own list', function (): void {
    [$viewer, $person] = rxaVisitor('own');
    PeopleFixtures::web($viewer);

    PeopleFixtures::visit('/app/prescriptions')->assertRedirect("/app/people/{$person->id}/prescriptions");
});

it('needs an own login: a guest is sent to sign in', function (): void {
    [, $person] = rxaVisitor('own');
    $paper = ($this->signedFor)($person);
    app('auth')->forgetGuards();
    auth()->logout();

    expect(PeopleFixtures::visit("/app/prescriptions/{$paper->id}")->isRedirect())->toBeTrue();
});

it('tells on the page of a changed prescription why it was changed, and leads there from the old one', function (string $kind): void {
    [$viewer, $person] = rxaVisitor($kind);
    [$consult] = RxFixtures::writing(person: $person);
    $paper = RxFixtures::signed($consult);
    RxFixtures::post("/console/prescriptions/{$paper->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    PeopleFixtures::web($viewer);
    // A change that is only begun is nobody's business yet.
    expect(PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1]['changeReason'])->toBeNull();

    RxFixtures::onConsole(RxFixtures::doctorOf($consult));
    RxFixtures::signedChange($consult, 'loratadine');
    PeopleFixtures::web($viewer);
    [, $new] = PeopleFixtures::page("/app/prescriptions/{$paper->id}");
    [, $old] = PeopleFixtures::page("/app/prescriptions/{$paper->id}/versions/1");

    expect([$new['state'], $new['changeReason']])->toBe(['valid', 'The dose was too high'])
        ->and([$old['state'], $old['changeReason'], $old['newestUrl']])->toBe(['replaced', null, "/app/prescriptions/{$paper->id}"]);
})->with(RXA_READERS);
