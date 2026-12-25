<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Modules\Accounts\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * Finding a doctor (PA-21, FR-BKG-01, plan-WP-12 "Lists"). The word somebody looks for and the field of medicine say what a person
 * suffers from: both come in a header, and stand in no address, no cursor and no session.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->list = "/app/people/{$this->person->id}/book/doctors";
    PeopleFixtures::web($this->user);
});

function wp12a_a_doctor(string $name): string
{
    $id = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $id)->update(['full_name' => $name]);

    return $id;
}

function wp12a_a_slug(string $doctorId): string
{
    return (string) DB::table('specialities')->where('id', CalendarFixtures::primary($doctorId))->value('slug');
}

/** @param  array<string, string>  $headers  @return array<string, mixed> the props of the list */
function wp12a_a_doctors(string $url, array $headers = []): array
{
    app()->forgetScopedInstances();
    $answer = test()->get($url, $headers)->assertOk();
    $page = json_decode((string) json_encode($answer->viewData('page')), true);
    expect($page['component'])->toBe('patient/booking/doctors');

    return $page['props'];
}

/** @param  array<string, mixed>  $props  @return list<string> */
function wp12a_a_names(array $props): array
{
    return array_map(fn (array $row): string => $row['doctor']['name'], $props['doctors']['data']);
}

it('sends exactly what the contract names, soonest free time first', function (): void {
    $late = wp12a_a_doctor('Late');
    $soon = wp12a_a_doctor('Soon');
    BookingFixtures::slot($late, '2027-01-18 09:00');
    BookingFixtures::slot($soon, '2027-01-17 09:00');
    BookingFixtures::clearCheck($this->user, $this->person->id);
    [$component, $props] = PeopleFixtures::page($this->list);

    expect(BookingPagesContract::mismatchesFor($component, $props))->toBe([])
        ->and(wp12a_a_names($props))->toBe(['Soon', 'Late'])
        ->and($props['doctors']['data'][0]['timesUrl'])->toBe("{$this->list}/{$soon}")
        ->and($props['doctors']['meta'])->toBe(['limit' => 20, 'has_more' => false, 'next_cursor' => null])
        ->and($props['doctors']['links'])->toBe(['next' => null])
        ->and(array_column($props['specialities'], 'slug'))->toEqualCanonicalizing([wp12a_a_slug($late), wp12a_a_slug($soon)])
        ->and([$props['bookingOpen'], $props['checkUrl'], $props['actingFor']])->toBe([true, null, null])
        ->and($props['emergencyUrl'])->toBe("/app/people/{$this->person->id}/emergency");
});

it('sends back to the questions while no clear answer counts, and not when nobody can be asked', function (): void {
    expect(wp12a_a_doctors($this->list)['checkUrl'])->toBe("/app/people/{$this->person->id}/book");

    BookingFixtures::clearCheck($this->user, $this->person->id);
    expect(wp12a_a_doctors($this->list)['checkUrl'])->toBeNull();

    $this->clock->advance('30 minutes');
    expect(wp12a_a_doctors($this->list)['checkUrl'])->not->toBeNull();

    DB::table('rule_sets')->where(['kind' => RuleSetKind::DangerSigns->value, 'status' => 'active'])->update(['status' => 'retired']);
    expect(wp12a_a_doctors($this->list)['checkUrl'])->toBeNull();
});

it('looks for a name in Bangla and for a field, each from its header', function (): void {
    $rahima = wp12a_a_doctor('রহিমা খাতুন');
    wp12a_a_doctor('Karim 100%');
    $by = fn (array $headers): array => wp12a_a_names(wp12a_a_doctors($this->list, $headers));

    expect($by(['X-Dorodi-Search' => rawurlencode('রহিমা')]))->toBe(['রহিমা খাতুন'])
        ->and($by(['X-Dorodi-Search' => rawurlencode(' karim ')]))->toBe(['Karim 100%'])
        // What was typed is a text, not a pattern.
        ->and($by(['X-Dorodi-Search' => rawurlencode('0%')]))->toBe(['Karim 100%'])
        ->and($by(['X-Dorodi-Search' => rawurlencode('%a%')]))->toBe([])
        ->and($by(['X-Dorodi-Filter' => rawurlencode('speciality='.wp12a_a_slug($rahima))]))->toBe(['রহিমা খাতুন'])
        ->and($by(['X-Dorodi-Filter' => rawurlencode('speciality=no-such-field')]))->toBe([]);
});

it('takes a header it cannot read for none', function (array $headers): void {
    wp12a_a_doctor('Anybody');

    expect(wp12a_a_names(wp12a_a_doctors($this->list, $headers)))->toBe(['Anybody']);
})->with([
    'broken letters' => [['X-Dorodi-Search' => '%FF%FE']],
    'nothing but spaces' => [['X-Dorodi-Search' => '%20%20']],
    'a zero byte' => [['X-Dorodi-Search' => 'a%00b']],
    'a filter without a name' => [['X-Dorodi-Filter' => 'cardiology']],
    'a filter of another name' => [['X-Dorodi-Filter' => 'sex%3Dfemale']],
    'a filter that is no field' => [['X-Dorodi-Filter' => rawurlencode("speciality=' OR 1=1")]],
]);

