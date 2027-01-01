<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PatientIds;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;
use Tests\Support\AuditLogFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\HelperFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * Whose side a reader of the office is on (plan-WP-24 decision 18): one case for each kind of side that PersonAccess::standsBy says yes to.
 * PersonAccessSameAnswerTest compares the two for everybody of a whole family, so that a new kind is missed nowhere.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    [$this->holder, $this->own, $this->group, $this->child] = RightsFixtures::family();
    $this->reader = AccessFixtures::staff(['ADM']);
});

function patientIds_grant(Person $person, string $source, string $type, string $to, array $row = []): void
{
    AccessGrant::factory()->create(['person_id' => $person->id, 'source' => $source, 'grantee_type' => $type, 'grantee_id' => $to, 'scope' => 'consults',
        'valid_from' => CarbonImmutable::now()->subHour(), 'valid_until' => CarbonImmutable::now()->addDays(7), 'granted_by' => test()->holder->id, ...$row]);
}

/** A doctor whose login is another one than the reader's, or the very same. */
function patientIds_doctor(User $login): string
{
    return Doctor::factory()->create(['user_id' => $login->id])->id;
}

it('finds each kind of side that somebody can stand on', function (Closure $side, bool $isTheirs): void {
    [$viewer, $person] = $side();
    $found = app(PatientIds::class)->sideOf($viewer);

    expect(in_array($person->id, $found['persons'], true))->toBe($isTheirs)
        ->and(app(PersonAccess::class)->standsBy($viewer, $person->id) || $viewer->is($this->reader))->toBe($isTheirs || $viewer->is($this->reader));
})->with([
    'their own record' => [fn (): array => [test()->holder, test()->own], true],
    'the record of their second login with the same phone' => [function (): array {
        AuditLogFixtures::samePhone(test()->reader, test()->holder);

        return [test()->reader, test()->own];
    }, true],
    'a child they manage' => [fn (): array => [test()->holder, test()->child], true],
    'a child they have removed' => [function (): array {
        RightsFixtures::remove(test()->holder, test()->group, test()->child);

        return [test()->holder, test()->child];
    }, true],
    'somebody they care for' => [fn (): array => [RightsFixtures::caregiver(test()->own), test()->own], true],
    'somebody of the family who shares with them' => [function (): array {
        [$adult, $theirs] = PeopleFixtures::patient('Nasrin Akter');
        PeopleFixtures::adult(test()->group, $theirs, manages: false);
        PeopleFixtures::share(test()->own, $adult, ['consults']);

        return [$adult, test()->own];
    }, true],
    'a patient who shares with them as their doctor' => [function (): array {
        $login = AccessFixtures::staff(['DOC'], null, 'doctor');
        patientIds_grant(test()->own, 'doctor_share', 'doctor', patientIds_doctor($login));

        return [$login, test()->own];
    }, true],
    'such a patient, from their login of the office' => [function (): array {
        $login = AccessFixtures::staff(['DOC'], null, 'doctor');
        patientIds_grant(test()->own, 'doctor_share', 'doctor', patientIds_doctor($login));
        AuditLogFixtures::samePhone(test()->reader, $login);

        return [test()->reader, test()->own];
    }, true],
    'a share that was taken back' => [function (): array {
        $login = AccessFixtures::staff(['DOC'], null, 'doctor');
        patientIds_grant(test()->own, 'doctor_share', 'doctor', patientIds_doctor($login), ['revoked_at' => CarbonImmutable::now()->subMinute()]);

        return [$login, test()->own];
    }, false],
    'a patient they are helping as a health worker' => [function (): array {
        HelperFixtures::session($worker = HelperFixtures::worker(), test()->own);

        return [$worker, test()->own];
    }, true],
    'a patient whose help has ended' => [function (): array {
        HelperFixtures::session($worker = HelperFixtures::worker(), test()->own, ['status' => 'closed', 'closed_at' => CarbonImmutable::now(), 'closed_by' => 'worker']);

        return [$worker, test()->own];
    }, false],
    'a stranger' => [fn (): array => [test()->reader, test()->own], false],
]);

it('names the logins of the patient, never one of the office', function (): void {
    AuditLogFixtures::samePhone($this->reader, $this->holder);

    expect(app(PatientIds::class)->sideOf($this->reader)['logins'])->toBe([$this->holder->id]);
});
