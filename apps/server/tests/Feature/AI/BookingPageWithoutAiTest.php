<?php

declare(strict_types=1);

use App\Core\Settings\Models\SettingDefinition;
use App\Models\User;
use App\Modules\AI\Models\AiJob;
use App\Modules\Booking\Contracts\VisitBrief;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/* The doctor's page of a booking is whole without the AI, whatever is wrong with it. The form and the recording are what a doctor needs. */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->ai = VisitAiFixtures::service();
    [$this->user, $person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT']);
    $this->booking = VisitAiFixtures::visit($this->user, $person->id, $this->doctor->id);
    $this->clock->advance('135 minutes');
    $this->open = function (): array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);

        return OfficeFixtures::props("/console/bookings/{$this->booking->id}");
    };
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('opens with the form while the AI service gives no answer, and does not ask it itself', function (): void {
    Queue::fake();
    $this->ai->silent = ['GET', 'POST', 'PUT', 'DELETE'];
    VisitAiFixtures::writes($this->booking);
    $page = ($this->open)();

    expect($page['answers'])->toHaveCount(2)->and($page['ai']['state'])->toBe('making')->and($this->ai->calls)->toBe([]);
});

it('opens with the form when nobody has set up an AI: "unavailable", and nothing is asked', function (): void {
    DB::table('ai_vendors')->delete();
    VisitAiFixtures::speaks($this->booking);
    VisitAiFixtures::writes($this->booking);
    $page = ($this->open)();

    expect($page['answers'])->toHaveCount(2)->and($page['ai'])->toMatchArray(['state' => 'unavailable', 'lines' => [], 'voice' => []])
        ->and(AiJob::query()->count())->toBe(0);
});

it('opens with the form and without the part of the AI when that part breaks', function (Closure $breaks): void {
    VisitAiFixtures::writes($this->booking);
    $breaks();
    $page = ($this->open)();

    expect($page['answers'])->toHaveCount(2)->and($page['ai'])->toBeNull();
})->with([
    'while it reads' => [fn () => app()->instance(VisitBrief::class, new class implements VisitBrief
    {
        public function forDoctor(User $doctor, string $bookingId): ?array
        {
            throw new RuntimeException('broken');
        }
    })],
    'before it begins' => [fn () => app()->bind(VisitBrief::class, fn () => throw new RuntimeException('cannot be made'))],
    'a setting of it is gone' => [fn () => SettingDefinition::query()->where('key', 'ai.confidence_bands')->delete()],
]);

it('still says 404 for a booking that is not theirs when the AI is broken', function (): void {
    app()->bind(VisitBrief::class, fn () => throw new RuntimeException('cannot be made'));
    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);

    expect(OfficeFixtures::visit('/console/bookings/'.Str::uuid7())->status())->toBe(404);
});