it('never takes the word or the field from the address', function (): void {
    wp12a_a_doctor('Anybody');

    expect(wp12a_a_names(wp12a_a_doctors("{$this->list}?q=zzz&search=zzz&speciality=no-such-field")))->toBe(['Anybody']);
});

it('goes on by a cursor that nobody can read, with the headers sent again, and names nobody twice', function (): void {
    $specialityId = null;
    foreach (range(1, 23) as $number) {
        $id = wp12a_a_doctor(sprintf('Mina %02d', $number));
        $specialityId ??= CalendarFixtures::primary($id);
        DB::table('doctor_specialities')->where('doctor_id', $id)->update(['speciality_id' => $specialityId]);
    }
    wp12a_a_doctor('Somebody Else');
    $slug = (string) DB::table('specialities')->where('id', $specialityId)->value('slug');
    $headers = ['X-Dorodi-Search' => 'mina', 'X-Dorodi-Filter' => rawurlencode("speciality={$slug}")];
    $first = wp12a_a_doctors($this->list, $headers)['doctors'];
    $next = $first['links']['next'];
    $second = wp12a_a_doctors($next, $headers)['doctors'];
    $cursor = $first['meta']['next_cursor'];

    expect($first['meta']['has_more'])->toBeTrue()
        ->and(count($first['data']))->toBe(20)
        ->and(array_column(array_column($second['data'], 'doctor'), 'name'))->toBe(['Mina 21', 'Mina 22', 'Mina 23'])
        ->and($second['links']['next'])->toBeNull()
        ->and($next)->toContain(rawurlencode($cursor));
    // Not in the address, not in the cursor, not in the cursor taken apart, not in the session.
    foreach ([$next, $cursor, (string) base64_decode(strtr($cursor, '-_', '+/')), (string) json_encode(session()->all())] as $text) {
        expect(strtolower($text))->not->toContain('mina')->not->toContain($slug)->not->toContain('speciality')
            ->not->toContain($first['data'][19]['doctor']['id']);
    }
});

it('starts at the first page for a cursor that is broken or not ours', function (string $cursor): void {
    wp12a_a_doctor('Anybody');

    expect(wp12a_a_names(wp12a_a_doctors("{$this->list}?cursor={$cursor}")))->toBe(['Anybody']);
})->with(['x', '%00', 'WyJmcmVlIixudWxsLCJBIiwiMDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAwIiwibiJd']);

it('keeps those with a free time on or after the day, and takes a day it cannot read for none', function (): void {
    BookingFixtures::slot(wp12a_a_doctor('Early'), '2027-01-16 09:00');
    BookingFixtures::slot(wp12a_a_doctor('Later'), '2027-01-20 09:00');

    expect(wp12a_a_names(wp12a_a_doctors("{$this->list}?day=2027-01-18")))->toBe(['Later'])
        ->and(wp12a_a_names(wp12a_a_doctors("{$this->list}?day=2027-02-31")))->toBe(['Early', 'Later']);
});

it('shows nobody whom nobody can book', function (): void {
    $gone = wp12a_a_doctor('Gone');
    DB::table('doctors')->where('id', $gone)->update(['is_bookable' => false]);

    expect(wp12a_a_names(wp12a_a_doctors($this->list)))->toBe([]);
});

it('asks the database as often for twenty doctors as for one', function (): void {
    $count = function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($this->list)->assertOk();

        return count(DB::getQueryLog());
    };
    BookingFixtures::slot(wp12a_a_doctor('One'), '2027-01-17 09:00');
    $count();
    $one = $count();
    foreach (range(1, 19) as $number) {
        BookingFixtures::slot(wp12a_a_doctor("More {$number}"), '2027-01-17 10:00');
    }

    expect($count())->toBe($one);
});

describe('the button on the public page of a doctor', function (): void {
    beforeEach(function (): void {
        $this->doctor = CalendarFixtures::doctor();
        $this->go = fn (?string $doctor = null) => PeopleFixtures::visit('/app/book/'.($doctor ?? $this->doctor));
        $this->to = fn (Person $person): string => "/app/people/{$person->id}/book?doctor={$this->doctor}";
    });

    it('goes to the own first page when nobody was picked', function (): void {
        ($this->go)()->assertRedirect(($this->to)($this->person));
    });

    it('goes to the person who was picked last, while this login may book for them', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        PeopleFixtures::web($this->user);
        PeopleFixtures::form('post', "/app/people/{$child->id}/pick", [], '/app');

        ($this->go)()->assertRedirect(($this->to)($child));
    });

    it('goes to the own page when nothing may be booked for the picked person', function (): void {
        [, $otherPerson] = BookingFixtures::signedUp();
        $helper = BookingFixtures::caregiver($otherPerson, ['profile', 'vault_all']);
        PeopleFixtures::web($helper);
        PeopleFixtures::form('post', "/app/people/{$otherPerson->id}/pick", [], '/app');

        ($this->go)()->assertRedirect(($this->to)(Person::query()->where('user_id', $helper->id)->sole()));
    });

    it('treats an unknown doctor like every other: the first page then names none', function (): void {
        $unknown = (string) Str::uuid7();

        ($this->go)($unknown)->assertRedirect("/app/people/{$this->person->id}/book?doctor={$unknown}");
    });
});
