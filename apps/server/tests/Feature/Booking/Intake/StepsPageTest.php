<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Booking\Http\Support\IntakeParts;
use App\Modules\Booking\Http\Support\StepsPage;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The page after a time was picked (plan-WP-12 decisions 6, 16, 24, 27): its props as types/booking-pages.d.ts has them, who gets the
 * form and the recording, and the words of a booking that ran out. Group B renders it.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->refresh();
});

/** @return array<string, mixed> */
function wp12a_c_steps(User $viewer, Booking $booking): array
{
    PeopleFixtures::web($viewer);
    app()->forgetScopedInstances();

    return app(StepsPage::class)->props($viewer, $booking->refresh());
}

/** @return array<string, mixed>|null */
function wp12a_c_form(User $viewer, Booking $booking): ?array
{
    PeopleFixtures::web($viewer);
    app()->forgetScopedInstances();

    return app(IntakeParts::class)->form($viewer, $booking->refresh());
}

it('sends the page as its type says, before and after something was written', function (): void {
    $props = wp12a_c_steps($this->user, $this->booking);
    expect(BookingPagesContract::mismatchesFor('patient/booking/steps', $props))->toBe([])
        ->and([$props['barName'], $props['formClosed'], $props['intake']['answers'], $props['intake']['version'], $props['voice']['note'], $props['voice']['removeUrl']])
        ->toBe([null, null, [], null, null, null])
        ->and($props['payBy'])->toBe($this->clock->now()->addMinutes(10)->toIso8601ZuluString())
        ->and($props['intake']['saveUrl'])->toBe(IntakeFixtures::url($this->booking))
        ->and($props['timesUrl'])->toBe("/app/people/{$this->person->id}/book/doctors/{$this->doctor}");

    IntakeFixtures::save($this->user, $this->booking);
    VoiceNote::factory()->create(['booking_id' => $this->booking->id, 'duration_s' => 42]);
    $props = wp12a_c_steps($this->user, $this->booking);
    expect(BookingPagesContract::mismatchesFor('patient/booking/steps', $props))->toBe([])
        ->and($props['intake']['answers'])->toBe([['question' => 'problem', 'answer' => IntakeFixtures::PROBLEM]])
        ->and($props['intake']['version'])->toBe(ETag::forModel(IntakeForm::query()->sole()))
        ->and($props['voice']['note']['seconds'])->toBe(42)
        ->and($props['voice']['note']['url'])->toContain('signature=');
});

it('is not for somebody who only reads', function (): void {
    $reader = IntakeFixtures::reader($this->person);

    expect(fn () => wp12a_c_steps($reader, $this->booking))->toThrow(NotFoundHttpException::class)
        ->and(app(IntakeParts::class)->form($reader, $this->booking))->toBeNull()
        ->and(app(IntakeParts::class)->voice($reader, $this->booking))->toBeNull();
});

it('gives a caregiver the form and says whose it is, and tells the person that it was read', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    wp12a_c_steps($caregiver, $this->booking);
    expect(DB::table('access_logs')->where('subject_id', $this->booking->id)->count())->toBe(0);

    IntakeFixtures::save($this->user, $this->booking);
    $props = wp12a_c_steps($caregiver, $this->booking);
    wp12a_c_steps($this->user, $this->booking);

    $read = DB::table('access_logs')->where('subject_id', $this->booking->id)->get();
    expect($props['barName'])->toBe('Rahima Begum')->and($props['intake']['answers'])->toHaveCount(1)
        ->and(BookingPagesContract::mismatchesFor('patient/booking/steps', $props))->toBe([])
        ->and($read)->toHaveCount(1)->and($read[0]->user_id)->toBe($caregiver->id)->and($read[0]->basis)->toBe('acting_for');
});

it('closes form and recording to a caregiver with an older agreement, and says why', function (): void {
    IntakeFixtures::save($this->user, $this->booking);
    $props = wp12a_c_steps($old = BookingFixtures::caregiver($this->person, ['bookings'], 1), $this->booking);

    expect([$props['intake'], $props['voice'], $props['formClosed']])->toBe([null, null, __('booking_errors.form_not_agreed')])
        ->and(json_encode($props, JSON_UNESCAPED_UNICODE))->not->toContain('জ্বর')
        ->and(BookingPagesContract::mismatchesFor('patient/booking/steps', $props))->toBe([]);
    IntakeFixtures::save($old, $this->booking, ['problem' => 'something else'], ETag::forModel(IntakeForm::query()->sole()))
        ->assertSessionHasErrors(['form' => __('booking_errors.form_not_agreed')]);
    expect(IntakeFixtures::stored($this->booking))->toBe(['problem' => IntakeFixtures::PROBLEM]);
});

