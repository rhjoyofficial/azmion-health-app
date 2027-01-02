<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Core\DataRights\UserDataSection;
use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 30 (group D1): the export file. ExportDataJob asks every registered person section for its part
 * and writes one encrypted zip: data.json (a FHIR R4-shaped Bundle), summary.html in the person's language, the frozen
 * consent texts and README.txt. An export holds the data of the one person asked for and nothing of anybody else: a
 * manager who exports a dependant gets the dependant's record, never their own NID, number, devices or health rows
 * (decisions 48 and 49). The queue is `sync` in tests, so asking through the page also runs the job.
 * Runs against the real Garage S3 store, test buckets only; every object a test writes is removed in afterEach.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** Asks for an export of $person as $user through the page; the job has run when this returns. @return array{0: DataRightsRequest, 1: ExportJob} */
function expAsk(User $user, Person $person): array
{
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$person->id}/data-requests", ['type' => 'export'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();

    return [
        DataRightsRequest::query()->where('person_id', $person->id)->where('type', 'export')->sole(),
        ExportJob::query()->where('person_id', $person->id)->sole(),
    ];
}

/** @return list<array<string, mixed>> the resources of data.json of this type */
function expResources(array $zip, string $type): array
{
    $bundle = json_decode($zip['data.json'], true, flags: JSON_THROW_ON_ERROR);

    return array_values(array_filter(array_column($bundle['entry'], 'resource'), fn (array $resource): bool => $resource['resourceType'] === $type));
}

it('builds the own export: an encrypted zip with the bundle, the page, the consent texts and the read-me', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id]);
    PersonCondition::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id]);
    PersonIdentity::factory()->create(['person_id' => $person->id, 'nid_number_enc' => '1234567890', 'nid_hash' => BlindIndex::of(BlindIndex::NID, '1234567890')]);
    $texts = DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')->where('r.person_id', $person->id)
        ->selectRaw("DISTINCT 'consents/' || d.key || '-v' || d.version || '-' || d.locale || '.txt' AS name")->pluck('name')->sort()->values()->all();

    [$request, $job] = expAsk($user, $person);

    $file = StoredFile::query()->findOrFail($job->file_id);
    $zip = RightsFixtures::zip($file->id);
    $bundle = json_decode($zip['data.json'], true, flags: JSON_THROW_ON_ERROR);
    $patient = expResources($zip, 'Patient');
    expect($job->status)->toBe('ready')
        ->and($job->expires_at->equalTo($this->clock->now()->addHours(24)))->toBeTrue()
        ->and((int) $job->getAttribute('download_count'))->toBe(0)
        ->and($job->fhir_validation)->toMatchArray(['valid' => true, 'errors' => []])
        ->and($job->row_count)->toBe(count($bundle['entry']))
        ->and($request->status)->toBe('done')
        ->and($request->closed_at)->not->toBeNull()
        ->and(AccessFixtures::notices($user, 'accounts.export_ready'))->toBe(1)
        ->and($file->bucket)->toBe(Bucket::Exports)
        ->and($file->encryption)->toBe(Encryption::Envelope)
        ->and($file->mime)->toBe('application/zip')
        ->and($file->owner_person_id)->toBe($person->id)
        ->and((string) RightsFixtures::rawObject($file->id))->not->toContain('Rahima')
        ->and($texts)->not->toBe([])
        ->and(array_keys($zip))->toBe(['README.txt', ...$texts, 'data.json', 'summary.html'])
        ->and($bundle['resourceType'])->toBe('Bundle')
        ->and($bundle['type'])->toBe('collection')
        ->and($patient)->toHaveCount(1)
        ->and($patient[0]['id'])->toBe($person->id)
        ->and($patient[0]['name'][0]['text'])->toBe('Rahima Begum')
        ->and($patient[0]['gender'])->toBe('female')
        ->and($patient[0]['birthDate'])->toBe('1990-04-12')
        ->and($patient[0]['identifier'][0]['value'])->toBe('1234567890')
        ->and(expResources($zip, 'AllergyIntolerance')[0]['code']['text'])->toBe('Penicillin')
        ->and(expResources($zip, 'AllergyIntolerance')[0]['patient']['reference'])->toBe("Patient/{$person->id}")
        ->and(expResources($zip, 'Condition')[0]['code']['text'])->toBe('Type 2 diabetes')
        ->and(expResources($zip, 'Consent'))->toHaveCount(DB::table('consent_records')->where('person_id', $person->id)->count())
        ->and($zip[$texts[0]])->not->toBe('');
});

