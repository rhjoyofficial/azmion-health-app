<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Support\PermissionSet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AuditLogFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RightsFixtures;

/*
 * The audit log of the office (AD-56, plan-WP-24 decision 18): time, who, what kind of action, which thing. It is no door to patients: no
 * filter by person, a thing of a patient shows its kind and its id alone, an id of a person is answered as an unknown one. Every search is
 * one row of the log itself.
 */

const AUDIT24_REASON = 'A question of the health authority';

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->patient, $this->person] = BookingFixtures::signedUp();
    $this->booking = Booking::factory()->create(['person_id' => $this->person->id, 'status' => 'completed']);
    $this->consult = Consult::factory()->closed()->create(['booking_id' => $this->booking->id]);
    $this->office = AccessFixtures::staff(['OPS'], 'Nadia Office');
    $this->admin = AccessFixtures::staff(['ADM'], 'Ada Admin');
    OfficeFixtures::signIn($this->admin);
});

/** @return list<string> */
function audit24_logged(): array
{
    return DB::table('audit_logs')->where('action', 'audit_log.searched')->orderBy('id')->pluck('after')->all();
}

it('opens for nobody but an admin and a medical lead', function (string $role, bool $may): void {
    OfficeFixtures::signIn(AccessFixtures::staff([$role]));
    $page = OfficeFixtures::visit(AuditLogFixtures::PAGE);
    $search = AuditLogFixtures::ask(['reason' => AUDIT24_REASON]);

    $may ? $page->assertOk() : $page->assertForbidden();
    $may ? $search->assertRedirect() : $search->assertForbidden();
    expect(audit24_logged())->toHaveCount($may ? 1 : 0);
})->with([['ADM', true], ['ML', true], ['OPS', false], ['FIN', false], ['APR', false], ['CE', false]]);

it('shows nothing before somebody searches, and writes nothing down for that', function (): void {
    AuditLogFixtures::row('setting.changed', 'settings', (string) Str::uuid7());
    $page = AuditLogFixtures::props(AuditLogFixtures::PAGE);

    expect($page)->toMatchArray(['rows' => null, 'asked' => null, 'isOver' => false, 'needsReason' => false, 'mostDays' => 31])->and(audit24_logged())->toBe([]);
});

it('asks for a time of at most 31 days, and for a kind of thing with its id', function (array $asked, string $wrong): void {
    AuditLogFixtures::ask($asked)->assertSessionHasErrors([$wrong]);
    expect(audit24_logged())->toBe([]);
})->with([
    'no first day' => [['from' => ''], 'from'],
    'no last day' => [['to' => ''], 'to'],
    'a first day that is none' => [['from' => '2027-02-31', 'to' => '2027-03-04'], 'from'],
    'a first day in words' => [['from' => 'yesterday'], 'from'],
    'a first day that is a list' => [['from' => ['2027-01-01']], 'from'],
    'a last day that is none' => [['to' => '2027-13-40'], 'to'],
    'the wrong way round' => [['from' => '2027-01-20', 'to' => '2027-01-19'], 'to'],
    '32 days' => [['from' => '2027-01-01', 'to' => '2027-02-01'], 'to'],
    'a thing without its id' => [['kind' => 'settings'], 'id'],
    'an id without its kind' => [['id' => '0194b3a0-0000-7000-8000-0000000000b1'], 'kind'],
    'no id at all' => [['kind' => 'settings', 'id' => 'everything'], 'id'],
    'a kind that is a person' => [['kind' => 'persons', 'id' => '0194b3a0-0000-7000-8000-0000000000b1'], 'kind'],
    'words for an action' => [['action' => 'Rahima Begum'], 'action'],
    'a name for who' => [['actor' => 'Rahima Begum'], 'actor'],
]);

it('counts the days as Dhaka does', function (): void {
    foreach (['2027-01-09 17:59:59.999999+00' => 'before', '2027-01-09 18:00:00+00' => 'first', '2027-01-10 17:59:59.999999+00' => 'last', '2027-01-10 18:00:00+00' => 'after'] as $at => $name) {
        AuditLogFixtures::row("setting.{$name}", 'settings', (string) Str::uuid7(), ['at' => $at]);
    }

    expect(AuditLogFixtures::actions(['from' => '2027-01-10', 'to' => '2027-01-10']))->toBe(['setting.last', 'setting.first']);
});

