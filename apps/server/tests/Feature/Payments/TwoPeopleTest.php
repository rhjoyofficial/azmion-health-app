<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * One rule for all money (plan-WP-13 decisions 26 and 44): who asks, who agrees and who gets the money are three people, and neither of
 * the first two stands on the side of the third.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->payer, $this->person] = BookingFixtures::signedUp();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    $this->people = app(TwoPeople::class);
    $this->id = (string) Str::uuid7();
    $this->ask = fn (?User $by = null): MoneyApproval => $this->people->ask('due_waiver', $this->id, 2500, $by ?? $this->ann, 'The doctor asked us to.', $this->payer->id, $this->person->id);
    $this->word = fn (Closure $do): string => Pay::problem($do)->problem;
});

it('asks once, and another person agrees', function (): void {
    $row = ($this->ask)();
    expect(($this->word)(fn () => ($this->ask)($this->ben)))->toBe('waits_already')
        ->and(($this->word)(fn () => $this->people->decide($row->id, $this->ann, true)))->toBe('second_person_same')
        ->and($this->people->decide($row->id, $this->ben, true)->status)->toBe('approved')
        ->and(($this->word)(fn () => $this->people->decide($row->id, $this->ben, true)))->toBe('nothing_waits')
        ->and(($this->word)(fn () => $this->people->decide((string) Str::uuid7(), $this->ben, true)))->toBe('nothing_waits');
});

/**
 * A patient login that stands on the side of the person the money was for.
 *
 * @return array{0: User, 1: User, 2: Person} that login, the login that gets the money, the person it was for
 */
function pay13_side(string $tie): array
{
    [$payer, $person] = [test()->payer, test()->person];
    if (in_array($tie, ['manages the child', 'managed the child until it was removed', 'got one paper of the family'], true)) {
        $group = PeopleFixtures::group($person);
        $child = PeopleFixtures::dependant($group);
        [$other, $otherPerson] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
        PeopleFixtures::adult($group, $otherPerson, manages: $tie !== 'got one paper of the family');
    }
    switch ($tie) {
        case 'got one paper of the family':
            PeopleFixtures::share($person, $other, ['prescriptions']);

            return [$other, $payer, $person];
        case 'managed the child until it was removed':
            test()->clock->advance('1 hour');
            DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => test()->clock->now()]);
            DB::table('persons')->where('id', $child->id)->update(['deleted_at' => test()->clock->now()]);
            // no break
        case 'manages the child':
            return [$other, $payer, $child];
        default:
            return [match ($tie) {
                'is the payer' => $payer,
                'is a caregiver who may pay' => BookingFixtures::caregiver($person, ['bookings', 'payments']),
                'is a caregiver who may not pay' => BookingFixtures::caregiver($person, ['bookings']),
            }, $payer, $person];
    }
}

dataset('sides', ['is the payer', 'manages the child', 'managed the child until it was removed', 'is a caregiver who may pay', 'is a caregiver who may not pay', 'got one paper of the family']);

it('lets nobody on the side of the patient ask or agree, with whichever of their logins', function (string $tie, string $login): void {
    [$patient, $payer, $person] = pay13_side($tie);
    if ($login !== 'the same login') {
        Pay::samePhone($this->ben, $patient);
        DB::table('users')->where('id', $patient->id)->update(['status' => $login, 'closed_at' => $login === 'closed' ? now() : null]);
    }
    $actor = $login === 'the same login' ? $patient : $this->ben;
    $ask = fn (User $by): MoneyApproval => $this->people->ask('due_waiver', $this->id, 2500, $by, 'The doctor asked us to.', $payer->id, $person->id);
    app()->forgetScopedInstances();

    expect(($this->word)(fn () => $ask($actor)))->toBe('own_money');
    $row = $ask($this->ann);
    expect(($this->word)(fn () => $this->people->decide($row->id, $actor, true, $person->id)))->toBe('own_money')->and($row->refresh()->status)->toBe('pending');
})->with('sides')->with(['the same login', 'active', 'locked', 'closed']);

it('asks again at the answer: whoever came to the side of the patient meanwhile does not decide, and what they asked for is not done', function (string $who): void {
    $row = ($this->ask)();
    $carer = BookingFixtures::caregiver($this->person, ['bookings']);
    Pay::samePhone($who === 'who agrees' ? $this->ben : $this->ann, $carer);
    expect(($this->word)(fn () => $this->people->decide($row->id, $this->ben, true, $this->person->id)))->toBe('own_money')->and($row->refresh()->status)->toBe('pending');
})->with(['who agrees', 'who asked']);

it('knows the side of a doctor who gets the money: the family hangs on the patient login of the same phone', function (string $kind): void {
    $doctor = FactorsFixtures::user(['DOC']);
    Pay::samePhone($doctor, $this->payer);
    Pay::samePhone($this->ben, BookingFixtures::caregiver($this->person, ['bookings']));
    $ask = fn (User $by): MoneyApproval => $this->people->ask($kind, $this->id, 0, $by, 'The papers are in order.', $doctor->id);

    expect(($this->word)(fn () => $ask($this->ben)))->toBe('own_money');
    $row = $ask($this->ann);
    expect(($this->word)(fn () => $this->people->decide($row->id, $this->ben, true)))->toBe('own_money')
        // Somebody of finance without a tie to the doctor.
        ->and($this->people->decide($row->id, OfficeFixtures::office(['FIN'], 'Cem Office'), true)->status)->toBe('approved');
})->with(['payout_hold_lift', 'item_failed']);