it('writes the page and the read-me in the language of the person, and escapes what the person typed', function (string $locale, string $heading, string $sex): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    DB::table('persons')->where('id', $person->id)->update(['preferred_language' => $locale]);
    PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id, 'substance' => '<script>alert(1)</script>']);

    [, $job] = expAsk($user, $person);
    $zip = RightsFixtures::zip((string) $job->file_id);

    expect($zip['summary.html'])->toContain("<html lang=\"{$locale}\">")
        ->and($zip['summary.html'])->toContain($heading)
        ->and($zip['summary.html'])->toContain($sex)
        ->and($zip['summary.html'])->toContain('Rahima Begum')
        ->and($zip['summary.html'])->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($zip['summary.html'])->not->toContain('<script')
        ->and($zip['summary.html'])->not->toContain('accounts_export.')
        ->and($zip['summary.html'])->not->toContain('http')
        ->and($zip['README.txt'])->toContain('data.json')
        ->and($zip['README.txt'])->toContain($locale === 'bn' ? 'রেকর্ডিং' : 'recordings');
})->with([
    'bangla' => ['bn', 'প্রোফাইল', 'নারী'],
    'english' => ['en', 'Profile', 'Female'],
]);

it('gives the own login its number and devices, and no secret of the login', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');

    [, $job] = expAsk($user, $person);
    $all = implode("\n", RightsFixtures::zip((string) $job->file_id));

    expect($all)->toContain((string) $user->phone_enc)
        ->and($all)->toContain('Chrome')
        ->and($all)->not->toContain((string) DB::table('users')->where('id', $user->id)->value('pin_hash'))
        ->and($all)->not->toContain('pin_hash')
        ->and($all)->not->toContain('trust_token');
});

it('gives a manager who exports a dependant the dependant\'s record and nothing of their own', function (): void {
    [$user, $holder, $group, $child] = RightsFixtures::family();
    PersonIdentity::factory()->create(['person_id' => $holder->id, 'nid_number_enc' => '9988776655', 'nid_hash' => BlindIndex::of(BlindIndex::NID, '9988776655'), 'address_enc' => 'Holder Lane 9']);
    PersonAllergy::factory()->create(['person_id' => $holder->id, 'recorded_by' => $user->id, 'substance' => 'Peanut-of-holder']);
    PersonAllergy::factory()->create(['person_id' => $child->id, 'recorded_by' => $user->id, 'substance' => 'Egg-of-child']);
    $sister = PeopleFixtures::dependant($group, 'Mitu', '2019-03-02');
    PersonAllergy::factory()->create(['person_id' => $sister->id, 'recorded_by' => $user->id, 'substance' => 'Shrimp-of-sister']);

    [$request, $job] = expAsk($user, $child);
    $zip = RightsFixtures::zip((string) $job->file_id);
    $all = implode("\n", $zip);
    $related = array_column(expResources($zip, 'RelatedPerson'), null, 'id');

    expect($job->status)->toBe('ready')
        ->and($request->requested_by)->toBe($user->id)
        ->and(StoredFile::query()->findOrFail($job->file_id)->owner_person_id)->toBe($child->id)
        ->and(expResources($zip, 'Patient')[0]['id'])->toBe($child->id)
        ->and(expResources($zip, 'Patient')[0]['birthDate'])->toBe('2020-05-01')
        ->and($all)->toContain('Egg-of-child')
        ->and($related[$holder->id]['name'][0]['text'])->toBe('Karim Ali')
        ->and($related[$holder->id]['relationship'][0]['text'])->toContain('holder')
        ->and($related[$sister->id]['name'][0]['text'])->toBe('Mitu')
        // nothing of the manager who asked
        ->and($all)->not->toContain('9988776655')
        ->and($all)->not->toContain('Holder Lane 9')
        ->and($all)->not->toContain('Peanut-of-holder')
        ->and($all)->not->toContain('1990-04-12')
        ->and($all)->not->toContain((string) $user->phone_enc)
        ->and($all)->not->toContain('Chrome')
        ->and($zip['summary.html'])->not->toContain('সাইন ইন ও ডিভাইস')
        // nothing of the other dependant beyond the name on the family list
        ->and($all)->not->toContain('Shrimp-of-sister')
        ->and($all)->not->toContain('2019-03-02')
        ->and(AccessFixtures::notices($user, 'accounts.export_ready'))->toBe(1);
});

