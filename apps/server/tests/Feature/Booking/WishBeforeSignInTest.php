<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * "Book" on the public page of a doctor, pressed by a guest (WALK-W12A, finding 3): the sign-in, or the sign-up with all its steps,
 * ends at that doctor and not on the home page. The server remembers one id, for one route, once, for thirty minutes. It never keeps
 * an address, so nobody can send a person anywhere with it.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->wish = "/app/book/{$this->doctor}";
    $this->press = fn () => $this->get($this->wish)->assertRedirect('/app/sign-in');
});

it('leads to the doctor after the sign-in, and from there to the area, the terms and the danger questions first', function (): void {
    ($this->press)();

    FlowsFixtures::webSignIn($this->user, 'app')->assertStatus(303)->assertRedirect($this->wish);
    PeopleFixtures::visit($this->wish)->assertRedirect("/app/people/{$this->person->id}/book?doctor={$this->doctor}");
});

it('leads to the doctor after the sign-up with all its steps', function (): void {
    ($this->press)();
    $phone = FlowsFixtures::phone();
    $this->post('/app/sign-in/code', ['phone' => $phone]);
    $this->post('/app/sign-in/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/app/sign-up/consent');
    $this->post('/app/sign-up/consent', ['ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn'])
        ->assertRedirect('/app/sign-up/details');
    $body = collect(AccountsFlowsFixtures::registerBody('x', ['birth_date' => '12/04/1990']))->except(['ticket', 'ticks', 'versions', 'shownLocale'])->all();

    $this->post('/app/sign-up/details', $body)->assertRedirect($this->wish);
    $own = Person::query()->where('user_id', auth()->id())->value('id');
    PeopleFixtures::visit($this->wish)->assertRedirect("/app/people/{$own}/book?doctor={$this->doctor}");
});

it('waits behind a consent that has to be given first', function (): void {
    ($this->press)();
    $version = AccountsFlowsFixtures::publishNewVersion();
    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect('/app/sign-in/gates/consent');

    $this->post('/app/sign-in/gates/consent', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'])
        ->assertRedirect($this->wish);
});

it('survives a number that was typed wrong first', function (): void {
    ($this->press)();
    $this->post('/app/sign-in/code', ['phone' => FlowsFixtures::phone()]);
    $this->post('/app/sign-in/change-number')->assertRedirect('/app/sign-in');

    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect($this->wish);
});

it('is remembered when the session ran out on the way', function (): void {
    PeopleFixtures::web($this->user);
    $this->clock->advance('3 hours');
    PeopleFixtures::visit($this->wish)->assertRedirect('/app/sign-in');
    app('auth')->forgetGuards();

    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect($this->wish);
});

it('holds for one sign-in, and is gone with the sign-out', function (): void {
    ($this->press)();
    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect($this->wish);
    $this->post('/sign-out')->assertRedirect('/app/sign-in');
    app('auth')->forgetGuards();

    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect('/app');
});

it('holds for thirty minutes', function (int $minutes, bool $isKept): void {
    ($this->press)();
    $this->clock->advance("{$minutes} minutes");

    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect($isKept ? $this->wish : '/app');
})->with([[29, true], [30, false]]);

it('is the newest wish: another page asked for afterwards takes it away', function (): void {
    ($this->press)();
    $this->get('/app/bookings')->assertRedirect('/app/sign-in');

    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect('/app');
});

it('remembers no other address, whoever names it', function (string $address): void {
    $this->get($address);

    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect('/app');
})->with([
    'the bookings' => ['/app/bookings'],
    'what is no id' => ['/app/book/https:%2F%2Fevil.example'],
    'an address in the question' => ['/app/sign-in?intended=https://evil.example&next=/app/book/1&redirect=//evil.example'],
    'a page of somebody' => ['/app/people/'.'0197f3a0-0000-7000-8000-000000000001/book'],
]);

it('keeps nothing of what stands behind the id', function (): void {
    $this->get($this->wish.'?to=https://evil.example&doctor='.Str::uuid7())->assertRedirect('/app/sign-in');

    FlowsFixtures::webSignIn($this->user, 'app')->assertRedirect($this->wish);
});

it('leads nobody of the staff there', function (): void {
    ($this->press)();
    $staff = FlowsFixtures::login(['OPS']);

    expect(FlowsFixtures::webSignIn($staff, Surface::Admin->prefix())->headers->get('Location'))->not->toContain('/app/book');
});
