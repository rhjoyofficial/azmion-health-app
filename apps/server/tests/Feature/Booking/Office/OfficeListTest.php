<?php

declare(strict_types=1);

use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/*
 * AD-15, the office list (plan-WP-12 decisions 31 and 46): the day, the filters, the call list, and the search that leaves a trace.
 * The clock stands on Friday 15 January 2027, 12:00 in Dhaka.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $this->doctor)->update(['title' => 'Dr.', 'full_name' => 'Farhana Haque']);
    $this->staff = OfficeFixtures::office();
    OfficeFixtures::signIn($this->staff);
});

function wp12a_d_phone(User $user): string
{
    return (string) $user->refresh()->phone_enc;
}

it('shows the bookings of today, soonest first, and every field of the contract', function (): void {
    $late = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-15 17:00');
    $soon = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-15 15:00');
    OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-16 00:00');
    $props = OfficeFixtures::props(OfficeFixtures::LIST);
    $row = $props['bookings']['data'][0];

    expect(BookingPagesContract::mismatchesFor('admin/bookings/index', $props))->toBe([])
        ->and(array_column($props['bookings']['data'], 'number'))->toBe([$soon->number, $late->number])
        ->and($row)->toMatchArray([
            'patientName' => 'Rahima Begum', 'phone' => BdPhone::mask(wp12a_d_phone($this->user)), 'phoneOf' => null, 'phoneName' => null,
            'bookedBy' => ['who' => 'patient', 'name' => 'Rahima Begum'], 'doctorName' => 'Dr. Farhana Haque', 'startsAt' => '2027-01-15T09:00:00Z', 'mode' => 'video',
            'status' => 'confirmed', 'feeTaka' => 500, 'doctorCannotCome' => false, 'standsAgain' => false, 'planChanged' => false, 'doctorLocked' => false,
            'calledAt' => null, 'calledByName' => null, 'calledUrl' => null, 'url' => "/admin/bookings/{$soon->id}",
        ]);
});

it('goes by the day in Dhaka, the state and the type of the address', function (): void {
    $night = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-17 00:00');
    $evening = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-17 23:30');
    $held = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 10:00'));
    OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-18 00:00');

    expect(OfficeFixtures::numbers('?filter[day]=2027-01-17'))->toBe([$night->number, $held->number, $evening->number])
        ->and(OfficeFixtures::numbers('?filter[day]=2027-01-17&filter[status]=pending_payment'))->toBe([$held->number])
        ->and(OfficeFixtures::numbers('?filter[day]=2027-01-17&filter[kind]=scheduled'))->toHaveCount(3)
        ->and(OfficeFixtures::numbers('?filter[day]=2027-01-17&filter[kind]=instant'))->toBe([])
        ->and(OfficeFixtures::numbers('?filter[status]=pending_payment'))->toBe([]);
});

it('refuses a filter it does not know, and never shows the list in its place', function (string $query): void {
    app()->forgetScopedInstances();
    $this->getJson(OfficeFixtures::LIST.$query)->assertStatus(422)->assertJsonPath('code', 'invalid_list_query');
})->with([
    'a day that is none' => ['?filter[day]=2027-02-30'], 'a day as a word' => ['?filter[day]=tomorrow'], 'a state' => ['?filter[status]=paid'],
    'a type' => ['?filter[kind]=any'], 'out as a word' => ['?filter[doctor_out]=yes'], 'a phone in the address' => ['?filter[phone]=01712345678'],
    'a sort' => ['?sort=patient'], 'two days' => ['?filter[day][]=2027-01-17'],
]);

it('goes on by cursor, twenty at a time, and skips and repeats nobody', function (): void {
    $made = [];
    foreach (range(0, 22) as $at) {
        $made[] = OfficeFixtures::row($this->person->id, $this->user->id, $this->doctor, 'cancelled', sprintf('2027-01-17 %02d:%02d', intdiv($at, 2) + 8, ($at % 2) * 30))->number;
    }
    $first = OfficeFixtures::props(OfficeFixtures::LIST.'?filter[day]=2027-01-17')['bookings'];
    $second = OfficeFixtures::props((string) $first['links']['next'])['bookings'];

    expect([...array_column($first['data'], 'number'), ...array_column($second['data'], 'number')])->toBe($made)
        ->and($first['data'])->toHaveCount(20)
        ->and($second['links']['next'])->toBeNull()
        ->and($first['meta'])->not->toHaveKey('total');
});

it('costs the same number of questions for twenty rows as for two', function (): void {
    $child = BookingFixtures::child($this->person);
    foreach (range(0, 9) as $at) {
        foreach ([$this->person->id, $child->id] as $i => $personId) {
            OfficeFixtures::row($personId, $this->user->id, $this->doctor, 'confirmed', sprintf('2027-01-17 %02d:%02d', $at + 8, $i * 30));
        }
    }
    $count = function (int $limit): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(OfficeFixtures::rows("?filter[day]=2027-01-17&limit={$limit}"))->toHaveCount($limit);

        return count(DB::getQueryLog());
    };
    $count(2);

    expect($count(20))->toBe($count(2));
});

describe('the call list', function (): void {
    beforeEach(function (): void {
        $this->out = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-18 09:00');
        $this->stands = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-20 09:00');
        $this->leave = OfficeFixtures::leave($this->out);
    });

    it('holds who must be called, of every day, with the number in full, whose it is and whom to ask for', function (): void {
        $rows = OfficeFixtures::rows('?filter[doctor_out]=1');

        expect($rows)->toHaveCount(1)
            ->and($rows[0])->toMatchArray([
                'number' => $this->out->number, 'phone' => wp12a_d_phone($this->user), 'phoneOf' => 'patient', 'phoneName' => 'Rahima Begum',
                'doctorCannotCome' => true, 'standsAgain' => false, 'planChanged' => false, 'calledAt' => null, 'calledUrl' => "/admin/bookings/{$this->out->id}/called",
            ])
            ->and(OfficeFixtures::reads($this->staff))->toBe([[$this->person->id, 'staff_permission', 'OPS', $this->out->id]]);
    });

    it('names a manager of the family for a child, and logs the child', function (): void {
        $child = BookingFixtures::child($this->person);
        $booking = OfficeFixtures::confirmed($this->user, $child->id, $this->doctor, '2027-01-18 09:30');
        DB::table('slots')->where('id', $booking->slot_id)->update(['release_to' => 'blocked']);
        $row = collect(OfficeFixtures::rows('?filter[doctor_out]=1'))->firstWhere('number', $booking->number);

        expect($row)->toMatchArray(['phone' => wp12a_d_phone($this->user), 'phoneOf' => 'manager', 'phoneName' => 'Rahima Begum'])
            ->and(array_column(OfficeFixtures::reads($this->staff), 0))->toEqualCanonicalizing([$this->person->id, $child->id]);
    });

    it('writes one line a person, not one a row', function (): void {
        $second = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-18 10:00');
        DB::table('slots')->where('id', $second->slot_id)->update(['release_to' => 'blocked']);

        expect(OfficeFixtures::rows('?filter[doctor_out]=1'))->toHaveCount(2)
            ->and(OfficeFixtures::reads($this->staff))->toHaveCount(1);
    });

    it('keeps who was called, and says that the doctor can come after all', function (): void {
        DB::table('bookings')->where('id', $this->out->id)->update(['doctor_out_called_at' => now(), 'doctor_out_called_by' => $this->staff->id]);
        expect(OfficeFixtures::rows('?filter[doctor_out]=1')[0])->toMatchArray([
            'doctorCannotCome' => true, 'standsAgain' => false, 'calledAt' => '2027-01-15T06:00:00Z', 'calledByName' => 'Nadia Office', 'calledUrl' => null,
        ]);

        DB::table('schedule_exceptions')->where('id', $this->leave)->delete();
        DB::table('slots')->where('id', $this->out->slot_id)->update(['release_to' => 'open']);
        expect(OfficeFixtures::rows('?filter[doctor_out]=1')[0])->toMatchArray([
            'number' => $this->out->number, 'doctorCannotCome' => false, 'standsAgain' => true, 'phone' => wp12a_d_phone($this->user), 'calledUrl' => null,
        ]);
    });

    it('names nobody of the staff by a phone when they have no name', function (): void {
        $nameless = OfficeFixtures::office(['OPS'], null);
        DB::table('bookings')->where('id', $this->out->id)->update(['doctor_out_called_at' => now(), 'doctor_out_called_by' => $nameless->id]);

        expect(OfficeFixtures::rows('?filter[doctor_out]=1')[0])->toMatchArray(['calledAt' => '2027-01-15T06:00:00Z', 'calledByName' => null]);
    });

    it('leaves out what is over, and what only does not fit the plan any more', function (): void {
        DB::table('slots')->where('id', $this->stands->slot_id)->update(['release_to' => 'blocked']);
        expect(OfficeFixtures::numbers('?filter[doctor_out]=1'))->toBe([$this->out->number])
            ->and(OfficeFixtures::rows('?filter[day]=2027-01-20')[0])->toMatchArray(['planChanged' => true, 'doctorCannotCome' => false, 'phoneOf' => null]);

        $this->clock->set('2027-01-18 03:00:00');
        OfficeFixtures::signIn($this->staff);
        expect(OfficeFixtures::numbers('?filter[doctor_out]=1'))->toBe([]);
    });

    it('is read by finance, who may not write that they called', function (): void {
        OfficeFixtures::signIn(OfficeFixtures::office(['FIN'], 'Fahim Finance'));

        expect(OfficeFixtures::rows('?filter[doctor_out]=1')[0])->toMatchArray(['phone' => wp12a_d_phone($this->user), 'calledUrl' => null]);
    });
});

it('says that the login of the doctor is locked, only from 24 hours before', function (): void {
    OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-16 12:00');
    OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-16 12:30');
    DB::table('users')->where('id', DB::table('doctors')->where('id', $this->doctor)->value('user_id'))->update(['status' => 'locked']);

    expect(array_column(OfficeFixtures::rows('?filter[day]=2027-01-16'), 'doctorLocked'))->toBe([true, false])
        ->and(array_column(OfficeFixtures::rows('?filter[day]=2027-01-16'), 'doctorCannotCome'))->toBe([false, false]);
});

describe('the search', function (): void {
    beforeEach(function (): void {
        $this->mine = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-19 09:00');
        [$this->other, $this->stranger] = BookingFixtures::signedUp();
        $this->theirs = OfficeFixtures::confirmed($this->other, $this->stranger->id, $this->doctor, '2027-01-19 10:00');
    });

    it('finds one booking by its number, exactly, of any day, and leaves a trace though the number is masked', function (): void {
        $typed = strtolower(str_replace(range(0, 9), ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], $this->mine->number));
        $rows = OfficeFixtures::rows('', " {$typed} ");

        expect(array_column($rows, 'number'))->toBe([$this->mine->number])
            ->and($rows[0])->toMatchArray(['phone' => BdPhone::mask(wp12a_d_phone($this->user)), 'phoneOf' => null, 'phoneName' => null])
            ->and(OfficeFixtures::reads($this->staff))->toBe([[$this->person->id, 'staff_permission', 'OPS', $this->mine->id]])
            ->and(OfficeFixtures::numbers('', substr($this->mine->number, 0, -1)))->toBe([]);
    });

    it('finds by phone the person and the children whose number it is, and nobody else', function (): void {
        $child = BookingFixtures::child($this->person);
        $childs = OfficeFixtures::confirmed($this->user, $child->id, $this->doctor, '2027-01-19 11:00');
        $local = '0'.substr(wp12a_d_phone($this->user), 4);

        expect(OfficeFixtures::numbers('', $local))->toBe([$this->mine->number, $childs->number])
            ->and(array_column(OfficeFixtures::reads($this->staff), 0))->toEqualCanonicalizing([$this->person->id, $child->id]);
    });

    it('does not find by the phone of a helper a consult whose patient has a number of their own', function (): void {
        $helper = BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']);
        app()->forgetScopedInstances();
        OfficeFixtures::confirmed($helper, $this->person->id, $this->doctor, '2027-01-19 12:00');

        expect(OfficeFixtures::numbers('', wp12a_d_phone($helper)))->toBe([])
            ->and(OfficeFixtures::reads($this->staff))->toBe([]);
    });

    it('does not tell by the phone of a helper about a consult that was hidden from them', function (): void {
        // The login of the patient is locked, so the office calls the helper who booked.
        $helper = BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']);
        app()->forgetScopedInstances();
        $booking = OfficeFixtures::confirmed($helper, $this->person->id, $this->doctor, '2027-01-19 13:00');
        DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);
        expect(OfficeFixtures::numbers('', wp12a_d_phone($helper)))->toBe([$booking->number]);

        PrivacyRule::factory()->create([
            'person_id' => $this->person->id, 'item_type' => 'consult', 'hidden_from_user_id' => $helper->id,
            'item_id' => DB::table('consults')->where('booking_id', $booking->id)->value('id'),
        ]);
        expect(OfficeFixtures::numbers('', wp12a_d_phone($helper)))->toBe([]);
    });

    it('answers nothing, not the day, to a word it cannot read', function (string $typed): void {
        OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-15 15:00');

        expect(OfficeFixtures::numbers('', $typed))->toBe([])->and(OfficeFixtures::reads($this->staff))->toBe([]);
    })->with(['a name' => ['Rahima'], 'half a phone' => ['01712'], 'a wildcard' => ['BK-2027-%'], 'too long' => [str_repeat('1', 500)], 'blank' => ['   ']]);

    it('writes a line for everybody it found, also behind the first page', function (): void {
        $made = 0;
        foreach (range(0, 20) as $at) {
            $made += (int) OfficeFixtures::row($this->person->id, $this->user->id, $this->doctor, 'cancelled', sprintf('2027-01-18 %02d:%02d', intdiv($at, 2) + 8, ($at % 2) * 30))->exists;
        }
        $child = BookingFixtures::child($this->person);
        OfficeFixtures::confirmed($this->user, $child->id, $this->doctor, '2027-01-20 11:00');
        $props = OfficeFixtures::props(OfficeFixtures::LIST, [OfficeFixtures::SEARCH => rawurlencode(wp12a_d_phone($this->user))]);

        expect($made)->toBe(21)->and($props['bookings']['data'])->toHaveCount(20)
            ->and(array_column(OfficeFixtures::reads($this->staff), 0))->toEqualCanonicalizing([$this->person->id, $child->id]);

        $rest = OfficeFixtures::props((string) $props['bookings']['links']['next'], [OfficeFixtures::SEARCH => rawurlencode(wp12a_d_phone($this->user))]);
        expect($rest['bookings']['data'])->toHaveCount(3)->and($rest['bookings']['links']['next'])->toBeNull();
    });

    it('puts what was typed into no address, no answer and no session', function (): void {
        $phone = wp12a_d_phone($this->user);
        $answer = OfficeFixtures::visit(OfficeFixtures::LIST, [OfficeFixtures::SEARCH => rawurlencode($phone)]);

        expect((string) $answer->getContent())->not->toContain($phone)->not->toContain(substr($phone, 4))
            ->and(json_encode(session()->all()))->not->toContain(substr($phone, 4));
    });
});