it('finds by who, by the kind of action and by the thing, the newest first', function (): void {
    $setting = (string) Str::uuid7();
    AuditLogFixtures::row('setting.changed', 'settings', $setting, ['by' => $this->admin->id, 'at' => '2027-01-10 08:00:00+00']);
    AuditLogFixtures::row('booking.cancelled', 'bookings', $this->booking->id, ['by' => $this->office->id, 'at' => '2027-01-11 08:00:00+00']);
    AuditLogFixtures::row('setting.changed', 'settings', (string) Str::uuid7(), ['by' => $this->office->id, 'at' => '2027-01-12 08:00:00+00']);
    $until = ['to' => '2027-01-12'];

    expect(AuditLogFixtures::actions($until))->toBe(['setting.changed', 'booking.cancelled', 'setting.changed'])
        ->and(AuditLogFixtures::actions(['actor' => $this->office->id] + $until))->toBe(['setting.changed', 'booking.cancelled'])
        ->and(AuditLogFixtures::actions(['action' => 'booking.cancelled'] + $until))->toBe(['booking.cancelled'])
        ->and(AuditLogFixtures::actions(['kind' => 'settings', 'id' => $setting] + $until))->toBe(['setting.changed'])
        ->and(AuditLogFixtures::actions(['kind' => 'settings', 'id' => $setting, 'actor' => $this->office->id] + $until))->toBe([]);
});

it('writes one row for a search with its filter, and none for its next pages', function (): void {
    foreach (range(1, 120) as $no) {
        // All at one moment: the id keeps them apart.
        AuditLogFixtures::row('setting.changed', 'settings', (string) Str::uuid7(), ['at' => '2027-01-10 08:00:00+00']);
    }
    $page = AuditLogFixtures::search(['action' => 'setting.changed']);
    $seen = array_column($page['rows']['data'], 'id');
    expect($seen)->toHaveCount(50);
    while ($page['rows']['links']['next'] !== null) {
        $page = AuditLogFixtures::props($page['rows']['links']['next']);
        $seen = [...$seen, ...array_column($page['rows']['data'], 'id')];
    }
    expect($seen)->toHaveCount(120)->and(array_unique($seen))->toHaveCount(120)->and(audit24_logged())->toHaveCount(1)
        ->and(json_decode(audit24_logged()[0], true))->toEqual(['since_at' => '2027-01-01', 'until_at' => '2027-01-31', 'action' => 'setting.changed']);

    AuditLogFixtures::search(['kind' => 'bookings', 'id' => $this->booking->id, 'actor' => $this->office->id]);
    expect(json_decode(audit24_logged()[1], true))->toEqual(['since_at' => '2027-01-01', 'until_at' => '2027-01-31', 'actor_id' => $this->office->id, 'subject_type' => 'bookings', 'subject_id' => $this->booking->id])
        ->and(DB::table('audit_logs')->where('action', 'audit_log.searched')->pluck('actor_user_id')->unique()->all())->toBe([$this->admin->id]);
});

it('shows the open values of a thing of the office, and hides a hash and every id of a patient among them', function (): void {
    AuditLogFixtures::row('setting.changed', 'settings', (string) Str::uuid7(), ['by' => $this->office->id, 'role' => 'OPS', 'reason' => 'The new price list',
        'before' => ['status' => 'old', 'phone' => AuditLogger::HMAC_PREFIX.'aa', 'partner_id' => $this->office->id],
        'after' => ['status' => 'new', 'phone' => AuditLogger::HMAC_PREFIX.'bb', 'partner_id' => $this->person->id, 'ids' => ['x', strtoupper($this->patient->id)]]]);
    $page = AuditLogFixtures::search(['action' => 'setting.changed']);
    $row = $page['rows']['data'][0];

    expect($row['actor'])->toBe(['kind' => 'user', 'id' => $this->office->id, 'label' => 'Nadia Office', 'role' => 'OPS'])
        ->and($row['reason'])->toBe('The new price list')
        ->and($row['changes'])->toBe([
            ['field' => 'ids', 'kind' => 'hidden', 'before' => null, 'after' => null], ['field' => 'partner_id', 'kind' => 'hidden', 'before' => null, 'after' => null],
            ['field' => 'phone', 'kind' => 'hidden', 'before' => null, 'after' => null], ['field' => 'status', 'kind' => 'clear', 'before' => 'old', 'after' => 'new'],
        ])
        ->and(strtolower((string) json_encode($page['rows'])))->not->toContain($this->person->id)->not->toContain($this->patient->id)->not->toContain('hmac');
});

