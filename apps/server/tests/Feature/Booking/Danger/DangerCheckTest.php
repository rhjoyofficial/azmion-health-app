<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Modules\Booking\Models\DangerSignCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * The danger questions before a booking on the website (plan-WP-12 decisions 7 to 11): what the first page sends, what an answer
 * leads to, and that nobody with a danger sign slides on into a booking, whoever ticked it, however old the page is.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->start = "/app/people/{$this->person->id}/book";
    $this->emergency = "/app/people/{$this->person->id}/emergency";
    PeopleFixtures::web($this->user);
});

/** The first page: its props. @return array<string, mixed> */
function wp12a_a_start(string $query = ''): array
{
    [$component, $props] = PeopleFixtures::page(test()->start.$query);
    expect($component)->toBe('patient/booking/start');

    return $props;
}

/** Answers the questions as the page does. @param  array<string, mixed>  $data */
function wp12a_a_answer(array $data = []): TestResponse
{
    $personId = test()->person->id;

    return PeopleFixtures::form('post', "/app/people/{$personId}/danger-checks",
        [...['signs' => []], ...(array_key_exists('version', $data) ? [] : ['version' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns)]), ...$data], test()->start);
}

function wp12a_a_sign(): string
{
    return RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns);
}

/** The danger list is taken back, and no other one is published. */
function wp12a_a_noList(): void
{
    DB::table('rule_sets')->where(['kind' => RuleSetKind::DangerSigns->value, 'status' => 'active'])->update(['status' => 'retired']);
}

