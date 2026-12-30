<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Booking\Actions\Queue\DeclineOffer;
use App\Modules\Booking\Actions\Queue\ShowLine;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\WholeLine;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\DutyPagesContract;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* The whole line for the supervisor of the shift (plan-WP-12, route table 12b, decisions 40 and 41; RL-08). */

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->clock = Q::boot();
    [$this->one, $this->two] = [RosterFixtures::doctor(name: 'One'), RosterFixtures::doctor(name: 'Two')];
    $this->shift = Q::shift($this->one, $this->two);
    $this->leader = Duty::leader($this->shift);
});

/** @return array<string, mixed> DutyLinePage */
function wp12b_g_line(User $user, string $url = Duty::LINE): array
{
    $props = Duty::page($user, $url, 'DutyLinePage');
    expect(DutyPagesContract::mismatches('DutyLinePage', $props))->toBe([]);

    return $props;
}

/** Patients who came a second apart. @return list<Booking> */
function wp12b_g_patients(object $test, int $count): array
{
    $made = [];
    for ($i = 0; $i < $count; $i++) {
        $made[] = Q::inLine();
        $test->clock->advance('1 second');
    }

    return $made;
}

/** @param  list<array<string, mixed>>  $rows @return list<string> */
function wp12b_g_ids(array $rows): array
{
    return array_column($rows, 'entryId');
}

it('shows who waits, who is asked and who has a doctor, first in line first', function (): void {
    Q::seats($this->shift, 'off', $this->two);
    [$first, $second] = wp12b_g_patients($this, 2);
    DB::table('persons')->where('id', $first->person_id)->update(['display_name' => 'Rahima Begum']);
    Q::tick();
    Q::taken($first, $this->one);
    Q::seats($this->shift, 'available', $this->two);
    $urgent = Q::inLine(isUrgent: true);
    Q::tick();
    $line = wp12b_g_line($this->leader);
    [$a, $b, $c] = [Q::entry($urgent), Q::entry($first), Q::entry($second)];

    expect(wp12b_g_ids($line['rows']))->toBe([$a->id, $b->id, $c->id])
        ->and($line['rows'][0])->toMatchArray(['state' => 'offered', 'isFirst' => true, 'doctorName' => 'Dr. Two', 'assignedAt' => null, 'offerTo' => [], 'offerUrl' => null, 'backUrl' => null, 'notTakenPlaceUrl' => null, 'needsPerson' => false])
        ->and($line['rows'][1])->toMatchArray(['state' => 'assigned', 'isFirst' => false, 'name' => 'Rahima Begum', 'mode' => 'video', 'enteredAt' => '2027-01-15T06:00:00Z', 'waitUntil' => null, 'doctorName' => 'Dr. One',
            'assignedAt' => '2027-01-15T06:00:02Z', 'offerTo' => [], 'offerUrl' => null, 'backUrl' => "/console/duty/queue/{$b->id}/back", 'notTakenPlaceUrl' => "/console/duty/queue/{$b->id}/not-taken-place"])
        ->and($line['rows'][2])->toMatchArray(['state' => 'waiting', 'isFirst' => false, 'doctorName' => null, 'assignedAt' => null, 'offerTo' => [], 'offerUrl' => "/console/duty/queue/{$c->id}/offer", 'backUrl' => null, 'notTakenPlaceUrl' => null])
        ->and($line['rows'][2]['waitUntil'])->not->toBeNull()
        ->and($line)->toMatchArray(['nextUrl' => null, 'doctors' => 2, 'deskUrl' => '/console/duty']);
});

it('names the doctors who are free, and nobody who holds a patient', function (): void {
    [$booking] = wp12b_g_patients($this, 1);
    expect(wp12b_g_line($this->leader)['rows'][0]['offerTo'])->toEqualCanonicalizing([['id' => $this->one->id, 'name' => 'Dr. One'], ['id' => $this->two->id, 'name' => 'Dr. Two']]);
    Q::tick();
    Q::inLine();
    $rows = wp12b_g_line($this->leader)['rows'];
    $asked = Q::entry($booking)->offered_doctor_id;

    expect(array_column($rows[1]['offerTo'], 'id'))->toBe([$asked === $this->one->id ? $this->two->id : $this->one->id]);
});

it('never says why somebody stands first, and shows no health word', function (): void {
    $urgent = Q::inLine(isUrgent: true);
    $line = wp12b_g_line($this->leader);
    expect($line['rows'][0]['isFirst'])->toBeTrue()->and(json_encode($line))->not->toContain($urgent->id)->not->toContain($urgent->person_id)->not->toContain((string) $urgent->danger_check_id);
});

