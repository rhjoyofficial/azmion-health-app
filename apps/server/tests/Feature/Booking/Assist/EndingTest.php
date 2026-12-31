<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Jobs\EndOldAssistSessionsJob;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Prescriptions\Events\ConsultClosed;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\PeopleFixtures;

/*
 * How a session of a health worker ends (plan-WP-24 decision 22): by either side, with the consult, by a newer one, by its hour. An end is an
 * end, and whoever has nothing to do with it does not learn that it exists.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->worker = Help::worker();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->session = Help::session($this->worker, $this->person);
    $this->state = fn (): array => array_values($this->session->refresh()->only(['status', 'closed_by']));
});

describe('the worker', function (): void {
    it('ends the own session, also with a second click', function (): void {
        AccessFixtures::signIn($this->worker, stepUp: false);
        Help::send("sessions/{$this->session->id}/end")->assertStatus(303);
        $at = $this->session->refresh()->closed_at;
        $this->clock->advance('1 minute');
        Help::send("sessions/{$this->session->id}/end")->assertStatus(303);

        expect(($this->state)())->toBe(['closed', 'worker'])->and($this->session->closed_at?->equalTo($at))->toBeTrue()
            ->and(Help::basis($this->worker, $this->person))->toBeNull()
            ->and(DB::table('audit_logs')->where('action', 'assist.ended')->where('actor_user_id', $this->worker->id)->where('acting_for_person_id', $this->person->id)->count())->toBe(1);
    });

    it('does not find the session of somebody else', function (): void {
        AccessFixtures::signIn(Help::worker(), stepUp: false);
        Help::send("sessions/{$this->session->id}/end")->assertNotFound();

        expect(($this->state)())->toBe(['open', null]);
    });
});

describe('the patient', function (): void {
    it('sees who helps and until when, and ends it', function (): void {
        PeopleFixtures::web($this->user);
        $url = "/app/people/{$this->person->id}/assist/{$this->session->id}";
        [$component, $page] = PeopleFixtures::page($url);
        expect($component)->toBe('patient/assist/show')->and($page['helper'])->toBe('Rina Helper')->and($page['isOpen'])->toBeTrue()->and($page['endUrl'])->toBe("{$url}/end");

        PeopleFixtures::form('post', "{$url}/end")->assertStatus(303);

        expect(($this->state)())->toBe(['closed', 'patient'])->and(Help::basis($this->worker, $this->person))->toBeNull()
            ->and(PeopleFixtures::page($url)[1]['isOpen'])->toBeFalse()->and(PeopleFixtures::page($url)[1]['endUrl'])->toBeNull();
    });

    it('may be a manager of the family of a child, and nobody else', function (): void {
        $group = PeopleFixtures::group($this->person);
        $child = PeopleFixtures::dependant($group, 'Tuni');
        $session = Help::session($this->worker, $child);
        [$plain, $adult] = PeopleFixtures::patient('Karim Uddin');
        PeopleFixtures::adult($group, $adult, manages: false);
        [$carer] = PeopleFixtures::patient('Salma');
        PeopleFixtures::share($child, $carer, ['bookings', 'act_for']);
        $url = "/app/people/{$child->id}/assist/{$session->id}";

        foreach ([$plain, $carer] as $other) {
            PeopleFixtures::web($other);
            PeopleFixtures::form('post', "{$url}/end")->assertNotFound();
            PeopleFixtures::visit($url)->assertNotFound();
        }
        PeopleFixtures::web($this->user);
        // The session of another person of the same family is not found under this one.
        PeopleFixtures::form('post', "/app/people/{$child->id}/assist/{$this->session->id}/end")->assertNotFound();
        PeopleFixtures::form('post', "{$url}/end")->assertStatus(303);

        expect($session->refresh()->closed_by)->toBe('patient')->and(($this->state)())->toBe(['open', null]);
    });
});

describe('the consult', function (): void {
    it('takes the session of its patient with it, and no other', function (string $link): void {
        $consult = Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $this->person->id])->id]);
        $this->session->update($link === 'consult' ? ['consult_id' => $consult->id] : ['booking_id' => $consult->booking_id]);
        [, $another] = PeopleFixtures::patient('Karim Uddin');
        $other = Help::session($this->worker, $another);

        ConsultClosed::dispatch($consult->id, CarbonImmutable::now());

        expect(($this->state)())->toBe(['closed', 'consult'])->and($other->refresh()->status)->toBe('open');
    })->with(['consult', 'booking']);

    it('leaves a session alone that has nothing to do with it', function (): void {
        $consult = Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $this->person->id])->id]);
        $this->session->update(['booking_id' => Booking::factory()->create(['person_id' => $this->person->id])->id]);

        ConsultClosed::dispatch($consult->id, CarbonImmutable::now());

        expect(($this->state)())->toBe(['open', null]);
    });
});

describe('the hour', function (): void {
    it('ends it by a job every five minutes, and not one moment early', function (): void {
        $this->clock->set($this->session->expires_at->subSecond());
        app()->call([new EndOldAssistSessionsJob, 'handle']);
        expect(($this->state)())->toBe(['open', null])->and(Help::basis($this->worker, $this->person))->toBe(PersonBasis::Assisted);

        $this->clock->set($this->session->expires_at);
        expect(Help::basis($this->worker, $this->person))->toBeNull();
        app()->call([new EndOldAssistSessionsJob, 'handle']);

        expect(($this->state)())->toBe(['expired', 'time'])
            ->and(AssistSession::query()->where('status', 'open')->count())->toBe(0);
        $event = collect(app(Schedule::class)->events())->sole(fn ($one): bool => $one->description === EndOldAssistSessionsJob::class);
        expect($event->expression)->toBe('*/5 * * * *')->and($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBeLessThanOrEqual(10);
    });

    it('also ends one whose consult closed while nobody told', function (): void {
        $consult = Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $this->person->id])->id]);
        $this->session->update(['consult_id' => $consult->id]);
        DB::table('consults')->where('id', $consult->id)->update(['closed_at' => CarbonImmutable::now(), 'status' => 'closed', 'close_kind' => 'signed']);

        app()->call([new EndOldAssistSessionsJob, 'handle']);

        expect(($this->state)())->toBe(['closed', 'consult']);
    });
});
