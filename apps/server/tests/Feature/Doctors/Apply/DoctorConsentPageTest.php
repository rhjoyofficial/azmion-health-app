<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\DoctorConsentRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The onboarding text of a doctor after the approval (plan-WP-11 decisions 9 and 46): a new version asks again, one row
 * says who agreed to which text, and nothing is agreed to without a tick on the newest one.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    $this->give = fn (array $data) => ApplyFixtures::send('POST', '/console/consent/doctor', $data, from: '/console/consent/doctor');
});

/** The newest text gets version $version, in both languages. */
function wp11a_publish(int $version): void
{
    foreach (['bn', 'en'] as $locale) {
        $old = (array) DB::table('consent_documents')->where('key', 'doctor_onboarding')->where('locale', $locale)->where('version', 1)->first();
        // One published text for each language (consent_documents_published_key_unique, WP-08).
        DB::table('consent_documents')->where('key', 'doctor_onboarding')->where('locale', $locale)->where('status', 'published')->update(['status' => 'retired']);
        DB::table('consent_documents')->insert([...$old, 'id' => (string) Str::uuid7(), 'version' => $version, 'body' => "One paragraph.\n\nThe second one."]);
    }
}

it('keeps the consent once, with who, which text and when', function (string $status): void {
    $doctor = ApplyFixtures::doctor($status, ['is_bookable' => false]);
    ApplyFixtures::signIn($doctor);
    expect(ApplyFixtures::props('/console/consent/doctor', 'console/consent/doctor'))->toMatchArray(['given' => null, 'isCurrent' => false]);

    ($this->give)(['consent' => true, 'consent_version' => 1])->assertStatus(303);
    ($this->give)(['consent' => true, 'consent_version' => 1])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe([])
        ->and(DoctorConsentRecord::query()->sole()->given_by_user_id)->toBe($doctor->user_id)
        ->and(AccessFixtures::audits('doctor_consent.recorded'))->toHaveCount(1)
        ->and(ApplyFixtures::props('/console/consent/doctor', 'console/consent/doctor'))
        ->toMatchArray(['given' => ['version' => 1, 'at' => '2027-01-15T06:00:00Z'], 'isCurrent' => true]);
})->with(['approved', 'suspended']);

it('asks again when a new text is published, and says so on the pages of the doctor', function (): void {
    $doctor = ApplyFixtures::doctor();
    ApplyFixtures::signIn($doctor);
    ($this->give)(['consent' => true, 'consent_version' => 1]);
    expect(ApplyFixtures::props('/console/credentials', 'console/credentials/index')['consentDueUrl'])->toBeNull();

    wp11a_publish(2);

    $page = ApplyFixtures::props('/console/consent/doctor', 'console/consent/doctor');
    expect($page['consent'])->toMatchArray(['version' => 2, 'body' => ['One paragraph.', 'The second one.'], 'isDraft' => false])
        ->and($page['given'])->toMatchArray(['version' => 1])
        ->and($page['isCurrent'])->toBeFalse()
        ->and(ApplyFixtures::props('/console/credentials', 'console/credentials/index')['consentDueUrl'])->toEndWith('/console/consent/doctor')
        ->and(ApplyFixtures::props('/console/profile', 'console/profile/edit')['consentDueUrl'])->toEndWith('/console/consent/doctor');

    ($this->give)(['consent' => true, 'consent_version' => 1])->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe(['consent' => ApplyFixtures::words('doctor_consent_required')]);
    ($this->give)(['consent' => true, 'consent_version' => 2])->assertStatus(303);
    expect(DoctorConsentRecord::query()->count())->toBe(2);
});

it('asks for the tick', function (array $data): void {
    ApplyFixtures::signIn(ApplyFixtures::doctor());

    ($this->give)($data)->assertStatus(303);
    expect(ApplyFixtures::errors())->not->toBe([])->and(DoctorConsentRecord::query()->count())->toBe(0);
})->with([[['consent' => false, 'consent_version' => 1]], [['consent_version' => 1]], [['consent' => true]], [[]]]);

it('is not found for an applicant, a doctor who left, and staff', function (Closure $make): void {
    ApplyFixtures::signIn($make());

    ApplyFixtures::page('/console/consent/doctor')->assertNotFound();
    ($this->give)(['consent' => true, 'consent_version' => 1])->assertNotFound();
    expect(DoctorConsentRecord::query()->count())->toBe(0);
})->with([
    'an applicant' => [fn () => ApplyFixtures::applicant()],
    'one who waits' => [fn () => ApplyFixtures::applicant('applied')],
    'a doctor who left' => [fn () => ApplyFixtures::doctor('left')],
    'a doctor login without a row' => [fn () => FactorsFixtures::user(['DOC'], kind: 'doctor')],
]);

it('is refused to every role that is not the doctor', function (string $role): void {
    ApplyFixtures::doctor();
    ApplyFixtures::signIn(FactorsFixtures::user([$role]));

    expect(ApplyFixtures::page('/console/consent/doctor')->getStatusCode())->not->toBe(200);
    ($this->give)(['consent' => true, 'consent_version' => 1]);
    expect(DoctorConsentRecord::query()->count())->toBe(0);
})->with(['PAT', 'FAD', 'CG', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR']);

it('writes for the doctor who is signed in, whatever id the form names', function (): void {
    $other = ApplyFixtures::doctor();
    $doctor = ApplyFixtures::doctor();
    ApplyFixtures::signIn($doctor);

    ($this->give)(['consent' => true, 'consent_version' => 1, 'doctor_id' => $other->id, 'user_id' => $other->user_id])->assertStatus(303);

    expect(DoctorConsentRecord::query()->sole()->only(['doctor_id', 'given_by_user_id']))
        ->toBe(['doctor_id' => $doctor->id, 'given_by_user_id' => $doctor->user_id]);
});
