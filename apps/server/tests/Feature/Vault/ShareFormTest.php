<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Contracts\ShareableDoctor;
use App\Modules\Vault\Contracts\ShareableDoctors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;

/* The form of a share (plan-WP-18 decisions 39 and 40): the papers and the doctors that can be chosen, and the private search word. */

beforeEach(function (): void {
    $this->clock = ShareFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->doctor, $this->doctorId] = VaultFixtures::doctor();
    ShareFixtures::named($this->doctorId, 'Farhana Haque', ['title' => 'Dr.', 'bmdc_number' => 'SAMPLE-1001']);
});

/** The search as the page sends it: the word in the header, percent-encoded. */
function sftSearch(?string $header): TestResponse
{
    PeopleFixtures::web(test()->user);
    app()->forgetScopedInstances();

    return test()->getJson(ShareFixtures::url(test()->person, '/doctors'), $header === null ? [] : ['X-Dorodi-Search' => $header]);
}

/** @return list<string> */
function sftNames(string $word): array
{
    return sftSearch(rawurlencode($word))->assertOk()->json('data.*.name');
}

it('offers the papers that can be shared, the newest first, page by page', function (): void {
    for ($day = 1; $day <= 22; $day++) {
        VaultFixtures::item($this->person, ['title' => "Paper {$day}", 'occurred_on' => sprintf('2026-12-%02d', $day)]);
    }
    VaultFixtures::hide(VaultFixtures::item($this->person, ['title' => 'Hidden', 'occurred_on' => '2027-01-01']));
    VaultFixtures::item($this->person, ['title' => 'Deleted', 'occurred_on' => '2027-01-02', 'status' => 'deleted', 'deleted_at' => $this->clock->now()]);
    VaultFixtures::item(PeopleFixtures::patient('Kamal Hossain')[1], ['title' => 'Elsewhere', 'occurred_on' => '2027-01-03']);

    [$component, $props] = ShareFixtures::page($this->user, ShareFixtures::url($this->person, '/new'));
    [, $next] = ShareFixtures::page($this->user, $props['items']['links']['next']);

    expect($component)->toBe('patient/vault/share-new')
        ->and(VaultPagesContract::mismatchesFor($component, $props, ownSide: true))->toBe([])
        ->and(VaultPagesContract::cursorMismatches($component, $props['items']['meta']['next_cursor']))->toBe([])
        ->and(array_column($props['items']['data'], 'title'))->toBe(array_map(fn (int $day): string => "Paper {$day}", range(22, 3)))
        ->and(array_column($next['items']['data'], 'title'))->toBe(['Paper 2', 'Paper 1'])
        ->and($next['items']['meta']['has_more'])->toBeFalse()
        ->and($props['chosen'])->toBeNull()
        ->and($props['maxItems'])->toBe(20)
        ->and($props['searchUrl'])->toBe(ShareFixtures::url($this->person, '/doctors'))
        ->and($props['shareUrl'])->toBe(ShareFixtures::url($this->person))
        ->and($props['backUrl'])->toBe(ShareFixtures::url($this->person));
});

it('ticks the paper the person came from, and none that cannot be shared', function (): void {
    $item = VaultFixtures::item($this->person, ['title' => 'Blood test', 'occurred_on' => '2026-12-05']);
    $hidden = VaultFixtures::item($this->person);
    VaultFixtures::hide($hidden);
    $theirs = VaultFixtures::item(PeopleFixtures::patient('Kamal Hossain')[1]);
    $chosen = fn (string $id): mixed => ShareFixtures::page($this->user, ShareFixtures::url($this->person, "/new?item={$id}"))[1]['chosen'];

    expect($chosen(strtoupper($item->id)))->toBe(['id' => $item->id, 'kind' => 'report', 'title' => 'Blood test', 'occurredOn' => '2026-12-05'])
        ->and($chosen($hidden->id))->toBeNull()
        ->and($chosen($theirs->id))->toBeNull()
        ->and($chosen((string) Str::uuid7()))->toBeNull()
        ->and($chosen('no-id'))->toBeNull();
});