it('exports a dependant removed inside the restore window', function (): void {
    [$user, , $group, $child] = RightsFixtures::family();
    PersonAllergy::factory()->create(['person_id' => $child->id, 'recorded_by' => $user->id, 'substance' => 'Egg-of-child']);
    RightsFixtures::remove($user, $group, $child);

    [$request, $job] = expAsk($user, $child);
    $zip = RightsFixtures::zip((string) $job->file_id);

    expect($job->status)->toBe('ready')
        ->and($request->status)->toBe('done')
        ->and(expResources($zip, 'Patient')[0]['id'])->toBe($child->id)
        ->and(implode("\n", $zip))->toContain('Egg-of-child')
        ->and(implode("\n", $zip))->not->toContain((string) $user->phone_enc);
});

it('writes days by the clock of Bangladesh and an allergy reaction as FHIR R4 wants it', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    RightsFixtures::caregiver($person, 'Nasrin Akter');
    // 02:00 on 11 January in Dhaka is still the 10th in UTC.
    DB::table('caregiver_links')->where('person_id', $person->id)->update(['accepted_at' => '2027-01-10 20:00:00+00']);
    PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id, 'reaction_enc' => 'Skin rash', 'severity' => 'moderate']);

    [, $job] = expAsk($user, $person);
    $zip = RightsFixtures::zip((string) $job->file_id);

    expect($zip['summary.html'])->toContain('2027-01-11')
        ->and($zip['summary.html'])->not->toContain('2027-01-10')
        ->and(expResources($zip, 'AllergyIntolerance')[0]['reaction'])->toBe([['manifestation' => [['text' => 'Skin rash']], 'description' => 'Skin rash', 'severity' => 'moderate']]);
});

it('names whom the record is shared with now, never a share that has ended, and shows typed words as typed', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    [$now, $nowOwn] = PeopleFixtures::patient('Shared Now');
    [$past, $pastOwn] = PeopleFixtures::patient('Shared Before');
    $from = CarbonImmutable::now()->subDays(9);
    AccessGrant::factory()->create(['person_id' => $person->id, 'grantee_id' => $now->id, 'granted_by' => $user->id, 'valid_from' => $from]);
    AccessGrant::factory()->create(['person_id' => $person->id, 'grantee_id' => $past->id, 'granted_by' => $user->id, 'valid_from' => $from, 'valid_until' => CarbonImmutable::now()->subDay()]);
    PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id, 'substance' => '@Home dust 2.5']);

    [, $job] = expAsk($user, $person);
    $page = RightsFixtures::zip((string) $job->file_id)['summary.html'];

    expect($page)->toContain($nowOwn->display_name)
        ->and($page)->not->toContain($pastOwn->display_name)
        ->and($page)->toContain('@Home dust 2.5');
});