describe('the first page', function (): void {
    it('sends exactly what the contract names, for a doctor that was picked on the website', function (): void {
        $doctor = CalendarFixtures::doctor();
        $props = wp12a_a_start("?doctor={$doctor}");

        expect(BookingPagesContract::mismatchesFor('patient/booking/start', $props))->toBe([])
            ->and($props['bookingOpen'])->toBeTrue()
            ->and($props['coverage'])->toBe('covered')
            ->and($props['outsideText'])->toBeNull()
            ->and($props['actingFor'])->toBeNull()
            ->and($props['profileUrl'])->toBe('/app/account')
            ->and($props['consentUrl'])->toBeNull()
            ->and($props['consentWaits'])->toBeNull()
            ->and($props['clearUntil'])->toBeNull()
            ->and($props['checkUrl'])->toBe("/app/people/{$this->person->id}/danger-checks")
            ->and($props['nextUrl'])->toBe("{$this->start}/doctors/{$doctor}")
            ->and($props['doctorId'])->toBe($doctor)
            ->and($props['emergencyUrl'])->toBe($this->emergency)
            ->and($props['help']['number'])->toBe('999')
            // A question is its id and its two texts: never what a tick leads to, never the code.
            ->and($props['dangerList']['signs'])->toBe([['id' => wp12a_a_sign(), 'labelBn' => 'শ্বাস নিতে কষ্ট', 'labelEn' => 'Hard to breathe']]);
    });

    it('is never kept by a browser or a server on the way', function (): void {
        expect(PeopleFixtures::visit($this->start)->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('asks a child, an old man and a woman their own questions', function (array $who, array $asked): void {
        RuleSetFixtures::activeSet(RuleSetKind::DangerSigns, array_map(
            fn (string $group, int $sort): array => ['applies_to' => $group, 'code' => $group, 'label_en' => $group, 'sort' => $sort],
            ['all', 'child', 'adult', 'elderly', 'pregnancy'], [1, 2, 3, 4, 5]));
        DB::table('persons')->where('id', $this->person->id)->update($who);

        expect(array_column(wp12a_a_start()['dangerList']['signs'], 'labelEn'))->toBe($asked);
    })->with([
        'a boy' => [['birth_date' => '2019-01-15', 'sex' => 'male'], ['all', 'child']],
        'the day before the 18th birthday' => [['birth_date' => '2009-01-16', 'sex' => 'male'], ['all', 'child']],
        'the 18th birthday' => [['birth_date' => '2009-01-15', 'sex' => 'male'], ['all', 'adult']],
        'an old man' => [['birth_date' => '1950-01-15', 'sex' => 'male'], ['all', 'adult', 'elderly']],
        'a woman' => [['birth_date' => '1995-01-15', 'sex' => 'female'], ['all', 'adult', 'pregnancy']],
    ]);

    it('says before anything is picked that the area is not served, with the text of the settings, and still shows the questions', function (): void {
        BookingFixtures::upazila(covered: false);
        $props = wp12a_a_start();

        expect($props['coverage'])->toBe('not_covered')
            ->and($props['outsideText'])->toBeString()->not->toBe('')
            ->and($props['dangerList'])->not->toBeNull();

        DB::table('persons')->where('id', $this->person->id)->update(['upazila_id' => null]);
        expect(wp12a_a_start()['coverage'])->toBe('area_unknown');
    });

    it('shows help and lets the person go on when no list is published (decision 10)', function (): void {
        wp12a_a_noList();
        $props = wp12a_a_start();

        expect($props['dangerList'])->toBeNull()
            ->and($props['help']['number'])->toBe('999')
            ->and($props['nextUrl'])->toBe("{$this->start}/doctors")
            ->and(BookingPagesContract::mismatchesFor('patient/booking/start', $props))->toBe([]);
    });

    it('takes a doctor nobody can book, an unknown one and rubbish for no doctor, all alike', function (Closure $doctor): void {
        $props = wp12a_a_start('?doctor='.$doctor());

        expect($props['doctorId'])->toBeNull()->and($props['nextUrl'])->toBe("{$this->start}/doctors");
    })->with([
        'hidden' => [function (): string {
            $id = CalendarFixtures::doctor();
            DB::table('doctors')->where('id', $id)->update(['is_bookable' => false]);

            return $id;
        }],
        'unknown' => [fn (): string => (string) Str::uuid7()],
        'rubbish' => [fn (): string => 'x%27%22'],
    ]);

    it('names a child, sends to the terms that are not accepted for them, and to their profile', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        PeopleFixtures::web($this->user);
        $this->start = "/app/people/{$child->id}/book";
        expect(wp12a_a_start()['consentUrl'])->toBeNull();

        FlowsFixtures::consent($this->user, $child->id, 'withdrawn');
        $props = wp12a_a_start();
        expect($props['consentUrl'])->toBe("/app/people/{$child->id}/consents/renew")
            ->and($props['profileUrl'])->toBe("/app/people/{$child->id}")
            ->and($props['actingFor'])->toBe($child->display_name);
    });

    it('tells a caregiver that terms wait, and gives the link only to somebody who may agree to them', function (): void {
        FlowsFixtures::consent($this->user, $this->person->id, 'withdrawn');
        $own = wp12a_a_start();
        PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings', 'act_for', 'profile']));
        $props = wp12a_a_start();

        expect($own['consentUrl'])->toBe("/app/people/{$this->person->id}/consents/renew")->and($own['consentWaits'])->toBeNull()
            ->and($props['consentUrl'])->toBeNull()
            ->and($props['consentWaits'])->toBe(__('booking.consent_waits'))->not->toBe('booking.consent_waits')
            ->and(BookingPagesContract::mismatchesFor('patient/booking/start', $props))->toBe([]);
    });

    it('gives a caregiver without the right to act no hospitals and no profile: they would tell where the person lives', function (array $scopes, bool $sees, bool $edits): void {
        RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [['upazila_id' => $this->person->upazila_id]]);
        PeopleFixtures::web(BookingFixtures::caregiver($this->person, $scopes));
        $props = wp12a_a_start();

        expect($props['help']['hospitals'] !== [])->toBe($sees)
            ->and($props['profileUrl'] !== null)->toBe($edits)
            ->and($props['actingFor'])->toBe($this->person->display_name);
    })->with([
        'bookings alone' => [['bookings'], false, false],
        'may act, may not open the profile' => [['bookings', 'act_for'], true, false],
        'may act and open the profile' => [['bookings', 'act_for', 'profile'], true, true],
    ]);
});

describe('an answer', function (): void {
    it('goes on to the doctors after "none of these" and keeps the answer for half an hour', function (): void {
        wp12a_a_answer()->assertStatus(303)->assertRedirect("{$this->start}/doctors");

        $check = DangerSignCheck::query()->sole();
        expect([$check->person_id, $check->checked_by_user_id, $check->context, $check->outcome, $check->ticked_sign_ids, $check->continued_to])
            ->toBe([$this->person->id, $this->user->id, 'booking', 'clear', [], null])
            ->and($check->rule_set_id)->toBe(RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns))
            ->and($check->emergency_shown_at)->toBeNull()
            ->and(wp12a_a_start()['clearUntil'])->toBe('2027-01-15T06:30:00Z');

        $this->clock->advance('30 minutes');
        expect(wp12a_a_start()['clearUntil'])->toBeNull();
    });

    it('goes on to the times of the doctor who was picked, and to the list when that doctor is gone meanwhile', function (): void {
        $doctor = CalendarFixtures::doctor();
        wp12a_a_answer(['doctor' => $doctor])->assertRedirect("{$this->start}/doctors/{$doctor}");

        DB::table('doctors')->where('id', $doctor)->update(['is_bookable' => false]);
        wp12a_a_answer(['doctor' => $doctor])->assertRedirect("{$this->start}/doctors");
        wp12a_a_answer(['doctor' => 'nobody'])->assertRedirect("{$this->start}/doctors");
    });

    it('shows the emergency page after one tick and stores what was ticked with its list', function (): void {
        wp12a_a_answer(['signs' => [wp12a_a_sign()]])->assertStatus(303)->assertRedirect($this->emergency);

        $check = DangerSignCheck::query()->sole();
        expect($check->outcome)->toBe('emergency_shown')
            ->and($check->ticked_sign_ids)->toBe([wp12a_a_sign()])
            ->and($check->emergency_shown_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z');
    });

    it('judges the same sign sent twice, or in capitals, as that sign', function (): void {
        wp12a_a_answer(['signs' => [wp12a_a_sign(), strtoupper(wp12a_a_sign())]])->assertRedirect($this->emergency);

        expect(DangerSignCheck::query()->sole()->ticked_sign_ids)->toBe([wp12a_a_sign()]);
    });

    it('makes one row of an answer that is sent twice, and a new one a minute later', function (Closure $signs): void {
        foreach ([1, 2] as $press) {
            wp12a_a_answer(['signs' => $signs()])->assertStatus(303);
            $this->clock->advance('5 seconds');
        }
        expect(DangerSignCheck::query()->count())->toBe(1)
            ->and(DB::table('audit_logs')->where('action', 'danger_check.answered')->count())->toBe(1);

        $this->clock->advance('60 seconds');
        wp12a_a_answer(['signs' => $signs()]);
        expect(DangerSignCheck::query()->count())->toBe(2);
    })->with(['none' => [fn (): array => []], 'a sign' => [fn (): array => [wp12a_a_sign()]]]);

    it('refuses what is no answer, and puts nothing of it into the session', function (Closure $data): void {
        $answer = wp12a_a_answer($data());

        expect(PeopleFixtures::errors($answer))->not->toBe([])
            ->and((string) json_encode(session()->getOldInput()))->not->toContain(wp12a_a_sign())
            ->and(DangerSignCheck::query()->count())->toBe(0);
    })->with([
        'no version' => [fn (): array => ['version' => null, 'signs' => [wp12a_a_sign()]]],
        'no signs' => [fn (): array => ['signs' => null]],
        'signs that are no list' => [fn (): array => ['signs' => ['a' => wp12a_a_sign()]]],
        'too many' => [fn (): array => ['signs' => array_map(fn (): string => (string) Str::uuid7(), range(1, 51))]],
        'no id' => [fn (): array => ['signs' => ['chest pain']]],
    ]);
});

describe('a page of yesterday, when the list was replaced (decision 7 and its exception)', function (): void {
    beforeEach(function (): void {
        $this->old = RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns);
        $this->oldSign = wp12a_a_sign();
        $this->clock->advance('1 day');
        PeopleFixtures::web($this->user);
        $this->new = RuleSetFixtures::activeSet(RuleSetKind::DangerSigns);
        $this->asksAgain = function (array $sent): void {
            $answer = wp12a_a_answer($sent);
            $answer->assertStatus(303)->assertRedirect($this->start);
            expect(PeopleFixtures::errors($answer))->toHaveKey('dangerCheck')
                ->and(DangerSignCheck::query()->count())->toBe(0);
        };
    });

    it('asks again, with the new list, when nothing was ticked: an older list never makes a clear check', function (): void {
        ($this->asksAgain)(['version' => $this->old]);

        expect(wp12a_a_start()['dangerList']['version'])->toBe($this->new);
    });

    it('takes a ticked sign of the older list for an emergency at once, kept with that list, also when the new one has it no more', function (): void {
        wp12a_a_answer(['version' => $this->old, 'signs' => [$this->oldSign]])->assertStatus(303)->assertRedirect($this->emergency);

        $check = DangerSignCheck::query()->sole();
        expect([$check->outcome, $check->rule_set_id, $check->ticked_sign_ids])->toBe(['emergency_shown', $this->old, [$this->oldSign]]);

        // The way out is a new answer to the new list.
        $this->clock->advance('1 minute');
        wp12a_a_answer()->assertRedirect("{$this->start}/doctors");
        expect(wp12a_a_start()['clearUntil'])->not->toBeNull();
    });

    it('does so also while no list is published at all', function (): void {
        wp12a_a_noList();
        wp12a_a_answer(['version' => $this->old, 'signs' => [$this->oldSign]])->assertRedirect($this->emergency);

        expect(DangerSignCheck::query()->sole()->outcome)->toBe('emergency_shown');
    });

    it('asks again for a sign of another list, whichever of the two was sent', function (): void {
        ($this->asksAgain)(['version' => $this->old, 'signs' => [wp12a_a_sign()]]);
        ($this->asksAgain)(['version' => $this->new, 'signs' => [$this->oldSign]]);
        ($this->asksAgain)(['version' => $this->new, 'signs' => [(string) Str::uuid7()]]);
    });

    it('asks again for a list that was never published: a draft, a list of something else, an unknown one', function (): void {
        $draft = RuleSetFixtures::draft(RuleSetKind::DangerSigns);
        $sign = RuleSetFixtures::entry(RuleSetKind::DangerSigns, $draft);
        ($this->asksAgain)(['version' => $draft, 'signs' => [$sign]]);
        ($this->asksAgain)(['version' => RuleSetFixtures::activeSet(RuleSetKind::Helplines), 'signs' => [$this->oldSign]]);
        ($this->asksAgain)(['version' => (string) Str::uuid7(), 'signs' => [$this->oldSign]]);
    });

    it('takes one known sign for an emergency, whatever stands beside it, and keeps only what it knows', function (): void {
        wp12a_a_answer(['signs' => [(string) Str::uuid7(), wp12a_a_sign()]])->assertRedirect($this->emergency);

        expect(DangerSignCheck::query()->sole()->ticked_sign_ids)->toBe([wp12a_a_sign()]);
    });
});