it('says when a person has to look: nobody left, nobody there, or no call after the yes', function (): void {
    Q::seats($this->shift, 'off', $this->two);
    [$booking] = wp12b_g_patients($this, 1);
    Q::tick();
    app(DeclineOffer::class)->handle(Q::login($this->one), Q::entry($booking)->id);
    expect(wp12b_g_line($this->leader)['rows'][0]['needsPerson'])->toBeTrue();

    Q::seats($this->shift, 'available', $this->two);
    expect(wp12b_g_line($this->leader)['rows'][0]['needsPerson'])->toBeFalse();

    Q::seats($this->shift, 'off');
    Q::tick();
    expect(Q::entry($booking)->attention_at)->not->toBeNull()->and(wp12b_g_line($this->leader)['rows'][0]['needsPerson'])->toBeTrue();

    Q::seats($this->shift, 'available', $this->two);
    Q::tick();
    Q::taken($booking, $this->two);
    expect(wp12b_g_line($this->leader)['rows'][0]['needsPerson'])->toBeFalse();
    $grace = (int) DB::table('bookings')->where('id', $booking->id)->value(DB::raw("rules->>'doctorGraceMinutes'"));
    expect($grace)->toBeGreaterThan(0);
    $this->clock->advance("{$grace} minutes");
    expect(wp12b_g_line($this->leader)['rows'][0]['needsPerson'])->toBeTrue();
});

it('gives twenty rows and the way to the next, each patient once', function (): void {
    Q::seats($this->shift, 'off');
    $made = array_map(fn (Booking $one): string => Q::entry($one)->id, wp12b_g_patients($this, 23));
    $urgent = Q::entry(Q::inLine(isUrgent: true))->id;
    $page = wp12b_g_line($this->leader);
    expect($page['rows'])->toHaveCount(20)->and($page['nextUrl'])->not->toBeNull();
    $next = wp12b_g_line($this->leader, $page['nextUrl']);

    expect([...wp12b_g_ids($page['rows']), ...wp12b_g_ids($next['rows'])])->toBe([$urgent, ...$made])->and($next['nextUrl'])->toBeNull();
});

it('leads from a broken address of a page to the line, never to an error', function (string $cursor): void {
    OfficeFixtures::signIn($this->leader, Surface::Console);
    OfficeFixtures::visit(Duty::LINE.'?cursor='.urlencode($cursor))->assertRedirect(Duty::LINE);
})->with(['words' => ['nonsense'], 'a list' => [base64_encode('[1,2,3]')], 'no time' => [base64_encode('[0,"yesterday","x"]')]]);

it('writes one line for each patient whose name was shown, and not again at every look', function (): void {
    $made = wp12b_g_patients($this, 2);
    wp12b_g_line($this->leader);
    wp12b_g_line($this->leader);
    $new = Q::inLine();
    wp12b_g_line($this->leader);

    expect(OfficeFixtures::reads($this->leader))->toEqualCanonicalizing(array_map(fn (Booking $one): array => [$one->person_id, 'staff_permission', 'SUP', $one->id], [...$made, $new]));
});

it('asks the database as often for twenty patients as for two', function (): void {
    Q::seats($this->shift, 'off');
    $count = function (): int {
        app()->forgetScopedInstances();
        $this->actingAs($this->leader);
        app(AuditContext::class)->setActorRole('SUP');
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ShowLine::class)->handle($this->leader, request());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // The first look also reads what the process keeps afterwards. Every look here has somebody new to write into the access log.
    wp12b_g_patients($this, 1);
    $count();
    wp12b_g_patients($this, 1);
    $few = $count();
    wp12b_g_patients($this, 15);

    expect($count())->toBe($few)->toBeLessThan(20);
});

it('is a 404 for a supervisor of no shift that runs and a 403 for a duty doctor', function (): void {
    OfficeFixtures::signIn(Q::login(RosterFixtures::doctor(['SUP'])), Surface::Console);
    OfficeFixtures::visit(Duty::LINE)->assertNotFound();
    OfficeFixtures::signIn(Q::login($this->one), Surface::Console);
    OfficeFixtures::visit(Duty::LINE)->assertForbidden();
    DB::table('duty_shifts')->update(['ends_at' => '2027-01-15 05:59:00+00']);
    OfficeFixtures::signIn($this->leader, Surface::Console);
    OfficeFixtures::visit(Duty::LINE)->assertNotFound();
});

it('reads the line through the indexes of those who are still in it', function (): void {
    wp12b_g_patients($this, 3);
    $query = WholeLine::query();
    $plan = IndexPlan::of($query->toSql(), $query->getBindings());

    expect($plan)->toContain('queue_entries_assigned_index')->not->toContain('Seq Scan')->toMatch('/queue_entries_(waiting|max_wait|offer_expiry)_index/');
});