it('stops without a file when the request was cancelled or the person erased before the job ran', function (string $what): void {
    Queue::fake([ExportDataJob::class]);
    [$user, , , $child] = RightsFixtures::family();
    [$request, $job] = expAsk($user, $child);
    if ($what === 'cancelled') {
        PeopleFixtures::form('post', "/app/data-requests/{$request->id}/cancel", [], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();
    } else {
        DB::table('persons')->where('id', $child->id)->update(['erased_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    }

    app()->call([new ExportDataJob($job->id), 'handle']);

    expect($job->refresh()->status)->toBe('expired')
        ->and($job->file_id)->toBeNull()
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(AccessFixtures::notices($user, 'accounts.export_ready'))->toBe(0)
        ->and($request->refresh()->status)->toBe($what === 'cancelled' ? 'cancelled' : 'received');
})->with(['cancelled', 'erased']);

it('does nothing the second time it runs', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = expAsk($user, $person);

    app()->call([new ExportDataJob($job->id), 'handle']);

    expect(StoredFile::query()->count())->toBe(1)
        ->and($job->refresh()->status)->toBe('ready')
        ->and(AccessFixtures::notices($user, 'accounts.export_ready'))->toBe(1);
});

it('never builds one export twice: a delivery that meets a running one leaves it alone and comes back later', function (int $age, bool $taken): void {
    Queue::fake([ExportDataJob::class]);
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = expAsk($user, $person);
    $started = $this->clock->now()->subSeconds($age)->format('Y-m-d H:i:s.uP');
    DB::table('export_jobs')->where('id', $job->id)->update(['status' => 'running', 'updated_at' => $started]);
    $before = (array) DB::table('export_jobs')->where('id', $job->id)->first();
    $second = (new ExportDataJob($job->id))->withFakeQueueInteractions();

    app()->call([$second, 'handle']);

    if ($taken) {
        // The first worker has been stopped for certain (its own time limit), so this one builds the file.
        $second->assertNotReleased();
        expect($job->refresh()->status)->toBe('ready')->and($request->refresh()->status)->toBe('done')
            ->and(StoredFile::query()->count())->toBe(1);

        return;
    }
    $second->assertReleased(330);
    expect((array) DB::table('export_jobs')->where('id', $job->id)->first())->toBe($before)
        ->and($request->refresh()->status)->toBe('received')
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(AccessFixtures::notices($user, 'accounts.export_ready'))->toBe(0);
})->with([
    'just started' => [0, false], 'at its time limit' => [300, false], 'past its time limit' => [301, true],
]);

it('puts a try that failed back in line, so the next try is not refused as running', function (): void {
    Queue::fake([ExportDataJob::class]);
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = expAsk($user, $person);
    $broken = new ArrayObject(['throws' => true]);
    app()->instance('exp.broken', new class($broken) implements PersonDataSection
    {
        public function __construct(private readonly ArrayObject $state) {}

        public function key(): string
        {
            return 'exp.broken';
        }

        public function tables(): array
        {
            return [];
        }

        public function export(string $personId, ExportBundle $bundle): void
        {
            if ($this->state['throws']) {
                throw new RuntimeException('the section did not answer');
            }
        }

        public function erase(string $personId, ErasureContext $ctx): ErasureReport
        {
            return new ErasureReport;
        }
    });
    app()->tag(['exp.broken'], PersonDataRegistry::SECTIONS);
    $run = fn () => app()->call([(new ExportDataJob($job->id))->withFakeQueueInteractions(), 'handle']);

    expect($run)->toThrow(RuntimeException::class, 'the section did not answer')
        ->and($job->refresh()->status)->toBe('queued');
    $broken['throws'] = false;
    $run();

    expect($job->refresh()->status)->toBe('ready')->and(StoredFile::query()->count())->toBe(1);
});

it('tries three times, then marks the export failed and tells operations, never the patient', function (): void {
    Queue::fake([ExportDataJob::class]);
    [$user, $person] = PeopleFixtures::patient();
    $ops = [AccessFixtures::staff(['OPS'], 'Ops One'), AccessFixtures::staff(['OPS'], 'Ops Two')];
    $finance = AccessFixtures::staff(['FIN'], 'Fin One');
    [$request, $job] = expAsk($user, $person);

    $run = new ExportDataJob($job->id);
    $run->failed(new RuntimeException('the store did not answer for Rahima'));
    $run->failed(new RuntimeException('again'));

    expect($run->tries)->toBe(3)
        ->and($run->queue)->toBe('reports')
        ->and($job->refresh()->status)->toBe('failed')
        ->and($request->refresh()->status)->toBe('received')
        ->and(AccessFixtures::audits('export.failed'))->toHaveCount(1)
        ->and(RightsFixtures::auditText('export.failed'))->not->toContain('Rahima')
        ->and(AccessFixtures::notices($ops[0], 'accounts.export_failed'))->toBe(1)
        ->and(AccessFixtures::notices($ops[1], 'accounts.export_failed'))->toBe(1)
        ->and(AccessFixtures::notices($finance, 'accounts.export_failed'))->toBe(0)
        ->and(AccessFixtures::notices($user, 'accounts.export_failed'))->toBe(0)
        ->and(DB::table('notifications')->where('user_id', $user->id)->count())->toBe(0);
});

it('asks the registered person sections and never a user section', function (): void {
    $called = new ArrayObject;
    app()->instance('exp.user_section', new class($called) implements UserDataSection
    {
        public function __construct(private readonly ArrayObject $called) {}

        public function key(): string
        {
            return 'exp.user';
        }

        public function tables(): array
        {
            return ['staff_profiles'];
        }

        public function exportForUser(string $userId): array
        {
            $this->called->append('export');

            return ['secret' => 'never-in-a-person-export'];
        }

        public function eraseForUser(string $userId, ErasureRun $run): void
        {
            $this->called->append('erase');
        }
    });
    app()->tag(['exp.user_section'], PersonDataRegistry::USER_SECTIONS);
    [$user, $person] = PeopleFixtures::patient();

    [, $job] = expAsk($user, $person);

    expect(array_map(fn ($section): string => $section->key(), app(PersonDataRegistry::class)->sections()))
        ->toBe(['accounts.caregivers', 'accounts.consent', 'accounts.family', 'accounts.profile', 'accounts.requests', 'admin.incidents', 'ai.chats', 'ai.drafts', 'booking.bookings', 'calls.consults', 'doctors.chats', 'foundation.security', 'payments.money', 'perks.perks', 'prescriptions.prescriptions', 'services.orders', 'support.cases', 'vault.items'])
        ->and(array_map(fn ($section): string => $section->key(), app(PersonDataRegistry::class)->userSections()))->toContain('exp.user')
        ->and($called->getArrayCopy())->toBe([])
        ->and(implode("\n", RightsFixtures::zip((string) $job->file_id)))->not->toContain('never-in-a-person-export');
});

it('checks the shape of what it writes: required fields and value sets per resource type', function (): void {
    $patient = ['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['text' => 'Rahima']], 'gender' => 'female', 'birthDate' => '1990-04-12'];
    $good = ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [
        ['resource' => $patient],
        ['resource' => ['resourceType' => 'RelatedPerson', 'id' => 'r1', 'patient' => ['reference' => 'Patient/p1'], 'name' => [['text' => 'Karim']]]],
        ['resource' => ['resourceType' => 'AllergyIntolerance', 'id' => 'a1', 'patient' => ['reference' => 'Patient/p1'], 'code' => ['text' => 'Penicillin']]],
        ['resource' => ['resourceType' => 'Condition', 'id' => 'c1', 'subject' => ['reference' => 'Patient/p1'], 'code' => ['text' => 'Diabetes']]],
        ['resource' => ['resourceType' => 'Consent', 'id' => 'k1', 'status' => 'active', 'scope' => ['coding' => [['code' => 'patient-privacy']]],
            'category' => [['text' => 'signup_required']], 'patient' => ['reference' => 'Patient/p1'], 'dateTime' => '2027-01-15T06:00:00Z']],
    ]];
    $bad = ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [
        ['resource' => [...$patient, 'gender' => 'woman', 'birthDate' => '12 April']],
        ['resource' => ['resourceType' => 'AllergyIntolerance', 'id' => 'a1', 'patient' => ['reference' => 'Patient/someone-else'], 'code' => []]],
        ['resource' => ['resourceType' => 'Consent', 'id' => 'k1', 'status' => 'yes', 'patient' => ['reference' => 'Patient/p1']]],
        ['resource' => ['resourceType' => 'Condition', 'subject' => ['reference' => 'Patient/p1'], 'code' => ['text' => 'Diabetes']]],
    ]];

    $checked = FhirShape::check($bad);

    expect(FhirShape::check($good))->toBe(['valid' => true, 'checked' => 5, 'errors' => []])
        ->and($checked['valid'])->toBeFalse()
        ->and($checked['checked'])->toBe(4)
        ->and($checked['errors'])->toContain('Patient/p1: gender', 'Patient/p1: birthDate', 'AllergyIntolerance/a1: patient.reference', 'AllergyIntolerance/a1: code',
            'Consent/k1: status', 'Consent/k1: scope', 'Consent/k1: category', 'Consent/k1: dateTime', 'Condition/?: id')
        ->and(FhirShape::check(['resourceType' => 'Bundle', 'type' => 'batch', 'entry' => []])['errors'])->toContain('Bundle: type', 'Bundle: no Patient')
        ->and(implode(' ', $checked['errors']))->not->toContain('Rahima');
});