it('shows of a thing of a patient its kind and its id alone, and of a person not even the id', function (): void {
    $with = ['by' => $this->patient->id, 'role' => 'PAT', 'for' => $this->person->id, 'reason' => 'She has a high fever', 'after' => ['status' => 'sent', 'person_id' => $this->person->id]];
    AuditLogFixtures::row('booking.cancelled', 'bookings', $this->booking->id, $with);
    AuditLogFixtures::row('person.updated', 'persons', $this->person->id, $with);
    AuditLogFixtures::row('auth.signed_in', 'users', $this->patient->id, $with);
    // A table nobody has put on a list is closed.
    AuditLogFixtures::row('new.thing', 'things_of_tomorrow', $this->consult->id, $with);
    $page = AuditLogFixtures::search();
    $rows = array_column($page['rows']['data'], null, 'action');

    foreach (['booking.cancelled' => $this->booking->id, 'person.updated' => null, 'auth.signed_in' => null, 'new.thing' => $this->consult->id] as $action => $id) {
        expect($rows[$action]['thing']['id'])->toBe($id)->and($rows[$action]['changes'])->toBe([])->and($rows[$action]['reason'])->toBeNull()
            ->and($rows[$action]['actor'])->toBe(['kind' => 'patient', 'id' => null, 'label' => null, 'role' => null]);
    }
    expect((string) json_encode($page['rows']))->not->toContain($this->person->id)->not->toContain($this->patient->id)->not->toContain('fever');
});

it('takes a login that is not known as one of the office for a patient', function (): void {
    $gone = (string) Str::uuid7();
    AuditLogFixtures::row('account.locked', 'users', $gone, ['by' => $gone, 'role' => 'OPS', 'after' => ['status' => 'locked']]);
    $row = AuditLogFixtures::search(['action' => 'account.locked'])['rows']['data'][0];

    expect($row['thing'])->toBe(['kind' => 'users', 'id' => null])->and($row['changes'])->toBe([])->and($row['actor']['kind'])->toBe('patient');
});

it('answers the id of a person as an unknown one, wherever it is typed, and keeps it in the log', function (array $asked): void {
    foreach (['persons' => $this->person->id, 'users' => $this->patient->id, 'bookings' => $this->person->id, 'settings' => $this->patient->id] as $type => $id) {
        AuditLogFixtures::row('thing.changed', $type, $id, ['by' => $this->patient->id]);
    }
    $asked = array_map(fn (string $value): string => ['PERSON' => $this->person->id, 'LOGIN' => $this->patient->id][$value] ?? $value, $asked);
    $unknown = array_map(fn (string $value): string => Str::isUuid($value) ? '0194b3a0-0000-7000-8000-0000000000b1' : $value, $asked);
    $answer = AuditLogFixtures::search($asked);

    expect($answer['rows'])->toBe(AuditLogFixtures::search($unknown)['rows'])->and($answer['rows']['data'])->toBe([])
        ->and(audit24_logged()[0])->toContain(collect($asked)->first(fn (string $value): bool => Str::isUuid($value)));
})->with([
    'as a login' => [['kind' => 'users', 'id' => 'LOGIN']],
    'as another thing' => [['kind' => 'bookings', 'id' => 'PERSON']],
    'as a thing of the office' => [['kind' => 'settings', 'id' => 'LOGIN']],
    'as who' => [['actor' => 'LOGIN']],
    'as who, by the person' => [['actor' => 'PERSON']],
]);

it('shows a medical lead clinical things only, for a reason that is kept', function (): void {
    $lead = AccessFixtures::staff(['ML']);
    foreach (['consults' => $this->consult->id, 'bookings' => $this->booking->id, 'settings' => (string) Str::uuid7(), 'users' => $this->office->id] as $type => $id) {
        AuditLogFixtures::row("{$type}.changed", $type, $id, ['by' => $this->office->id, 'after' => ['status' => 'new']]);
    }
    OfficeFixtures::signIn($lead);
    AuditLogFixtures::ask()->assertSessionHasErrors(['reason']);
    AuditLogFixtures::ask(['reason' => 'too short'])->assertSessionHasErrors(['reason']);
    AuditLogFixtures::ask(['reason' => AUDIT24_REASON, 'kind' => 'bookings', 'id' => $this->booking->id])->assertSessionHasErrors(['kind']);
    expect(audit24_logged())->toBe([]);

    $page = AuditLogFixtures::search(['reason' => AUDIT24_REASON]);
    expect(array_column($page['rows']['data'], 'action'))->toBe(['consults.changed'])
        ->and($page['rows']['data'][0]['thing'])->toBe(['kind' => 'consults', 'id' => $this->consult->id])
        ->and($page['needsReason'])->toBeTrue()->and($page['kinds'])->toContain('consults')->not->toContain('bookings')->not->toContain('settings')
        ->and(DB::table('audit_logs')->where('action', 'audit_log.searched')->value('reason'))->toBe(AUDIT24_REASON)
        // It may name an illness, so it does not come back to the page.
        ->and((string) json_encode($page))->not->toContain(AUDIT24_REASON);
});

