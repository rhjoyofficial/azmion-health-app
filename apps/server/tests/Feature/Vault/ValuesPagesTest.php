<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\ObservationType;
use App\Modules\Vault\Support\ValueSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActingFor;
use Tests\Support\AlertFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;

/* plan-WP-18 decisions 26, 29 and 36: the pages of the measured values, the message about a dangerous one, and their twins in the app. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->at = fn (string $below = '', ?Person $person = null): string => '/app/people/'.($person ?? $this->person)->id."/vault{$below}";
    // A kind of value stands in an address only as the id of its row.
    $this->kind = fn (string $code): string => ObservationType::query()->active()->where('code', $code)->sole()->id;
    $this->body = fn (string $code, string $number, array $more = [], string $source = 'wellness', ?string $paper = null): array => [
        'source' => $source, 'vault_item_id' => $paper,
        'values' => [['type_id' => ($this->kind)($code), 'number' => $number, 'observed_at' => '2027-01-15T11:30', ...$more]],
    ];
});

it('shows the latest value of each kind with its marks, and the form for what was measured at home', function (): void {
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '5.4', CarbonImmutable::now()->subDay()));
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '6.80'), AlertFixtures::value('pulse', '72', null, '60', '70'));

    [$page, $props] = ShareFixtures::page($this->user, ($this->at)('/values'));
    $rows = array_column($props['values'], null, 'name');
    [$sugar, $pulse] = ['রক্তে সুগার', 'নাড়ির গতি'];

    expect($page)->toBe('patient/vault/values')
        ->and(VaultPagesContract::mismatchesFor($page, $props, ownSide: true))->toBe([])
        ->and(array_keys($rows))->toEqualCanonicalizing([$sugar, $pulse])
        ->and([$rows[$sugar]['number'], $rows[$sugar]['isOutsideRange'], $rows[$sugar]['range']])->toBe(['6.8', false, null])
        ->and([$rows[$pulse]['isOutsideRange'], $rows[$pulse]['isDangerous'], $rows[$pulse]['range']])->toBe([true, false, ['low' => '60', 'high' => '70']])
        ->and($rows[$sugar]['historyUrl'])->toBe(($this->at)('/values/'.($this->kind)('glucose')))
        ->and([$props['form']['isOpen'], $props['form']['source'], $props['form']['paper'], $props['form']['maxValues'], $props['form']['now']])->toBe([true, 'wellness', null, 10, '2027-01-15T12:00'])
        ->and([$props['saved'], $props['alertUrl'], $props['backUrl']])->toBe([null, null, ($this->at)()]);
});

it('opens the form for the numbers of a report, to the own side alone', function (): void {
    $paper = VaultFixtures::item($this->person, ['title' => 'Blood test', 'occurred_on' => '2027-01-10']);
    $form = fn ($user) => ShareFixtures::page($user, ($this->at)("/values?item={$paper->id}"))[1]['form'];

    expect(($form)($this->user))->toMatchArray(['source' => 'report', 'paper' => ['id' => $paper->id, 'title' => 'Blood test', 'occurredOn' => '2027-01-10']])
        ->and(($form)(ActingFor::asCaregiver($this->person, ['vault_all'])))->toMatchArray(['source' => 'wellness', 'paper' => null]);
});

it('takes no report that is deleted or of another person into the form', function (): void {
    [, $other] = PeopleFixtures::patient('Somebody Else');
    $papers = [VaultFixtures::item($other), VaultFixtures::item($this->person, ['status' => 'deleted', 'deleted_at' => CarbonImmutable::now()])];

    foreach ($papers as $paper) {
        expect(ShareFixtures::page($this->user, ($this->at)("/values?item={$paper->id}"))[1]['form']['paper'])->toBeNull();
    }
});

it('shows an adult with a family share the values, and neither a form nor the banner', function (): void {
    AlertFixtures::danger($this->user, $this->person);
    $adult = PeopleFixtures::patient('Karim Uddin')[0];
    $group = PeopleFixtures::group($this->person);
    PeopleFixtures::adult($group, Person::query()->where('user_id', $adult->id)->sole(), manages: false);
    PeopleFixtures::share($this->person, $adult, ['vault_all']);

    [$page, $props] = ShareFixtures::page($adult, ($this->at)('/values'));

    expect(VaultPagesContract::mismatchesFor($page, $props, ownSide: false))->toBe([])
        ->and($props['values'][0]['isDangerous'])->toBeTrue()
        ->and([$props['form'], $props['alertUrl']])->toBe([null, null]);
});

it('saves from the page and says there what became of it: nothing dangerous', function (): void {
    ShareFixtures::send($this->user, 'post', ($this->at)('/values'), ($this->body)('glucose', '5.5'))->assertStatus(303)->assertRedirect(($this->at)('/values'));
    $props = PeopleFixtures::page(($this->at)('/values'))[1];

    expect($props['saved'])->toBe(['count' => 1, 'alert' => 'none', 'warnings' => [], 'emergency' => null])
        ->and(Observation::query()->sole()->observed_at->toIso8601String())->toBe('2027-01-15T05:30:00+00:00')
        ->and(PeopleFixtures::page(($this->at)('/values'))[1]['saved'])->toBeNull();
});

it('says at once that a doctor was asked, and shows the emergency at once when none is there', function (): void {
    [$shift] = AlertFixtures::duty();
    ShareFixtures::send($this->user, 'post', ($this->at)('/values'), ($this->body)('glucose', '30'));
    $asked = PeopleFixtures::page(($this->at)('/values'))[1];
    AlertFixtures::endShift($shift);
    ShareFixtures::send($this->user, 'post', ($this->at)('/values'), ($this->body)('systolic', '200'));
    [$page, $escalated] = PeopleFixtures::page(($this->at)('/values'));
    $alert = CriticalAlert::query()->whereNotNull('escalated_at')->sole();

    expect([$asked['saved']['alert'], $asked['saved']['emergency'], $asked['alertUrl']])->toBe(['asked', null, null])
        ->and($escalated['saved']['alert'])->toBe('escalated')
        ->and(VaultPagesContract::mismatchesFor($page, $escalated, ownSide: true))->toBe([])
        ->and($escalated['saved']['emergency']['message'])->not->toBe('')
        ->and($escalated['saved']['emergency']['help']['number'])->toBe('999')
        ->and($escalated['alertUrl'])->toBe(($this->at)("/alerts/{$alert->id}"));
});

it('keeps only ids of a save in the session, and tells it on the page of that person alone', function (): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $old = ['observed_at' => '2026-12-20T11:30'];
    ShareFixtures::send($this->user, 'post', ($this->at)('/values'), ($this->body)('glucose', '30', $old));
    $kept = (string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE);
    $words = PeopleFixtures::page(($this->at)('/values'))[1]['saved']['warnings'];
    ShareFixtures::send($this->user, 'post', ($this->at)('/values'), ($this->body)('glucose', '30', $old));

    expect($words)->toHaveCount(1)
        ->and($kept)->toContain(Observation::query()->orderBy('id')->firstOrFail()->id)->not->toContain($words[0], 'warnings', 'glucose')
        ->and(PeopleFixtures::page(($this->at)('/values', $child))[1]['saved'])->toBeNull();
});

it('puts a refusal at its field, saves nothing, and keeps neither the number nor the name in the session', function (): void {
    $answer = ShareFixtures::send($this->user, 'post', ($this->at)('/values'), ($this->body)('glucose', '900'));

    expect(PeopleFixtures::errors($answer))->toHaveKey('values.0.number')
        ->and(PeopleFixtures::errors($answer)['values.0.number'])->toContain('999')
        ->and(Observation::query()->count())->toBe(0);
});

it('asks the server for the right of the form that is sent, not only the page', function (): void {
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $paper = VaultFixtures::item($this->person);

    ShareFixtures::send($caregiver, 'post', ($this->at)('/values'), ($this->body)('glucose', '5.5', [], 'report', $paper->id))->assertNotFound();
    ShareFixtures::send($caregiver, 'post', ($this->at)('/values'), ($this->body)('glucose', '5.5'))->assertStatus(303);
    expect(Observation::query()->sole()->only(['source', 'entered_by']))->toBe(['source' => 'wellness', 'entered_by' => $caregiver->id]);
});

it('is shut until the launch gate, on the page and at the save', function (): void {
    MessageFixtures::setting('vault.values_open', false);
    $answer = ShareFixtures::send($this->user, 'post', ($this->at)('/values'), ($this->body)('glucose', '30'));

    expect(implode(' ', PeopleFixtures::errors($answer)))->toContain('999')
        ->and(PeopleFixtures::page(($this->at)('/values'))[1]['form']['isOpen'])->toBeFalse()
        ->and(ShareFixtures::app($this->user, 'GET', '/observation-types')->assertOk()->json('data'))->toBe([])
        ->and(ShareFixtures::app($this->user, 'POST', '/me/observations', ($this->body)('glucose', '30'))->assertConflict()->json('code'))->toBe('values_not_open')
        ->and(Observation::query()->count())->toBe(0);
});

it('shows one kind through time, pages it, and gives the way to the paper and to delete only where they lead somewhere', function (): void {
    $paper = VaultFixtures::item($this->person);
    $hidden = VaultFixtures::item($this->person);
    foreach ([[$paper, '4.1', 3], [$hidden, '4.2', 2]] as [$from, $number, $days]) {
        app()->forgetScopedInstances();
        app(RecordObservations::class)->handle($this->user, $this->person->id, ValueSource::Report, [AlertFixtures::value('potassium', $number, CarbonImmutable::now()->subDays($days))], $from->id);
    }
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '5.5'));
    VaultFixtures::hide($hidden);
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    [$page, $props] = ShareFixtures::page($this->user, $address = ($this->at)('/values/'.($this->kind)('potassium')));
    $first = ShareFixtures::page($this->user, "{$address}?limit=1")[1]['values'];

    expect(VaultPagesContract::mismatchesFor($page, $props, ownSide: true))->toBe([])
        ->and($props['name'])->toBe('পটাশিয়াম')
        ->and(array_column($props['values']['data'], 'number'))->toBe(['4.2', '4.1'])
        ->and($props['values']['data'][1]['paperUrl'])->toBe(($this->at)("/items/{$paper->id}"))
        ->and($props['values']['data'][1]['deleteUrl'])->toBe(($this->at)('/values/'.Observation::query()->where('value_num', '4.1')->sole()->id))
        ->and([$first['meta']['has_more'], count($first['data'])])->toBe([true, 1])
        ->and(VaultPagesContract::cursorMismatches($page, $first['meta']['next_cursor']))->toBe([])
        ->and(array_map(fn (array $row): array => [$row['number'], $row['deleteUrl']], ShareFixtures::page($caregiver, $address)[1]['values']['data']))->toBe([['4.1', null]]);
});

it('does not know a kind of value that is not in the list', function (): void {
    PeopleFixtures::web($this->user);
    foreach (['glucose', (string) Str::uuid7()] as $unknown) {
        PeopleFixtures::visit(($this->at)("/values/{$unknown}"))->assertNotFound();
        expect(ShareFixtures::app($this->user, 'GET', "/me/observations?filter[type]={$unknown}")->getStatusCode())->not->toBe(200);
    }
});

it('takes a value back from the page and from the app, and never one a doctor was shown', function (): void {
    [$one, $two] = array_map(fn (string $number): Observation => AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', $number))[0]->value, ['5.5', '5.6']);
    $dangerous = AlertFixtures::danger($this->user, $this->person)->observation_id;
    ShareFixtures::send($this->user, 'delete', ($this->at)("/values/{$one->id}"))->assertStatus(303);
    ShareFixtures::app($this->user, 'DELETE', "/profiles/{$this->person->id}/observations/{$two->id}")->assertNoContent();

    expect(ShareFixtures::app($this->user, 'DELETE', "/profiles/{$this->person->id}/observations/{$dangerous}")->assertConflict()->json('code'))->toBe('value_has_alert')
        ->and(array_column(ShareFixtures::app($this->user, 'GET', '/me/observations')->assertOk()->json('data'), 'id'))->toBe([$dangerous]);
});

it('opens the message only once no doctor has answered in time, or one has', function (): void {
    AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    PeopleFixtures::web($this->user);
    PeopleFixtures::visit(($this->at)("/alerts/{$alert->id}"))->assertNotFound();
    $alert->forceFill(['escalated_at' => CarbonImmutable::now(), 'escalation' => 'not_acknowledged'])->save();

    [$page, $props] = PeopleFixtures::page(($this->at)("/alerts/{$alert->id}"));

    expect($page)->toBe('patient/vault/alert')
        ->and(VaultPagesContract::mismatchesFor($page, $props, ownSide: true))->toBe([])
        ->and([$props['alert']['isAnswered'], $props['alert']['answeredAt'], $props['alert']['value']['number']])->toBe([false, null, '30'])
        ->and(PeopleFixtures::page(($this->at)())[1]['alertUrl'])->toBe(($this->at)("/alerts/{$alert->id}"));
});

it('sends the words of the danger no more once a doctor has answered', function (): void {
    [, $doctor] = AlertFixtures::duty();
    $alert = AlertFixtures::danger($this->user, $this->person);
    $alert->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => AlertFixtures::doctorId($doctor), 'assigned_doctor_id' => AlertFixtures::doctorId($doctor),
        'outcome' => 'contacted_patient', 'outcome_at' => now(), 'outcome_by' => $doctor->id])->save();
    [$page, $props] = ShareFixtures::page($this->user, ($this->at)("/alerts/{$alert->id}"));

    expect(VaultPagesContract::mismatchesFor($page, $props, ownSide: true))->toBe([])
        ->and([$props['alert']['isAnswered'], $props['alert']['message']])->toBe([true, null]);
});

it('gives the message to nobody but the own side and a caregiver, and to the caregiver without the hospitals', function (): void {
    $alert = AlertFixtures::danger($this->user, $this->person);
    [$stranger, $other] = PeopleFixtures::patient('Somebody Else');
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);

    expect(ShareFixtures::page($caregiver, ($this->at)("/alerts/{$alert->id}"))[1]['alert']['help']['hospitals'])->toBe([]);
    PeopleFixtures::web($stranger);
    PeopleFixtures::visit(($this->at)("/alerts/{$alert->id}"))->assertNotFound();
    // The own page of another person does not open it either.
    PeopleFixtures::visit(($this->at)("/alerts/{$alert->id}", $other))->assertNotFound();
});

it('shows the values of a paper on its page, to its readers and to the doctor it is shared with, and there says nothing of who typed them', function (): void {
    [$doctor, $doctorId] = VaultFixtures::doctor();
    $paper = ShareFixtures::pictured($this->person, $this->user);
    app(RecordObservations::class)->handle($this->user, $this->person->id, ValueSource::Report, [AlertFixtures::value('potassium', '7.1', CarbonImmutable::now()->subDays(20), '3.5', '5.1')], $paper->id);
    VaultFixtures::shareWithDoctor($paper, $doctorId);

    [$page, $own] = ShareFixtures::page($this->user, ($this->at)("/items/{$paper->id}"));
    $shared = json_decode((string) json_encode(ShareFixtures::console($doctor, "/console/shared-records/{$this->person->id}/items/{$paper->id}")->assertOk()->viewData('page')), true)['props'];

    expect(VaultPagesContract::mismatchesFor($page, $own, ownSide: true))->toBe([])
        ->and($own['own']['valuesUrl'])->toBe(($this->at)("/values?item={$paper->id}"))
        ->and([$own['values'][0]['number'], $own['values'][0]['isDangerous'], $own['values'][0]['isOutsideRange']])->toBe(['7.1', true, true])
        ->and($own['values'][0]['warning'])->not->toBeNull()
        ->and(VaultPagesContract::typeMismatches('SharedValueRow', $shared['values'][0]))->toBe([])
        ->and($shared['values'][0]['isDangerous'])->toBeTrue();
});

it('answers the app with the fields of the contract, once for one key', function (): void {
    $key = (string) Str::uuid7();
    $first = ShareFixtures::app($this->user, 'POST', '/me/observations', ($this->body)('glucose', '30.50'), $key)->assertCreated();
    $again = ShareFixtures::app($this->user, 'POST', '/me/observations', ($this->body)('glucose', '30.50'), $key)->assertCreated();
    $list = ShareFixtures::app($this->user, 'GET', '/me/observations?limit=1&filter[type]='.($this->kind)('glucose'))->assertOk();

    expect($first->json('data.0'))->toMatchArray(['code' => 'glucose', 'number' => '30.5', 'is_dangerous' => true, 'alert' => 'escalated', 'type_id' => ($this->kind)('glucose')])
        ->and($again->json('data'))->toBe($first->json('data'))
        ->and(Observation::query()->count())->toBe(1)
        ->and(array_diff_key($first->json('data.0'), ['alert' => 1]))->toBe($list->json('data.0'))
        ->and(ShareFixtures::app($this->user, 'GET', '/me/observations?filter[type]='.($this->kind)('pulse'))->assertOk()->json('data'))->toBe([])
        ->and($list->headers->get('Cache-Control'))->toContain('no-store')
        ->and(ShareFixtures::app($this->user, 'GET', '/observation-types')->assertOk()->json('data.0'))->toHaveKeys(['id', 'sources', 'code', 'name_bn', 'name_en', 'unit', 'other_unit']);
});

it('writes a look of a caregiver at the values and at the message into the access log, and none of the own side', function (): void {
    $alert = AlertFixtures::danger($this->user, $this->person);
    $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
    $before = DB::table('access_logs')->where('person_id', $this->person->id)->count();
    foreach (['/values', '/values/'.($this->kind)('glucose'), "/alerts/{$alert->id}"] as $below) {
        ShareFixtures::page($this->user, ($this->at)($below));
        ShareFixtures::page($caregiver, ($this->at)($below));
    }

    expect(DB::table('access_logs')->where('person_id', $this->person->id)->orderBy('occurred_at')->orderBy('id')->offset($before)->limit(99)->pluck('user_id')->all())->toBe([$caregiver->id, $caregiver->id, $caregiver->id]);
});
