<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Support\PermissionSet;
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