describe('no way past a danger sign', function (): void {
    it('ends the clear check of everybody when somebody of the family ticks a sign, and says nothing about it', function (): void {
        wp12a_a_answer();
        expect(wp12a_a_start()['clearUntil'])->not->toBeNull();

        $this->clock->advance('1 minute');
        PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings']));
        wp12a_a_answer(['signs' => [wp12a_a_sign()]])->assertRedirect($this->emergency);

        $this->clock->advance('1 minute');
        PeopleFixtures::web($this->user);
        $doctor = CalendarFixtures::doctor();
        $slot = BookingFixtures::slot($doctor, '2027-01-17 09:00');
        $check = DangerSignCheck::query()->where('outcome', 'clear')->sole()->id;
        $props = wp12a_a_start();
        [, $times] = PeopleFixtures::page("{$this->start}/doctors/{$doctor}");
        $booked = PeopleFixtures::form('post', "/app/people/{$this->person->id}/bookings",
            ['slot_id' => $slot, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE, 'danger_check_id' => $check], $this->start);

        expect($props['clearUntil'])->toBeNull()
            ->and([$times['bookUrl'], $times['dangerCheckId']])->toBe([null, null])
            ->and(PeopleFixtures::errors($booked))->toHaveKey('dangerCheck')
            ->and(DB::table('bookings')->count())->toBe(0)
            ->and((string) json_encode($props))->not->toContain('emergency_shown');
    });

    it('opens the way again only with a new answer', function (): void {
        wp12a_a_answer(['signs' => [wp12a_a_sign()]]);
        expect(wp12a_a_start()['clearUntil'])->toBeNull();

        $this->clock->advance('1 second');
        wp12a_a_answer();
        expect(wp12a_a_start()['clearUntil'])->toBe('2027-01-15T06:30:01Z');
    });

    it('lets a sign win over "none" of the same instant: two phones, one patient', function (array $order): void {
        foreach ($order as $ticks) {
            wp12a_a_answer(['signs' => $ticks ? [wp12a_a_sign()] : []]);
        }

        expect(DangerSignCheck::query()->count())->toBe(2)->and(wp12a_a_start()['clearUntil'])->toBeNull();
    })->with(['the sign first' => [[true, false]], 'the sign second' => [[false, true]]]);

    it('still shows the emergency page when the answer cannot be stored, and nothing of it is logged', function (): void {
        $sign = wp12a_a_sign();
        $lines = [];
        Log::listen(function ($line) use (&$lines): void {
            $lines[] = $line->message.' '.implode(' ', array_map(fn (mixed $value): string => $value instanceof Throwable ? (string) $value : (string) json_encode($value), $line->context));
        });
        DB::unprepared("CREATE FUNCTION wp12a_a_full() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''disk full''; END'; CREATE TRIGGER wp12a_a_full BEFORE INSERT ON danger_sign_checks FOR EACH ROW EXECUTE FUNCTION wp12a_a_full()");

        wp12a_a_answer(['signs' => [$sign]])->assertStatus(303)->assertRedirect($this->emergency);
        [, $page] = PeopleFixtures::page($this->emergency);
        expect($page['help']['number'])->toBe('999')
            ->and($page['leftUrl'])->toBeNull()
            ->and($lines)->not->toBe([])
            ->and(implode("\n", $lines))->not->toContain($sign)->not->toContain($this->person->id);

        // "None of these" that is not stored is no answer: the page shows the numbers it holds and asks to try again.
        wp12a_a_answer()->assertStatus(500);
        expect(implode("\n", $lines))->not->toContain($this->person->id);
    });

    it('has a limit of its own: 60 answers in a minute, then 999 stays where it is and a booking is not blocked by it', function (): void {
        foreach (range(1, 60) as $try) {
            wp12a_a_answer()->assertStatus(303);
        }
        wp12a_a_answer(['signs' => [wp12a_a_sign()]])->assertStatus(429)->assertHeader('Retry-After');

        expect(PeopleFixtures::form('post', "/app/people/{$this->person->id}/bookings", [], $this->start)->status())->not->toBe(429);
        [, $page] = PeopleFixtures::page($this->emergency);
        expect($page['help']['number'])->toBe('999')->and(wp12a_a_start()['help']['number'])->toBe('999');
    });
});

it('writes who answered into the audit trail and never what', function (): void {
    wp12a_a_answer(['signs' => [wp12a_a_sign()]]);
    $row = DB::table('audit_logs')->where('action', 'danger_check.answered')->sole();

    expect($row->subject_id)->toBe(DangerSignCheck::query()->sole()->id)
        ->and($row->actor_user_id)->toBe($this->user->id)
        ->and($row->before.$row->after)->not->toContain(wp12a_a_sign())->not->toContain('emergency');
});
