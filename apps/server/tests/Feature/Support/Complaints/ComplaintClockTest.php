<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Modules\Support\Jobs\ComplaintClockJob;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\LateComplaintsCheck;
use Illuminate\Support\Facades\DB;
use Tests\Support\ComplaintFixtures;
use Tests\Support\SupportFixtures;

/*
 * The dates of a complaint (plan-WP-15 decision 27): a word before, a word after, once each and never to a party; and the quiet end.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
    $this->admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
});

function wp15bClock(): void
{
    app()->forgetScopedInstances();
    app()->call([new ComplaintClockJob, 'handle']);
    ComplaintFixtures::settle();
}

it('tells whoever handles it one day before, and the admins when the day is over', function (): void {
    ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient));
    wp15bClock();
    expect(ComplaintFixtures::told(ComplaintNews::SOON))->toBe([]);

    $this->clock->set('2027-01-21 18:30:00');
    wp15bClock();
    wp15bClock();
    expect(ComplaintFixtures::told(ComplaintNews::SOON))->toBe([$this->office->id])->and(ComplaintFixtures::told(ComplaintNews::LATE))->toBe([]);

    $this->clock->set('2027-01-22 18:30:00');
    wp15bClock();
    wp15bClock();
    expect(ComplaintFixtures::told(ComplaintNews::LATE))->toBe([$this->admin->id])->and(ComplaintFixtures::told(ComplaintNews::SOON))->toHaveCount(1);
});

it('is red when the only admin is the one it is about', function (): void {
    ComplaintFixtures::filed($this->patient, 'staff_conduct');
    $this->clock->set('2027-01-23 06:00:00');
    app(LateComplaintsCheck::class)->run();
    // The only admin has the number of whoever filed it, so it is their own case.
    DB::table('users')->where('id', $this->admin->id)->update(['phone_hash' => DB::table('users')->where('id', $this->patient->id)->value('phone_hash')]);
    wp15bClock();
    expect(ComplaintFixtures::told(ComplaintNews::LATE))->toBe([])
        ->and(fn () => app(LateComplaintsCheck::class)->run())->toThrow(RuntimeException::class, '1 late complaints');
});

it('ends what we have answered after the days for "not solved", and nothing without an answer', function (): void {
    $answered = ComplaintFixtures::answered($this->office, ComplaintFixtures::filed($this->patient));
    $open = ComplaintFixtures::filed($this->patient);
    $this->clock->advance('13 days');
    wp15bClock();
    expect($answered->refresh()->status)->toBe('resolved');
    $this->clock->advance('1 day');
    wp15bClock();

    expect($answered->refresh()->status)->toBe('closed')->and($open->refresh()->status)->toBe('open')
        ->and($answered->events()->orderByDesc('seq')->value('by_user_id'))->toBe(SystemActor::ID)
        ->and(SupportFixtures::page($this->patient, "/app/complaints/{$answered->id}")['complaint']['lines'][2]['step'])->toBe('ended');
});
