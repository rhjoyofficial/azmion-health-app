<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Models\DoctorFeeOffer;
use App\Modules\Payments\Support\DoctorFeesTab;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\FactorsFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfferTemplates;
use Tests\Support\SettingsFixtures;

/*
 * The addresses of the prices and of the talk about a doctor's fee (the route table of plan-WP-11; decisions 21, 26, 29 and
 * 30): who gets in, what they are told, and what a page is given. The rules themselves are in FeeTest and FeeOfferTest.
 */

beforeEach(function (): void {
    SettingsFixtures::bootRoutes();
    OfferTemplates::add();
    Queue::fake();
    $this->speciality = Speciality::factory()->create(['name_en' => 'Heart', 'name_bn' => 'হৃদরোগ']);
    $this->login = FactorsFixtures::user(['DOC'], kind: 'doctor');
    $this->doctor = FeeFixtures::doctor(speciality: $this->speciality, login: $this->login);
    $this->general = FeeFixtures::price($this->speciality->id, 500);
});

function feec_as_doctor(User $user): void
{
    test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
}

/** @return array<string, array{0: string, 1: Closure(object): string, 2: array<string, mixed>}> every write of the fee desk */
function feec_desk_writes(): array
{
    // A price goes only while its day lies ahead of the real clock of the database, so the ones to withdraw begin in ten years.
    $day = '2027-02-01';

    return [
        'price of a speciality' => ['post', fn (object $t): string => "/admin/specialities/{$t->speciality->id}/fees", ['booking_kind' => 'instant', 'mode' => 'video', 'fee_taka' => 400]],
        'price of a doctor' => ['post', fn (object $t): string => "/admin/doctors/{$t->doctor->id}/fees", ['booking_kind' => 'scheduled', 'mode' => 'audio', 'fee_taka' => 400, 'speciality_id' => 'SPECIALITY']],
        'withdraw a price of a speciality' => ['delete', fn (object $t): string => "/admin/specialities/{$t->speciality->id}/fees/".FeeFixtures::price($t->speciality->id, 600, from: '2037-02-01 00:00:00+00', values: ['mode' => 'audio'])->id, []],
        'withdraw a price of a doctor' => ['delete', fn (object $t): string => "/admin/doctors/{$t->doctor->id}/fees/".FeeFixtures::price($t->speciality->id, 600, $t->doctor->id, '2037-02-01 00:00:00+00')->id, []],
        'offer' => ['post', fn (object $t): string => "/admin/doctors/{$t->doctor->id}/fee-offers", ['mode' => 'video', 'fee_taka' => 700, 'applies_from' => $day]],
        'answer' => ['post', fn (object $t): string => "/admin/doctors/{$t->doctor->id}/fee-offers/".feec_open_offer($t->doctor->id, $t->speciality->id, 'doctor', $t->login)->id.'/answer', ['answer' => 'accept']],
        'withdraw an offer' => ['delete', fn (object $t): string => "/admin/doctors/{$t->doctor->id}/fee-offers/".feec_open_offer($t->doctor->id, $t->speciality->id, 'admin', AccessFixtures::staff(['ADM']))->id, []],
    ];
}

function feec_open_offer(string $doctorId, string $specialityId, string $side, User $maker, array $values = []): DoctorFeeOffer
{
    return DoctorFeeOffer::factory()->create([
        'doctor_id' => $doctorId, 'speciality_id' => $specialityId, 'made_by_side' => $side, 'made_by' => $maker->id, 'mode' => 'video',
        'fee_taka' => 800, 'applies_from' => $side === 'admin' ? '2027-02-01' : null, ...$values,
    ]);
}

