<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Booking\DataRights\BookingSection;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-24 decision 22: that a health worker helped a patient is a record of our own work. It stands in no patient's way out: a deletion
 * keeps the row, says so, and leaves the person of it without a name.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
});

it('stops no deletion, whether or not somebody helped', function (bool $wasHelped): void {
    $admin = AccessFixtures::actor(['ADM'], stepUp: true);
    if ($wasHelped) {
        Help::session(Help::worker(), $this->person);
    }
    $stop = DB::transaction(fn () => app(DeletionChecks::class)->atAccept(DeletionFixtures::asked($this->person, $this->user), $admin));

    expect($stop?->blockers ?? [])->not->toContain('unhandled_assist_sessions');
})->with(['helped' => true, 'never helped' => false]);

it('is kept at a deletion, and the outcome says so', function (): void {
    DeletionFixtures::everythingIsBuilt();
    $session = Help::session(Help::worker(), $this->person);
    expect(app(BookingSection::class)->tables())->toContain('assist_sessions');

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect(ErasureFixtures::outcome($request)['assist_sessions'])->toBe(['1 kept (a record of our own work, retention.operations.years, plan-WP-24 decision 22)'])
        ->and(AssistSession::query()->sole()->id)->toBe($session->id)->and(Booking::query()->count())->toBe(0);
});
