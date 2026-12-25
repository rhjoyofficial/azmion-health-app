<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Booking\Models\IntakeForm;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * PUT P/bookings/{booking}/intake (plan-WP-12 decision 27): what is wrong, since when, which medicines. Health words: encrypted,
 * for the patient's side only, and never in an error, a log or the session. Words somebody typed are never lost in silence.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'))->refresh();
});

it('keeps what was written, encrypted, and goes back to the page of the booking', function (): void {
    IntakeFixtures::save($this->user, $this->booking, ['since' => 'days', 'medicines' => 'না'])
        ->assertStatus(303)->assertRedirect(IntakeFixtures::page($this->booking))->assertSessionHasNoErrors();

    $form = IntakeForm::query()->sole();
    expect($form->answers_enc)->toBe(['problem' => IntakeFixtures::PROBLEM, 'since' => 'days', 'medicines' => 'না'])
        ->and($form->submitted_by)->toBe($this->user->id)
        ->and((string) $form->getRawOriginal('answers_enc'))->not->toContain('জ্বর')->not->toContain('days');
});

it('writes in the audit log that it was saved and nothing of what was written', function (): void {
    IntakeFixtures::save($this->user, $this->booking, ['since' => 'days']);
    IntakeFixtures::save($this->user, $this->booking, ['medicines' => 'Napa'], ETag::forModel(IntakeForm::query()->sole()));

    $rows = DB::table('audit_logs')->where('action', 'like', 'intake%')->orderBy('occurred_at')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('subject_id')->unique()->all())->toBe([IntakeForm::query()->sole()->id]);
    foreach (['জ্বর', 'days', 'Napa', 'problem', 'medicines', 'answers'] as $word) {
        expect(json_encode($rows, JSON_UNESCAPED_UNICODE))->not->toContain($word);
    }
});

it('is saved as a whole: an answer that is taken away is gone', function (): void {
    IntakeFixtures::save($this->user, $this->booking, ['medicines' => 'Napa', 'question' => 'Can I work?']);
    IntakeFixtures::save($this->user, $this->booking, ['medicines' => '   '], ETag::forModel(IntakeForm::query()->sole()))->assertSessionHasNoErrors();

    expect(IntakeFixtures::stored($this->booking))->toBe(['problem' => IntakeFixtures::PROBLEM]);
});

it('writes one spelling of a letter and keeps the lines of a text', function (): void {
    IntakeFixtures::save($this->user, $this->booking, ['problem' => "  ব্যথা \u{09DC}\r\nজ্বর\u{0007}  "]);

    // The letter RRA in one piece becomes the two that every other keyboard writes.
    expect(IntakeFixtures::stored($this->booking)['problem'])->toBe("ব্যথা \u{09A1}\u{09BC}\nজ্বর");
});

it('refuses an answer the question does not take, beside its question, and never says what was typed', function (array $answers, string $field): void {
    $answer = IntakeFixtures::save($this->user, $this->booking, $answers)->assertStatus(303)->assertSessionHasErrors([$field]);

    expect(IntakeFixtures::stored($this->booking))->toBeNull()
        ->and(session()->getOldInput())->not->toHaveKey('answers')
        ->and(session('errors')->getBag('default')->keys())->toBe([$field])
        ->and(json_encode(session()->all(), JSON_UNESCAPED_UNICODE).$answer->getContent())->not->toContain('মাথাব্যথা')->not->toContain('SECRET');
})->with([
    'nothing about the problem' => [['problem' => ''], 'answers.problem'],
    'two letters about the problem' => [['problem' => 'কফ'], 'answers.problem'],
    'more than 2,000 letters' => [['problem' => str_repeat('ব', 2001)], 'answers.problem'],
    'more than 2,000 letters where nothing must be said' => [['medicines' => str_repeat('ব', 2001)], 'answers.medicines'],
    'a choice that is not there' => [['since' => 'SECRET মাথাব্যথা'], 'answers.since'],
    'a question that is not there' => [['SECRET' => 'মাথাব্যথা'], 'answers'],
    'a list where a text belongs' => [['medicines' => ['SECRET']], 'answers.medicines'],
]);

it('takes 2,000 letters, counted as letters and not as bytes', function (): void {
    IntakeFixtures::save($this->user, $this->booking, ['problem' => str_repeat('ব', 2000)])->assertSessionHasNoErrors();

    expect(mb_strlen(IntakeFixtures::stored($this->booking)['problem']))->toBe(2000);
});

it('refuses more answers than a form has', function (): void {
    $many = array_fill_keys(array_map(fn (int $n): string => "q{$n}", range(1, 60)), 'x');

    IntakeFixtures::save($this->user, $this->booking, $many)->assertSessionHasErrors(['answers']);
    expect(IntakeFixtures::stored($this->booking))->toBeNull();
});