it('shows a form to read after the start, and none for a booking that ended without one', function (): void {
    IntakeFixtures::save($this->user, $this->booking);
    IntakeFixtures::put($this->booking, 'confirmed');
    $this->clock->set($this->booking->scheduled_start);
    $form = wp12a_c_form($this->user, $this->booking);
    expect($form['saveUrl'])->toBeNull()->and($form['answers'])->toHaveCount(1);

    IntakeForm::query()->delete();
    expect(wp12a_c_form($this->user, $this->booking))->toBeNull()
        ->and(app(IntakeParts::class)->voice($this->user, $this->booking))->toBeNull();
});

describe('the words of a booking that ran out', function (): void {
    beforeEach(function (): void {
        IntakeFixtures::save($this->user, $this->booking, ['since' => 'days']);
        IntakeFixtures::put($this->booking, 'expired');
        $this->next = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'))->refresh();
    });

    it('are offered to the login that wrote them, and nothing is saved by that', function (): void {
        $form = wp12a_c_form($this->user, $this->next);

        expect($form['earlier'])->toBe([
            'answers' => [['question' => 'problem', 'answer' => IntakeFixtures::PROBLEM], ['question' => 'since', 'answer' => 'days']],
            'writtenAt' => $this->clock->now()->toIso8601ZuluString(),
        ])->and($form['answers'])->toBe([])->and($form['version'])->toBeNull()
            ->and(BookingPagesContract::typeMismatches('IntakeStep', $form))->toBe([])
            ->and(IntakeFixtures::stored($this->next))->toBeNull();
    });

    it('are not offered once the new form was saved', function (): void {
        IntakeFixtures::save($this->user, $this->next, ['problem' => 'new words']);
        expect(wp12a_c_form($this->user, $this->next)['earlier'])->toBeNull();
    });

    it('are not offered to another login, not even one that reads the same bookings', function (): void {
        expect(wp12a_c_form(BookingFixtures::caregiver($this->person, ['bookings']), $this->next)['earlier'])->toBeNull();
    });

    it('are not offered for another person', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        app()->forgetScopedInstances();
        $other = BookingFixtures::held($this->user, $child->id, BookingFixtures::slot($this->doctor, '2027-01-20 09:00'))->refresh();

        expect(wp12a_c_form($this->user, $other)['earlier'])->toBeNull();
    });

    it('come only from a booking that ran out unpaid', function (string $status): void {
        IntakeFixtures::put($this->booking, $status);
        expect(wp12a_c_form($this->user, $this->next)['earlier'])->toBeNull();
    })->with(['cancelled', 'completed']);

    it('are not offered to a caregiver from whom that booking was hidden since', function (): void {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        IntakeFixtures::save($caregiver, $this->booking, ['problem' => 'by the caregiver'], ETag::forModel(IntakeForm::query()->sole()))->assertSessionHasNoErrors();
        expect(wp12a_c_form($caregiver, $this->next)['earlier'])->not->toBeNull();

        IntakeFixtures::hide($this->booking, $caregiver);
        expect(wp12a_c_form($caregiver, $this->next)['earlier'])->toBeNull();
    });
});

describe('the recording of a booking that ran out', function (): void {
    beforeEach(function (): void {
        $this->say = function (User $by, Booking $booking): void {
            $note = VoiceNote::factory()->create(['booking_id' => $booking->id]);
            DB::table('files')->where('id', $note->file_id)->update(['uploaded_by' => $by->id]);
        };
        $this->gone = function (User $viewer, Booking $booking): bool {
            PeopleFixtures::web($viewer);
            app()->forgetScopedInstances();

            return app(IntakeParts::class)->voice($viewer, $booking->refresh())['earlierGone'];
        };
        ($this->say)($this->user, $this->booking);
        IntakeFixtures::put($this->booking, 'expired');
        $this->next = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'))->refresh();
    });

    it('is not taken over, and the login that sent it is told, also when it wrote nothing', function (): void {
        $voice = wp12a_c_steps($this->user, $this->next)['voice'];

        expect([$voice['note'], $voice['earlierGone']])->toBe([null, true])
            ->and(VoiceNote::query()->where('booking_id', $this->next->id)->exists())->toBeFalse()
            ->and(wp12a_c_form($this->user, $this->next)['earlier'])->toBeNull();
    });

    it('is not mentioned once the new booking has one', function (): void {
        ($this->say)($this->user, $this->next);
        expect(($this->gone)($this->user, $this->next))->toBeFalse();
    });

    it('is not mentioned to another login, nor in a booking of another person', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        app()->forgetScopedInstances();
        $other = BookingFixtures::held($this->user, $child->id, BookingFixtures::slot($this->doctor, '2027-01-20 09:00'))->refresh();

        expect(($this->gone)(BookingFixtures::caregiver($this->person, ['bookings']), $this->next))->toBeFalse()
            ->and(($this->gone)($this->user, $other))->toBeFalse();
    });

    it('is mentioned only after a booking that ran out unpaid', function (string $status): void {
        IntakeFixtures::put($this->booking, $status);
        expect(($this->gone)($this->user, $this->next))->toBeFalse();
    })->with(['cancelled', 'completed']);
});