it('finds doctors by a part of the name, whatever the case, with the title in front and the register number', function (): void {
    [, $second] = VaultFixtures::doctor();
    ShareFixtures::named($second, 'ফারহানা হক', ['title' => null]);

    $answer = sftSearch('haQ')->assertOk();

    expect($answer->json())->toBe(['data' => [['id' => $this->doctorId, 'name' => 'Dr. Farhana Haque', 'bmdcNumber' => 'SAMPLE-1001', 'readsUrl' => ShareFixtures::url($this->person, "/doctors/{$this->doctorId}")]]])
        ->and(VaultPagesContract::typeMismatches('ShareableDoctors', $answer->json()))->toBe([])
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(sftNames('ফারহানা'))->toBe(['ফারহানা হক'])
        // A pattern is plain text here.
        ->and(sftNames('%%'))->toBe([])
        ->and(sftNames('__'))->toBe([])
        ->and(sftNames('\\\\'))->toBe([]);
});

it('finds a name however its letters were typed: য় as one sign or as two', function (): void {
    ShareFixtures::named($this->doctorId, "আ\u{09DF}েশা");

    expect(sftNames("আ\u{09AF}\u{09BC}েশা"))->toHaveCount(1);
    ShareFixtures::named($this->doctorId, "আ\u{09AF}\u{09BC}েশা");
    expect(sftNames("আ\u{09DF}েশা"))->toHaveCount(1);
});

it('offers no doctor who is not approved, whose login is not active or who is not of this mode', function (Closure $change): void {
    $found = fn (): int => count(app(ShareableDoctors::class)->search('Farhana', 20));
    expect($found())->toBe(1);
    $change->call($this);

    expect($found())->toBe(0)
        ->and(app(ShareableDoctors::class)->find($this->doctorId))->toBeNull();
})->with([
    'applied' => [fn () => ShareFixtures::named($this->doctorId, 'Farhana Haque', ['status' => 'applied', 'submitted_at' => $this->clock->now(), 'is_bookable' => false])],
    'suspended' => [fn () => ShareFixtures::named($this->doctorId, 'Farhana Haque', ['status' => 'suspended', 'is_bookable' => false])],
    'left' => [fn () => ShareFixtures::named($this->doctorId, 'Farhana Haque', ['status' => 'left', 'is_bookable' => false])],
    'a locked login' => [fn () => $this->doctor->forceFill(['status' => 'locked'])->save()],
    'a closed login' => [fn () => $this->doctor->forceFill(['status' => 'closed', 'closed_at' => $this->clock->now()])->save()],
    'a sample doctor when sample mode is off' => [function (): void {
        // The setting itself refuses while a sample doctor can still be booked.
        DB::table('doctors')->where('id', $this->doctorId)->update(['is_bookable' => false]);
        AccessFixtures::sampleModeOff();
    }],
    'a real doctor while sample mode is on' => [fn () => ShareFixtures::named($this->doctorId, 'Farhana Haque', ['is_sample' => false])],
]);

it('finds one doctor by the id, and nobody by what is no id', function (): void {
    $directory = app(ShareableDoctors::class);

    expect($directory->find(strtoupper($this->doctorId)))->toEqual(new ShareableDoctor($this->doctorId, 'Farhana Haque', 'Dr.', 'SAMPLE-1001'))
        ->and($directory->find('no-id'))->toBeNull()
        ->and($directory->find((string) Str::uuid()))->toBeNull();
});

it('gives at most 20 doctors, by name', function (): void {
    for ($i = 0; $i < 22; $i++) {
        ShareFixtures::named(VaultFixtures::doctor()[1], sprintf('Karim %02d', $i));
    }

    expect(sftNames('karim'))->toBe(array_map(fn (int $i): string => sprintf('Dr. Karim %02d', $i), range(0, 19)));
});

it('refuses a word that is too short, too long or cannot be read, and never repeats it', function (?string $header): void {
    $answer = sftSearch($header)->assertStatus(422)->assertJsonPath('code', 'search_length');

    expect($answer->json('errors'))->toHaveKey('search')
        ->and($answer->json('min'))->toBe(2)
        ->and($answer->json('max'))->toBe(60);
    if ($header !== null && strlen(trim($header)) > 1) {
        expect((string) $answer->getContent())->not->toContain($header)->not->toContain(rawurldecode($header) === $header ? $header : 'Farhana');
    }
    expect(json_encode(session()->all()))->not->toContain('Farhana');
})->with([
    'missing' => [null], 'one letter' => ['F'], 'only spaces' => ['%20%20%20'], '61 letters' => [str_repeat('Farhana', 9)],
    'a broken escape' => ['Farhana%2'], 'no UTF-8' => ['Farhana%FF'], 'a control character' => ['Farhana%0A'],
]);

