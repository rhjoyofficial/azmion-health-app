<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Booking\Actions\Referrals\AnswerReferral;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\ReferralFixtures as R;

uses(RefreshDatabase::class);

/*
 * A doctor proposes, the patient decides (plan-WP-12 decision 43): the yes is a row of evidence of the text `referral_share`, the no
 * closes it, and both can be given once. Only the person and a manager of the family answer: a caregiver does not even see it.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->consult = R::over($this->user, $this->person, CalendarFixtures::doctor());
    $this->other = CalendarFixtures::doctor();
    $this->referral = R::waits($this->consult, $this->other);
    $this->yes = fn (?User $giver = null, int $version = 1, string $locale = 'en'): Referral => app(AnswerReferral::class)->yes($giver ?? $this->user, $this->person->id, $this->referral->id, $version, $locale);
    $this->no = fn (?User $giver = null): Referral => app(AnswerReferral::class)->no($giver ?? $this->user, $this->person->id, $this->referral->id);
});

it('writes the yes as a consent to exactly this referral', function (): void {
    ($this->yes)();

    expect(R::state($this->referral))->toBe(['patient_consented', true, true, null]);
    $row = DB::table('consent_records')->where('context', 'referral')->sole();
    $text = DB::table('consent_documents')->where('id', $row->consent_document_id)->first(['key', 'locale', 'purposes']);
    expect($row->id)->toBe($this->referral->refresh()->consent_record_id)
        ->and([$row->person_id, $row->given_by_user_id, $row->action, $row->method, $row->target_type, $row->target_id])
        ->toBe([$this->person->id, $this->user->id, 'given', 'in_app_tick', 'referral', $this->referral->id])
        ->and([$text->key, $text->locale, $text->purposes])->toBe(['referral_share', 'en', '{sharing}']);
});

it('takes a second yes as the first one, and no other text than the one that was read', function (): void {
    expect(fn () => ($this->yes)(version: 2))->toThrow(AccountsProblem::class, 'consent_text_changed')->and(R::consents())->toBe([]);

    ($this->yes)();
    ($this->yes)();
    expect(R::consents())->toBe(['given']);
});

it('closes it with a no, and takes a yes back as long as no time is booked', function (): void {
    ($this->yes)();
    ($this->no)();

    expect(R::state($this->referral)[0])->toBe('declined')->and(R::consents())->toBe(['given', 'withdrawn'])
        ->and(fn () => ($this->yes)())->toThrow(BookingProblem::class, 'referral_closed')
        ->and(($this->no)()->status)->toBe('declined')
        ->and(R::consents())->toBe(['given', 'withdrawn']);
});

it('needs no consent for a no', function (): void {
    ($this->no)();

    expect(R::state($this->referral))->toBe(['declined', false, true, null])->and(R::consents())->toBe([]);
});

it('takes no answer after its last day, also before the nightly look has closed it', function (): void {
    $this->clock->advance('30 days');

    expect(fn () => ($this->yes)())->toThrow(BookingProblem::class, 'referral_closed')
        ->and(fn () => ($this->no)())->toThrow(BookingProblem::class, 'referral_closed')
        ->and(R::state($this->referral)[0])->toBe('proposed');
});

it('lets the parent answer for the child, and nobody else for anybody', function (): void {
    $child = BookingFixtures::child($this->person);
    PeopleFixtures::sync($this->person);
    $theirs = R::waits(R::over($this->user, $child, CalendarFixtures::doctor()), $this->other);
    R::yes($this->user, $child->id, $theirs);
    expect(R::state($theirs)[0])->toBe('patient_consented');

    // Another adult of the same family, who was shown the bookings and manages nobody.
    [$reader, $adult] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult(FamilyGroup::query()->where('holder_user_id', $this->user->id)->sole(), $adult, manages: false);
    PeopleFixtures::share($this->person, $reader, ['bookings']);

    foreach ([
        'a stranger' => BookingFixtures::signedUp()[0],
        'a caregiver with every scope of a consult' => BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']),
        'a relative who was shown the bookings' => $reader,
    ] as $login) {
        app()->forgetScopedInstances();
        expect(fn () => ($this->yes)($login))->toThrow(NotFoundHttpException::class)
            ->and(fn () => ($this->no)($login))->toThrow(NotFoundHttpException::class);
    }
    // The referral of the child under the own person is not there either.
    app()->forgetScopedInstances();
    expect(fn () => app(AnswerReferral::class)->yes($this->user, $this->person->id, $theirs->id, 1, 'en'))->toThrow(NotFoundHttpException::class)
        ->and(R::state($this->referral)[0])->toBe('proposed');
});

it('writes who answered into the audit, and never the reason', function (): void {
    ($this->yes)();
    ($this->no)();

    $rows = DB::table('audit_logs')->where('action', 'like', 'referral.%')->orderBy('occurred_at')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe(['referral.agreed', 'referral.declined'])
        ->and($rows->pluck('subject_id')->unique()->all())->toBe([$this->referral->id])
        ->and($rows->map(fn (object $row): string => $row->before.$row->after.$row->reason)->join(' '))->not->toContain('chest');
});

describe('at the doors', function (): void {
    it('takes the two answers of the website and says a refusal in words', function (): void {
        $here = "/app/people/{$this->person->id}/referrals/{$this->referral->id}";
        PeopleFixtures::web($this->user);
        expect(PeopleFixtures::errors(PeopleFixtures::form('post', "{$here}/accept", ['version' => 1, 'shown_locale' => 'bn'], $here)))->toHaveKey('consent');

        PeopleFixtures::form('post', "{$here}/accept", ['consent' => true, 'version' => 1, 'shown_locale' => 'bn'], $here)->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect($here);
        PeopleFixtures::form('post', "{$here}/decline", [], $here)->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect($here);
        $late = PeopleFixtures::form('post', "{$here}/accept", ['consent' => true, 'version' => 1, 'shown_locale' => 'bn'], $here);

        expect(PeopleFixtures::errors($late))->toBe(['form' => __('booking_errors.referral_closed')])->and(R::consents())->toBe(['given', 'withdrawn']);
    });

    it('takes both answers of the app, in the shape of openapi.yaml', function (): void {
        $ask = fn (array $data) => PeopleFixtures::api('POST', "/api/v1/referrals/{$this->referral->id}/consent", $data, [...PeopleFixtures::app($this->user), 'Idempotency-Key' => (string) Str::uuid()]);

        $yes = $ask(['consent' => true, 'version' => 1, 'shown_locale' => 'en'])->assertOk();
        OpenApiAnswer::assertMatches('/referrals/{referral}/consent', 'post', $yes);
        expect($yes->json('data.status'))->toBe('patient_consented');
        $ask(['consent' => true])->assertStatus(422);

        expect($ask(['consent' => false])->assertOk()->json('data.status'))->toBe('declined');
        OpenApiAnswer::assertMatches('/referrals/{referral}/consent', 'post', $ask(['consent' => true, 'version' => 1, 'shown_locale' => 'en'])->assertStatus(409));
    });
});