it('gives a copy of the role of the admin no more than a medical lead', function (): void {
    OfficeFixtures::signIn(AccessFixtures::staff([AccessFixtures::customRole('ADM', 'ADM_COPY')->code]));

    expect(AuditLogFixtures::props(AuditLogFixtures::PAGE)['needsReason'])->toBeTrue();
    AuditLogFixtures::ask()->assertSessionHasErrors(['reason']);
});

it('shows nobody a row about their own record or that of their family, also not by its id', function (): void {
    [$holder, $own, , $child] = RightsFixtures::family();
    $booking = Booking::factory()->create(['person_id' => $child->id, 'status' => 'completed']);
    $consult = Consult::factory()->closed()->create(['booking_id' => $booking->id]);
    $by = ['by' => $this->office->id];
    foreach (['bookings' => $booking->id, 'consults' => $consult->id, 'persons' => $own->id, 'users' => $holder->id] as $type => $id) {
        AuditLogFixtures::row("own.{$type}", $type, $id, $by);
    }
    AuditLogFixtures::row('own.acted', 'settings', (string) Str::uuid7(), ['by' => $holder->id]);
    AuditLogFixtures::row('own.acted_for', 'settings', (string) Str::uuid7(), $by + ['for' => $child->id]);
    AuditLogFixtures::row('other.booking', 'bookings', $this->booking->id, $by);
    expect(AuditLogFixtures::actions(['actor' => $this->office->id]))->toHaveCount(6);

    AuditLogFixtures::samePhone($this->admin, $holder);
    expect(array_values(array_filter(AuditLogFixtures::actions(), fn (string $one): bool => ! str_starts_with($one, 'audit_log.'))))->toBe(['other.booking'])
        ->and(AuditLogFixtures::actions(['kind' => 'consults', 'id' => $consult->id]))->toBe([]);
});

it('leaves out a patient who shares with the doctor the reader also is', function (): void {
    $login = AccessFixtures::staff(['DOC'], null, 'doctor');
    $doctor = Doctor::factory()->create(['user_id' => $login->id]);
    AuditLogFixtures::row('consult.closed', 'consults', $this->consult->id, ['by' => $this->office->id]);
    expect(AuditLogFixtures::actions(['actor' => $this->office->id]))->toBe(['consult.closed']);

    AccessGrant::factory()->create(['person_id' => $this->person->id, 'source' => 'doctor_share', 'grantee_type' => 'doctor', 'grantee_id' => $doctor->id,
        'scope' => 'consults', 'valid_from' => CarbonImmutable::now()->subHour(), 'valid_until' => CarbonImmutable::now()->addDays(7), 'granted_by' => $this->patient->id]);
    AuditLogFixtures::samePhone($this->admin, $login);
    expect(AuditLogFixtures::actions(['actor' => $this->office->id]))->toBe([]);
});

it('shows the filter of a search and that it had a reason, never the reason', function (): void {
    $lead = AccessFixtures::staff(['ML']);
    OfficeFixtures::signIn($lead);
    AuditLogFixtures::ask(['reason' => 'Rahima Begum has complained about her fever', 'kind' => 'consults', 'id' => $this->consult->id])->assertSessionHasNoErrors();
    OfficeFixtures::signIn($this->admin);
    $page = AuditLogFixtures::search(['actor' => $lead->id]);
    $row = $page['rows']['data'][0];

    expect($row['action'])->toBe('audit_log.searched')->and($row['reason'])->toBeNull()->and($row['hasReason'])->toBeTrue()
        ->and(array_column($row['changes'], 'after', 'field'))->toMatchArray(['subject_type' => 'consults', 'subject_id' => $this->consult->id])
        ->and((string) json_encode($page))->not->toContain('Rahima')->not->toContain('fever');
});