it('reads the word from the header alone, never from the address', function (): void {
    PeopleFixtures::web($this->user);

    test()->getJson(ShareFixtures::url($this->person, '/doctors?search=Farhana&q=Farhana&filter[q]=Farhana'))->assertStatus(422);
});

/** What the page asks when somebody presses "Look over and share". */
function sftReads(User $viewer, Person $person, string $doctorId): TestResponse
{
    PeopleFixtures::web($viewer);
    app()->forgetScopedInstances();

    return test()->getJson(ShareFixtures::url($person, "/doctors/{$doctorId}"));
}

it('tells until when the chosen doctor can read which papers now, of this person and of no other doctor', function (): void {
    [$blood, $xray, $third] = [VaultFixtures::item($this->person), VaultFixtures::item($this->person), VaultFixtures::item($this->person)];
    [, $otherDoctor] = VaultFixtures::doctor();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    VaultFixtures::shareWithDoctor($blood, $this->doctorId, CarbonImmutable::parse('2027-01-20T06:00:30Z'));
    VaultFixtures::shareWithDoctor($xray, $otherDoctor, CarbonImmutable::parse('2027-01-21T06:00:00Z'));
    VaultFixtures::shareWithDoctor(VaultFixtures::item($child, ['uploaded_by' => $this->user->id]), $this->doctorId, CarbonImmutable::parse('2027-01-22T06:00:00Z'));
    $ended = VaultFixtures::shareWithDoctor($third, $this->doctorId, CarbonImmutable::parse('2027-01-23T06:00:00Z'));
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/{$ended}"))->assertStatus(303);

    $answer = sftReads($this->user, $this->person, $this->doctorId)->assertOk();

    expect($answer->json())->toBe(['data' => [['itemId' => $blood->id, 'endsAt' => '2027-01-20T06:00:30+00:00']]])
        ->and(VaultPagesContract::typeMismatches('DoctorReads', $answer->json()))->toBe([])
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(sftReads($this->user, $this->person, strtoupper($this->doctorId))->json('data'))->toHaveCount(1)
        ->and(sftReads($this->user, $child, $this->doctorId)->assertOk()->json('data.*.endsAt'))->toBe(['2027-01-22T06:00:00+00:00'])
        ->and(sftReads($this->user, $this->person, (string) Str::uuid7())->assertOk()->json('data'))->toBe([]);
});

it('tells it to nobody without the right to share', function (string $kind): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    VaultFixtures::shareWithDoctor(VaultFixtures::item($person), $this->doctorId);

    $answer = sftReads($viewer, $person, $this->doctorId);

    expect([403, 404])->toContain($answer->getStatusCode())
        ->and($answer->json('data'))->toBeNull();
})->with(['caregiver with vault_all', 'caregiver with other scopes', 'adult with a family share', 'adult without a share', 'doctor', 'stranger']);

it('does not tell it to the doctor who has the share either', function (): void {
    VaultFixtures::shareWithDoctor(VaultFixtures::item($this->person), $this->doctorId);

    expect([403, 404])->toContain(sftReads($this->doctor, $this->person, $this->doctorId)->getStatusCode());
});

it('lets only the own side search', function (string $kind): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    PeopleFixtures::web($viewer);

    expect([403, 404])->toContain(test()->getJson(ShareFixtures::url($person, '/doctors'), ['X-Dorodi-Search' => 'Farhana'])->getStatusCode());
})->with(['caregiver with vault_all', 'adult with a family share', 'stranger']);

it('costs the same number of questions for 2 papers and for 20', function (): void {
    $count = function (int $papers): int {
        for ($i = 0; $i < $papers; $i++) {
            VaultFixtures::item($this->person);
        }
        PeopleFixtures::web($this->user);
        DB::enableQueryLog();
        DB::flushQueryLog();
        PeopleFixtures::visit(ShareFixtures::url($this->person, '/new'))->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $count(1);

    expect($count(18))->toBe($count(1));
});