describe('every write of the fee desk', function (): void {
    it('is done by an admin who gave the PIN again, with a reason, and goes back', function (string $verb, Closure $url, array $body): void {
        SettingsFixtures::adminLogin(['ADM'], stepUp: true);
        $url = $url($this);
        $body = array_map(fn (mixed $value): mixed => $value === 'SPECIALITY' ? $this->speciality->id : $value, $body);

        $this->{$verb.'Json'}($url, $body)->assertStatus(422)->assertJsonStructure(['errors' => ['reason']]);
        $this->{$verb.'Json'}($url, [...$body, 'reason' => str_repeat('a', 501)])->assertStatus(422);
        $this->{$verb.'Json'}($url, [...$body, 'reason' => ' Board decision '])->assertStatus(303);
        expect(DB::table('audit_logs')->where('reason', 'Board decision')->count())->toBeGreaterThan(0);
    })->with(feec_desk_writes());

    it('asks an admin without a fresh PIN for it, and nothing is written', function (string $verb, Closure $url, array $body): void {
        SettingsFixtures::adminLogin(['ADM']);
        $body = array_map(fn (mixed $value): mixed => $value === 'SPECIALITY' ? $this->speciality->id : $value, $body);
        $url = $url($this);
        $before = [DB::table('fee_schedules')->count(), DB::table('doctor_fee_offers')->count(), DB::table('audit_logs')->where('action', 'like', 'fee%')->count()];

        $this->{$verb.'Json'}($url, [...$body, 'reason' => 'Board decision'])->assertForbidden()->assertJsonPath('code', 'step_up_required');
        expect([DB::table('fee_schedules')->count(), DB::table('doctor_fee_offers')->count(), DB::table('audit_logs')->where('action', 'like', 'fee%')->count()])->toBe($before);
    })->with(feec_desk_writes());

    it('is closed to every other role, to a doctor and to a guest', function (string $verb, Closure $url, array $body): void {
        $url = $url($this);
        $this->{$verb.'Json'}($url, $body)->assertUnauthorized();
        foreach (['ML', 'OPS', 'FIN'] as $role) {
            SettingsFixtures::adminLogin([$role], stepUp: true);
            $this->{$verb.'Json'}($url, [...$body, 'reason' => 'Why'])->assertForbidden();
        }
        feec_as_doctor($this->login);
        expect($this->{$verb.'Json'}($url, [...$body, 'reason' => 'Why'])->status())->toBeIn([401, 403, 404]);
    })->with(feec_desk_writes());
});

it('finds a price and an offer only through the record they belong to', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $other = FeeFixtures::doctor(speciality: $this->speciality);
    $ofDoctor = FeeFixtures::price($this->speciality->id, 600, $this->doctor->id, '2027-02-01 00:00:00+00');
    $ofSpeciality = FeeFixtures::price($this->speciality->id, 600, from: '2027-02-01 00:00:00+00', values: ['mode' => 'audio']);
    $offer = feec_open_offer($this->doctor->id, $this->speciality->id, 'doctor', $this->login);

    foreach ([
        "/admin/specialities/{$this->speciality->id}/fees/{$ofDoctor->id}", "/admin/doctors/{$this->doctor->id}/fees/{$ofSpeciality->id}",
        "/admin/doctors/{$other->id}/fees/{$ofDoctor->id}", "/admin/doctors/{$other->id}/fee-offers/{$offer->id}", '/admin/doctors/not-an-id/fees/'.$ofDoctor->id,
    ] as $url) {
        $this->deleteJson($url, ['reason' => 'Why'])->assertNotFound();
    }
    $this->postJson("/admin/doctors/{$other->id}/fee-offers/{$offer->id}/answer", ['answer' => 'decline', 'reason' => 'Why'])->assertNotFound();
    $this->postJson('/admin/doctors/'.fake()->uuid().'/fees', ['speciality_id' => $this->speciality->id, 'booking_kind' => 'scheduled', 'mode' => 'video', 'fee_taka' => 400, 'reason' => 'Why'])->assertNotFound();
    $this->postJson('/admin/specialities/'.fake()->uuid().'/fees', ['booking_kind' => 'scheduled', 'mode' => 'video', 'fee_taka' => 400, 'reason' => 'Why'])->assertNotFound();
});

