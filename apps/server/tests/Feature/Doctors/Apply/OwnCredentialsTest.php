<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Models\DoctorCredential;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;

/*
 * DC-26, the documents after the approval (plan-WP-11 decisions 16, 20, 47): a renewal waits beside the accepted document,
 * which stays accepted; a missing one can be added. Runs against the test buckets, every object is removed afterwards.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::doctor();
    ApplyFixtures::signIn($this->doctor);
    $this->send = fn (array $data) => ApplyFixtures::send('POST', '/console/credentials',
        ['type' => 'bmdc_registration', 'files' => [ApplyFixtures::upload(ApplyFixtures::pdf(), 'a.pdf')], ...$data], from: '/console/credentials');
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('marks what ends soon and what can be renewed', function (): void {
    app(SettingsService::class)->asSystem()->set('doctors.credential_warn_days', 60, SettingScope::global(), 'Sixty days in the test');
    $soon = ApplyFixtures::paper($this->doctor, 'bmdc_registration', 'verified', ['expires_on' => '2027-03-16']);
    $later = ApplyFixtures::paper($this->doctor, 'specialist_certificate', 'verified', ['expires_on' => '2027-03-17']);
    $endless = ApplyFixtures::paper($this->doctor, 'degree_certificate', 'verified', ['expires_on' => null]);
    $waiting = ApplyFixtures::paper($this->doctor, 'nid', 'pending', ['expires_on' => null]);
    $refused = ApplyFixtures::paper($this->doctor, 'background', 'rejected', ['expires_on' => null]);

    $page = ApplyFixtures::props('/console/credentials', 'console/credentials/index');
    $rows = array_column($page['credentials'], null, 'id');
    $marks = fn (DoctorCredential $paper): array => [$rows[$paper->id]['isDueSoon'], $rows[$paper->id]['canRenew'], $rows[$paper->id]['removeUrl']];

    expect($marks($soon))->toBe([true, true, null])->and($marks($later))->toBe([false, true, null])->and($marks($endless))->toBe([false, true, null])
        ->and($marks($waiting))->toBe([false, false, null])->and($marks($refused))->toBe([false, false, null])
        ->and($rows[$refused->id]['refusedReason'])->toBe('The scan could not be read.')
        ->and(array_column($page['missingDocuments'], 'typeCode'))->toBe(['background']);
});

it('keeps the accepted document while its renewal waits', function (): void {
    $old = ApplyFixtures::paper($this->doctor, 'bmdc_registration', 'verified');
    ApplyFixtures::templates('staff.doctor_application_waiting');
    $lead = AccessFixtures::staff(['ML']);

    ($this->send)(['replaces_id' => $old->id, 'number' => 'A-7'])->assertStatus(303);

    $new = DoctorCredential::query()->where('status', 'pending')->sole();
    expect(ApplyFixtures::errors())->toBe([])
        ->and($new->only(['replaces_id', 'type', 'number']))->toBe(['replaces_id' => $old->id, 'type' => 'bmdc_registration', 'number' => 'A-7'])
        ->and($old->refresh()->status)->toBe('verified')
        ->and($this->doctor->refresh()->is_bookable)->toBeTrue()
        ->and(AccessFixtures::notices($lead, 'staff.doctor_application_waiting'))->toBe(1);
    $rows = array_column(ApplyFixtures::props('/console/credentials', 'console/credentials/index')['credentials'], 'canRenew', 'id');
    expect($rows)->toBe([$new->id => false, $old->id => false]);

    // The same file once more is the renewal that waits: its answer can have been lost. Another file is refused.
    ($this->send)(['replaces_id' => $old->id])->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe([])
        ->and(DoctorCredential::query()->count())->toBe(2)
        ->and(AccessFixtures::notices($lead, 'staff.doctor_application_waiting'))->toBe(1);
    ($this->send)(['replaces_id' => $old->id, 'files' => [ApplyFixtures::upload(ApplyFixtures::picture())]])->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe(['files' => ApplyFixtures::words('renewal_waiting')])
        ->and(StoredFile::query()->whereNull('deleted_at')->whereNotNull('uploaded_by')->count())->toBe(1);
});

it('takes the same file as a document of its own beside a renewal that waits', function (): void {
    $old = ApplyFixtures::paper($this->doctor, 'other', 'verified');
    ($this->send)(['type' => 'other', 'replaces_id' => $old->id])->assertStatus(303);
    ($this->send)(['type' => 'other'])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe([])
        ->and(DoctorCredential::query()->where('status', 'pending')->where('replaces_id', $old->id)->count())->toBe(1)
        ->and(DoctorCredential::query()->where('status', 'pending')->whereNull('replaces_id')->count())->toBe(1);
});

it('renews only an own accepted document of the same type', function (): void {
    $waiting = ApplyFixtures::paper($this->doctor, 'bmdc_registration', 'pending');
    $degree = ApplyFixtures::paper($this->doctor, 'degree_certificate', 'verified');
    $foreign = ApplyFixtures::paper(ApplyFixtures::doctor(), 'bmdc_registration', 'verified');

    foreach ([$waiting, $degree] as $paper) {
        ($this->send)(['replaces_id' => $paper->id])->assertStatus(303);
        expect(ApplyFixtures::errors())->toBe(['files' => ApplyFixtures::words('renewal_not_possible')]);
    }
    ($this->send)(['replaces_id' => $foreign->id])->assertNotFound();
    ($this->send)(['replaces_id' => (string) Str::uuid7()])->assertNotFound();
    expect(DoctorCredential::query()->count())->toBe(3);
});

it('takes a missing document, also from a suspended doctor', function (): void {
    $doctor = ApplyFixtures::doctor('suspended');
    ApplyFixtures::signIn($doctor);

    ($this->send)(['type' => 'background'])->assertStatus(303);

    expect(DoctorCredential::query()->where('doctor_id', $doctor->id)->sole()->only(['type', 'status', 'replaces_id']))
        ->toBe(['type' => 'background', 'status' => 'pending', 'replaces_id' => null]);
});

it('has no other door: not for an applicant, a doctor who left, or a login without a row', function (Closure $make, array $answers): void {
    ApplyFixtures::signIn($make());

    expect(ApplyFixtures::page('/console/credentials')->getStatusCode())->toBeIn($answers)
        ->and(($this->send)([])->getStatusCode())->toBeIn($answers)
        ->and(ApplyFixtures::page('/console/profile')->getStatusCode())->toBeIn($answers)
        ->and(ApplyFixtures::send('PUT', '/console/profile', ['languages' => ['bn'], 'contact_phone' => null])->getStatusCode())->toBeIn($answers)
        ->and(ApplyFixtures::send('POST', '/console/profile/change', ['bio_en' => 'New.'])->getStatusCode())->toBeIn($answers)
        ->and(DoctorCredential::query()->count())->toBe(0)
        ->and(StoredFile::query()->whereNull('deleted_at')->count())->toBe(0);
})->with([
    'an applicant' => [fn () => ApplyFixtures::applicant('applied'), [403, 404]],
    'a doctor who left' => [fn () => ApplyFixtures::doctor('left'), [404]],
    'a doctor login without a row' => [fn () => FactorsFixtures::user(['DOC'], kind: 'doctor'), [404]],
]);
