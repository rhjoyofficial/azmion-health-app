<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Actions\Queue\FinishPatient;
use App\Modules\Booking\BookingServiceProvider;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\PayFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* "Practice: end" (plan-WP-12 decision 39): until the call exists, a consult can be ended on a machine of ours, and nowhere else. */

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor();
    $this->shift = Q::shift($this->doctor);
    $this->login = Q::login($this->doctor);
    $this->booking = Q::inLine();
    Q::tick();
    Q::taken($this->booking, $this->doctor);
    $this->entry = Q::entry($this->booking);
    $this->clock->advance('8 minutes');
});

/** The patient has said yes to the consult, as everybody has who paid through the page. */
function wp12b_g_agreed(object $test): void
{
    $recordId = ConsentRecord::factory()->create(['person_id' => $test->booking->person_id])->id;
    DB::table('consults')->where('booking_id', $test->booking->id)->update(['consent_record_id' => $recordId]);
}

it('ends the consult, frees the doctor and owes nothing', function (): void {
    wp12b_g_agreed($this);
    Duty::press($this->login, "/console/duty/patients/{$this->entry->id}/finish")->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect(Duty::DESK);

    expect(Q::state($this->booking))->toBe(['completed', 'done', null, 'ended'])->and(Q::seat($this->shift, $this->doctor))->toBe('available')
        ->and(Q::entry($this->booking)->ended_at)->toEqual(now()->toImmutable())
        ->and(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->orderBy('changed_at')->orderBy('id')->pluck('to_status')->slice(-2)->values()->all())->toBe(['in_call', 'completed']);
});

it('leaves the consult as it is when nobody agreed to it', function (): void {
    app(FinishPatient::class)->handle($this->login, $this->entry->id);
    expect(Q::state($this->booking))->toBe(['completed', 'done', null, 'waiting']);
});

it('says nothing on a second press, and refuses what the doctor does not have', function (): void {
    app(FinishPatient::class)->handle($this->login, $this->entry->id);
    app(FinishPatient::class)->handle($this->login, $this->entry->id);
    expect(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'completed')->count())->toBe(1);

    $next = Q::inLine();
    Q::tick();
    expect(fn () => app(FinishPatient::class)->handle($this->login, Q::entry($next)->id))->toThrow(BookingProblem::class, 'not_waiting_any_more');
});

it('is a 404 for a doctor of another shift, and with sample mode off', function (): void {
    expect(fn () => app(FinishPatient::class)->handle(Q::login(RosterFixtures::doctor()), $this->entry->id))->toThrow(NotFoundHttpException::class);
    PayFixtures::sampleModeOff();
    app()->forgetScopedInstances();
    expect(fn () => app(FinishPatient::class)->handle($this->login, $this->entry->id))->toThrow(NotFoundHttpException::class)
        ->and(Duty::page($this->login, Duty::DESK, 'DutyDeskPage')['patient'])->finishUrl->toBeNull()->entryId->toBe($this->entry->id);
});

it('has the address only on a computer of ours', function (string $environment, bool $isThere): void {
    app()->detectEnvironment(static fn (): string => $environment);
    Route::setRoutes(new RouteCollection);
    (new BookingServiceProvider(app()))->boot();
    $names = array_map(static fn ($route): ?string => $route->getName(), iterator_to_array(Route::getRoutes()->getIterator()));

    expect(in_array('console.duty.finish', $names, true))->toBe($isThere)->and($names)->toContain('console.duty.index');
    if (! $isThere) {
        expect(fn () => app(FinishPatient::class)->handle($this->login, $this->entry->id))->toThrow(NotFoundHttpException::class);
    }
})->with([['testing', true], ['local', true], ['staging', false], ['production', false]]);