it('takes whole taka only and names the field of every other mistake', function (array $body, array $fields): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $answer = $this->postJson("/admin/specialities/{$this->speciality->id}/fees", ['booking_kind' => 'scheduled', 'mode' => 'audio', 'fee_taka' => 400, 'reason' => 'Why', ...$body])->assertStatus(422);

    expect(array_keys($answer->json('errors')))->toBe($fields)
        ->and(DB::table('fee_schedules')->count())->toBe(1);
})->with([
    'part of a taka' => [['fee_taka' => 400.5], ['fee_taka']],
    'part of a taka as text' => [['fee_taka' => '400.50'], ['fee_taka']],
    'words' => [['fee_taka' => 'four hundred'], ['fee_taka']],
    'far too many digits' => [['fee_taka' => '99999999999999999999999'], ['fee_taka']],
    'below the smallest' => [['fee_taka' => 49], ['fee_taka']],
    'above the largest' => [['fee_taka' => 5001], ['fee_taka']],
    'a kind without a price' => [['booking_kind' => 'referral'], ['booking_kind']],
    'a mode that is not there' => [['mode' => 'chat'], ['mode']],
    'yesterday' => [['starts_on' => '2027-01-14'], ['starts_on']],
    'no day' => [['starts_on' => '2027-02-30'], ['starts_on']],
    'a speciality in the body' => [['speciality_id' => '0190aaaa-0000-7000-8000-000000000001'], ['speciality_id']],
]);

it('tells a form in words what is wrong and never flashes what was typed', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    FeeFixtures::price($this->speciality->id, 600, from: '2027-02-01 00:00:00+00', values: ['mode' => 'audio']);
    $answer = $this->withHeaders(SettingsFixtures::inertia('/admin/specialities'))
        ->post("/admin/specialities/{$this->speciality->id}/fees", ['booking_kind' => 'scheduled', 'mode' => 'audio', 'fee_taka' => 400, 'starts_on' => '2027-02-10', 'reason' => 'Private words']);

    $answer->assertStatus(303)->assertRedirect('/admin/specialities')->assertSessionHasErrors('form');
    expect(json_encode(session()->all()))->not->toContain('Private words');
});