it('takes the parents of one child as one side, although the money is for one of them', function (bool $manages): void {
    $group = PeopleFixtures::group($this->person);
    PeopleFixtures::dependant($group);
    [$other, $otherPerson] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    PeopleFixtures::adult($group, $otherPerson, $manages);
    Pay::samePhone($this->ben, $other);
    $ask = fn (User $by): MoneyApproval => $this->people->ask('wallet_adjustment', $this->id, 2500, $by, 'The doctor asked us to.', $this->payer->id);

    if (! $manages) {
        // In one family, and not in charge of the child: nothing says that they share their money.
        expect($ask($this->ben)->status)->toBe('pending');

        return;
    }
    expect(($this->word)(fn () => $ask($this->ben)))->toBe('own_money');
    $row = $ask($this->ann);
    expect(($this->word)(fn () => $this->people->decide($row->id, $this->ben, true)))->toBe('own_money');
})->with(['both manage it' => true, 'one of them does' => false]);

it('does not take whom the payer only cares for as the side of the payer', function (): void {
    [, $cared] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    $payer = BookingFixtures::caregiver($cared, ['bookings', 'payments']);
    Pay::samePhone($this->ben, BookingFixtures::caregiver($cared, ['bookings']));
    expect($this->people->ask('wallet_adjustment', $this->id, 2500, $this->ben, 'The doctor asked us to.', $payer->id)->status)->toBe('pending');
});

it('takes a no also when whoever asked has come to the side of the patient meanwhile', function (): void {
    $row = ($this->ask)();
    Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
    expect(($this->word)(fn () => $this->people->decide($row->id, $this->ben, true, $this->person->id)))->toBe('own_money')
        ->and($this->people->decide($row->id, $this->ben, false, $this->person->id)->status)->toBe('refused');
});

it('does nothing that was asked by somebody who may not ask any more, but takes a no', function (string $what): void {
    $row = ($this->ask)();
    if ($what === 'the right was taken away') {
        DB::table('user_roles')->where('user_id', $this->ann->id)->update(['revoked_at' => now()]);
        app(PermissionSet::class)->flush();
    } else {
        DB::table('users')->where('id', $this->ann->id)->update(['status' => $what, 'closed_at' => $what === 'closed' ? now() : null]);
    }
    app()->forgetScopedInstances();
    expect(($this->word)(fn () => $this->people->decide($row->id, $this->ben, true)))->toBe('asker_may_not')->and($row->refresh()->status)->toBe('pending')
        ->and($this->people->decide($row->id, $this->ben, false)->status)->toBe('refused');
})->with(['the right was taken away', 'locked', 'closed']);

it('asks the right of the kind already when somebody asks, and again of the one who agrees', function (): void {
    $desk = OfficeFixtures::office(['OPS'], 'Desk Office');
    expect(fn () => ($this->ask)($desk))->toThrow(AuthorizationException::class);
    $row = ($this->ask)();
    expect(fn () => $this->people->decide($row->id, $desk, true))->toThrow(AuthorizationException::class)->and($row->refresh()->status)->toBe('pending');
});

it('knows the right of every kind the database knows', function (): void {
    preg_match_all("/'([a-z_]+)'/", (string) DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'money_approvals_kind_check'"), $kinds);
    $known = MoneyRights::OF_KIND;
    expect(array_keys($known))->toContain(...array_keys(MoneyRights::AGREES));
    expect($kinds[1])->not->toBe([])->and(array_keys($known))->toEqualCanonicalizing($kinds[1]);
    $keys = array_unique([...array_values($known), ...MoneyRights::agreeing(), MoneyRights::HAND_REFUND, ...MoneyRights::OFFICE_CANCEL]);
    expect(DB::table('permissions')->whereIn('key', $keys)->count())->toBe(count($keys));
});

it('is asked by the database too, when an Action forgets it', function (): void {
    $row = ($this->ask)();
    expect(fn () => $row->forceFill(['status' => 'approved', 'decided_by' => $this->payer->id, 'decided_at' => now()])->save())->toThrow(QueryException::class);
});

it('ends after seven days, and then somebody may ask again', function (): void {
    $row = ($this->ask)();
    $this->clock->advance('7 days');
    expect(($this->word)(fn () => $this->people->decide($row->id, $this->ben, true)))->toBe('nothing_waits')
        ->and(($this->ask)($this->ben)->status)->toBe('pending')->and($row->refresh()->status)->toBe('expired');
});

it('adds up the refunds by hand of a day: ten of 1,900 do not slip through', function (): void {
    expect($this->people->needsSecond($this->payer->id, 2000))->toBeFalse()->and($this->people->needsSecond($this->payer->id, 2001))->toBeTrue();
    $basket = Checkout::factory()->paid()->create(['payer_user_id' => $this->payer->id]);
    $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);
    Refund::factory()->create(['checkout_id' => $basket->id, 'payment_id' => $payment->id, 'amount_taka' => 400, 'cash_taka' => 400, 'reason_code' => 'complaint']);

    expect($this->people->needsSecond($this->payer->id, 1600))->toBeFalse()->and($this->people->needsSecond($this->payer->id, 1601))->toBeTrue()
        ->and($this->people->needsSecond(BookingFixtures::signedUp()[0]->id, 1601))->toBeFalse();
    $this->clock->advance('1 day');
    expect($this->people->needsSecond($this->payer->id, 2000))->toBeFalse();
});