describe('two tabs', function (): void {
    it('tells the second one, keeps what the first one saved and does not visit the page again', function (bool $bothNew): void {
        if (! $bothNew) {
            IntakeFixtures::save($this->user, $this->booking, ['problem' => 'the very first']);
        }
        $seen = $bothNew ? null : ETag::forModel(IntakeForm::query()->sole());

        IntakeFixtures::save($this->user, $this->booking, ['problem' => 'the first tab'], $seen)->assertSessionHasNoErrors();
        $answer = IntakeFixtures::save($this->user, $this->booking, ['problem' => 'the second tab'], $seen);

        // A 303 keeps the page, and with it the words of the second tab; the visit after a plain 409 would lose them.
        $answer->assertStatus(303)->assertHeaderMissing('X-Inertia-Redirect')->assertSessionHasErrors(['form']);
        expect(IntakeFixtures::stored($this->booking))->toBe(['problem' => 'the first tab']);
    })->with(['a new form' => [true], 'a form that stood there' => [false]]);

    it('says nothing when the same words come twice: a double press, or an answer that never arrived', function (): void {
        IntakeFixtures::save($this->user, $this->booking);
        $version = ETag::forModel(IntakeForm::query()->sole());
        IntakeFixtures::save($this->user, $this->booking)->assertStatus(303)->assertSessionHasNoErrors();

        expect(ETag::forModel(IntakeForm::query()->sole()))->toBe($version)
            ->and(DB::table('audit_logs')->where('action', 'like', 'intake%')->count())->toBe(1);
    });

    it('does not take a version of a form that is not there', function (): void {
        IntakeFixtures::save($this->user, $this->booking, [], 'W/"'.str_repeat('a', 32).'"')->assertSessionHasErrors(['form']);
        expect(IntakeFixtures::stored($this->booking))->toBeNull();
    });
});

describe('until when', function (): void {
    it('can be written until the start of the consult', function (string $status): void {
        IntakeFixtures::put($this->booking, $status);
        IntakeFixtures::save($this->user, $this->booking)->assertSessionHasNoErrors();
        expect(IntakeFixtures::stored($this->booking))->not->toBeNull();
        // expired: the held time ran out while somebody typed. The words are kept, and the booking may still be paid late.
    })->with(['pending_payment', 'expired', 'confirmed']);

    it('is closed when the consult begins, to the second', function (): void {
        $this->clock->set($this->booking->scheduled_start->subSecond());
        IntakeFixtures::save($this->user, $this->booking)->assertSessionHasNoErrors();

        $this->clock->set($this->booking->scheduled_start);
        IntakeFixtures::save($this->user, $this->booking, ['problem' => 'too late'], ETag::forModel(IntakeForm::query()->sole()))->assertSessionHasErrors(['form']);
        expect(IntakeFixtures::stored($this->booking))->toBe(['problem' => IntakeFixtures::PROBLEM]);
    });

    it('is closed for a booking that is over', function (string $status): void {
        IntakeFixtures::put($this->booking, $status);
        IntakeFixtures::save($this->user, $this->booking)->assertSessionHasErrors(['form' => __('booking_errors.intake_closed')]);
        expect(IntakeFixtures::stored($this->booking))->toBeNull();
    })->with(['cancelled', 'no_show_patient']);
});

describe('who', function (): void {
    it('lets a caregiver who may book write it, in their own name', function (): void {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        IntakeFixtures::save($caregiver, $this->booking)->assertSessionHasNoErrors();

        expect(IntakeForm::query()->sole()->submitted_by)->toBe($caregiver->id);
    });

    it('answers everybody else, and a hidden booking, exactly as an id that does not exist', function (Closure $who): void {
        $viewer = $who($this->person, $this->booking);
        IntakeFixtures::put($this->booking, 'confirmed');
        $ask = function (string $id) use ($viewer): array {
            PeopleFixtures::web($viewer);

            return IntakeFixtures::asSent(PeopleFixtures::form('put', "/app/people/{$this->person->id}/bookings/{$id}/intake", IntakeFixtures::sent()), $id);
        };

        $asked = $ask($this->booking->id);
        expect($asked[0])->toBe(404)->and($asked)->toBe($ask((string) Str::uuid7()))
            ->and(IntakeFixtures::stored($this->booking))->toBeNull();
    })->with([
        'a stranger' => [fn () => PeopleFixtures::patient('Karim Uddin')[0]],
        'a caregiver without the right to book' => [fn ($person): User => BookingFixtures::caregiver($person, ['act_for'])],
        'somebody who only reads' => [fn ($person): User => IntakeFixtures::reader($person)],
        'a caregiver it is hidden from' => [function ($person, $booking): User {
            $caregiver = BookingFixtures::caregiver($person, ['bookings']);
            IntakeFixtures::hide($booking, $caregiver);

            return $caregiver;
        }],
    ]);
});