describe('the fees tab of a doctor', function (): void {
    beforeEach(function (): void {
        $this->tab = fn (User $reader, ?string $doctorId = null): array => app(DoctorFeesTab::class)->props($reader, $doctorId ?? $this->doctor->id);
        $this->admin = SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    });

    it('holds exactly the contract: own prices beside the general ones, the talk, and what can be done now', function (): void {
        FeeFixtures::practises($this->doctor, $second = Speciality::factory()->create());
        FeeFixtures::price($this->speciality->id, 700, $this->doctor->id);
        $waiting = FeeFixtures::price($this->speciality->id, 900, $this->doctor->id, '2027-02-01 00:00:00+00', ['mode' => 'audio']);
        FeeFixtures::price($this->speciality->id, 450, from: '2027-03-01 00:00:00+00', values: ['mode' => 'audio']);
        FeeFixtures::price($this->speciality->id, 999, FeeFixtures::doctor(speciality: $this->speciality)->id);
        $offer = feec_open_offer($this->doctor->id, $this->speciality->id, 'doctor', $this->login, ['note' => 'For the evenings']);
        $tab = ($this->tab)($this->admin);

        expect(DoctorsPagesContract::typeMismatches('DoctorFeesTab', $tab))->toBe([])
            ->and(array_column($tab['specialities'], 'isPrimary', 'id'))->toBe([$this->speciality->id => true, $second->id => false])
            ->and(array_column($tab['specialities'][0]['ownFees'], 'feeTaka'))->toBe([700, 900])
            ->and($tab['specialities'][0]['ownFees'][1]['withdraw']['url'])->toBe(url("/admin/doctors/{$this->doctor->id}/fees/{$waiting->id}"))
            ->and($tab['specialities'][0]['specialityFees'])->toBe([['kind' => 'scheduled', 'mode' => 'video', 'feeTaka' => 500]]) // only what applies now
            ->and($tab['threads'])->toBe([[
                'id' => $offer->thread_id, 'speciality' => ['bn' => 'হৃদরোগ', 'en' => 'Heart'], 'mode' => 'video',
                'steps' => [[
                    'id' => $offer->id, 'madeBy' => 'doctor', 'feeTaka' => 800, 'appliesFrom' => null, 'note' => 'For the evenings', 'status' => 'open',
                    'madeAt' => $offer->created_at->utc()->toIso8601ZuluString(), 'answeredAt' => null, 'answerReason' => null, 'feeWithdrawnAt' => null,
                ]],
            ]])
            ->and($tab['actions'])->toBe([
                'setFee' => ['url' => url("/admin/doctors/{$this->doctor->id}/fees"), 'stepUp' => true],
                'makeOffer' => null,
                'answerOffer' => ['url' => url("/admin/doctors/{$this->doctor->id}/fee-offers/{$offer->id}/answer"), 'stepUp' => true],
                'withdrawOffer' => null,
            ]);
    });

    it('keeps a speciality the doctor no longer has as long as an own price is there, so it can be withdrawn', function (): void {
        $lost = Speciality::factory()->create(['name_en' => 'Skin', 'name_bn' => 'ত্বক']);
        FeeFixtures::price($lost->id, 300);
        $waiting = FeeFixtures::price($lost->id, 900, $this->doctor->id, '2037-02-01 00:00:00+00');
        FeeFixtures::price(Speciality::factory()->create()->id, 800, $this->doctor->id, '2026-01-01 00:00:00+00', ['valid_to' => '2026-12-01 00:00:00+00']); // over: history
        $tab = ($this->tab)($this->admin);

        expect(DoctorsPagesContract::typeMismatches('DoctorFeesTab', $tab))->toBe([])
            ->and(array_column($tab['specialities'], 'isCurrent', 'id'))->toBe([$this->speciality->id => true, $lost->id => false])
            ->and($tab['specialities'][1]['name'])->toBe(['bn' => 'ত্বক', 'en' => 'Skin'])
            ->and($tab['specialities'][1]['isPrimary'])->toBeFalse()
            ->and($tab['specialities'][1]['specialityFees'])->toBe([]) // no patient pays it to this doctor
            ->and(array_column($tab['specialities'][1]['ownFees'], 'id'))->toBe([$waiting->id]);

        $this->deleteJson($tab['specialities'][1]['ownFees'][0]['withdraw']['url'], ['reason' => 'Not theirs any more'])->assertStatus(303);
        expect(array_column(($this->tab)($this->admin)['specialities'], 'id'))->toBe([$this->speciality->id])
            ->and(DB::table('fee_schedules')->where('id', $waiting->id)->exists())->toBeFalse();
    });

    it('offers what the status allows', function (string $status, ?string $offerOf, array $possible): void {
        $doctor = FeeFixtures::doctor($status, $this->speciality);
        if ($offerOf !== null) {
            feec_open_offer($doctor->id, $this->speciality->id, $offerOf, $this->login);
        }
        expect(array_keys(array_filter(($this->tab)($this->admin, $doctor->id)['actions'])))->toBe($possible);
    })->with([
        ['approved', null, ['setFee', 'makeOffer']], ['applied', null, ['makeOffer']], ['suspended', null, []], ['rejected', null, []],
        ['approved', 'admin', ['setFee', 'withdrawOffer']], ['suspended', 'doctor', ['answerOffer']],
    ]);

    it('on the own record is there to read and has no button', function (): void {
        FeeFixtures::price($this->speciality->id, 900, $this->doctor->id, '2027-02-01 00:00:00+00');
        $self = $this->doctor->user;
        $tab = ($this->tab)($self);

        expect(array_filter($tab['actions']))->toBe([])
            ->and($tab['specialities'][0]['ownFees'][0]['withdraw'])->toBeNull();
    });
});