it('shows a reason only where it is about a thing of the office', function (string $action, string $type, bool $isShown): void {
    $id = match ($type) {
        'users' => $this->office->id, default => (string) Str::uuid7()
    };
    AuditLogFixtures::row($action, $type, $id, ['by' => $this->office->id, 'reason' => 'Because of the fever of Rahima']);
    $row = AuditLogFixtures::search(['action' => $action])['rows']['data'][0];

    expect($row['reason'])->toBe($isShown ? 'Because of the fever of Rahima' : null)->and($row['hasReason'])->toBe($action !== 'ai.aids_read');
})->with([
    ['setting.changed', 'settings', true],
    ['role.permissions_changed', 'roles', true],
    ['staff.roles_changed', 'users', true],
    // Written when a login is locked, a doctor is hidden, a payout is stopped: often because of what a patient has said.
    ['account.locked', 'users', false],
    ['account.unlocked', 'users', false],
    ['partner_login.closed', 'users', false],
    ['doctor.status_changed', 'doctors', false],
    ['payout_hold.opened', 'payout_holds', false],
    ['video.unpublished', 'health_videos', false],
    ['partner.changed', 'partners', false],
    // A look at a patient: not even that there was a reason.
    ['ai.aids_read', 'users', false],
]);

it('leaves out what somebody has looked up about the side of the reader', function (): void {
    [$holder, $own, , $child] = RightsFixtures::family();
    $consult = Consult::factory()->closed()->create(['booking_id' => Booking::factory()->create(['person_id' => $child->id, 'status' => 'completed'])->id]);
    $other = AccessFixtures::staff(['ADM'], 'Omar Other');
    OfficeFixtures::signIn($other);
    foreach ([['kind' => 'consults', 'id' => $consult->id], ['kind' => 'bookings', 'id' => $own->id], ['actor' => $holder->id], ['kind' => 'consults', 'id' => $this->consult->id]] as $asked) {
        AuditLogFixtures::ask($asked)->assertSessionHasNoErrors();
    }
    AuditLogFixtures::row('ai.aids_read', 'users', $other->id, ['by' => $other->id, 'after' => ['about' => ['consult_id' => $consult->id]]]);
    AuditLogFixtures::row('setting.changed', 'settings', (string) Str::uuid7(), ['by' => $other->id, 'after' => []]);
    OfficeFixtures::signIn($this->admin);
    expect(AuditLogFixtures::actions(['actor' => $other->id]))->toHaveCount(6);

    AuditLogFixtures::samePhone($this->admin, $holder);
    $rows = AuditLogFixtures::search(['actor' => $other->id])['rows']['data'];
    expect(array_count_values(array_column($rows, 'action')))->toEqual(['setting.changed' => 1, 'audit_log.searched' => 1])
        ->and((string) json_encode($rows))->toContain($this->consult->id)->not->toContain($consult->id);
});

it('keeps a search for its reader alone, and not for long', function (): void {
    $url = (string) AuditLogFixtures::ask()->assertRedirect()->headers->get('Location');
    expect($url)->not->toContain('2027')->and(AuditLogFixtures::props($url)['rows'])->not->toBeNull();

    OfficeFixtures::signIn(AccessFixtures::staff(['ADM']));
    expect(AuditLogFixtures::props($url))->toMatchArray(['rows' => null, 'isOver' => true]);

    OfficeFixtures::signIn($this->admin);
    $url = (string) AuditLogFixtures::ask()->headers->get('Location');
    $this->clock->advance('3 hours');
    OfficeFixtures::signIn($this->admin);
    expect(AuditLogFixtures::props($url))->toMatchArray(['rows' => null, 'isOver' => true])
        ->and(AuditLogFixtures::props(AuditLogFixtures::PAGE.'?search=everything'))->toMatchArray(['rows' => null, 'isOver' => true]);
});

it('asks for the role anew with every page: an admin who is one no more sees clinical things only', function (): void {
    AuditLogFixtures::row('setting.changed', 'settings', (string) Str::uuid7());
    AuditLogFixtures::row('consult.closed', 'consults', $this->consult->id);
    $url = (string) AuditLogFixtures::ask()->headers->get('Location');
    UserRole::query()->where('user_id', $this->admin->id)->update(['role_id' => AccessFixtures::role('ML')->id]);
    app(PermissionSet::class)->flush();

    expect(array_column(AuditLogFixtures::props($url)['rows']['data'], 'action'))->toBe(['consult.closed']);
});
