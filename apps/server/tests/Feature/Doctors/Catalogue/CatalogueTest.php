<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Ui\Words;
use App\Modules\Doctors\Actions\Catalogue\SaveDepartment;
use App\Modules\Doctors\Actions\Catalogue\SaveSpeciality;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Models\Department;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\FactorsFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Departments and specialities on AD-13 (plan-WP-11 decision 25): added, renamed, switched off, never deleted. The medical
 * lead and the admin manage them; whoever sets fees sees the prices and not the list.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    Queue::fake();
    $this->department = Department::factory()->create(['name_en' => 'Medicine', 'name_bn' => 'মেডিসিন', 'sort' => 1, 'is_active' => true]);
    $this->gp = Speciality::factory()->gp()->create(['department_id' => $this->department->id, 'name_en' => 'General practice', 'name_bn' => 'সাধারণ চিকিৎসা']);
    $this->heart = Speciality::factory()->create(['department_id' => $this->department->id, 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ', 'slug' => 'heart', 'sort' => 2]);
});

/** @param array<string, mixed> $with */
function feec_speciality_values(Speciality $speciality, array $with = []): array
{
    return [...$speciality->fresh()->only(['name_en', 'name_bn', 'department_id', 'is_gp', 'sort', 'is_active']), ...$with];
}

/** @param array<string, mixed> $with */
function feec_save_speciality(Speciality $speciality, array $with, ?string $reason = null): void
{
    app(SaveSpeciality::class)->update($speciality->id, feec_speciality_values($speciality, $with), (string) ETag::of('specialities', $speciality->id), $reason);
}

/** @return array<string, list<string>> */
function feec_refused(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

function feec_page(mixed $test): TestResponse
{
    return $test->withHeaders(SettingsFixtures::inertia())->get('/admin/specialities');
}

describe('a speciality', function (): void {
    it('is added with a slug made once from the English name; a rename keeps the slug', function (): void {
        $first = app(SaveSpeciality::class)->create(['name_en' => 'Skin & Hair', 'name_bn' => 'চর্ম ও চুল', 'department_id' => $this->department->id, 'is_gp' => false, 'sort' => 3, 'is_active' => true]);
        feec_save_speciality($first, ['name_en' => 'Dermatology']);
        $second = app(SaveSpeciality::class)->create(['name_en' => 'Skin hair', 'name_bn' => 'চর্ম', 'department_id' => $this->department->id, 'is_gp' => false, 'sort' => 4, 'is_active' => true]);

        expect([$first->slug, $first->fresh()->slug, $first->fresh()->name_en, $second->slug])->toBe(['skin-hair', 'skin-hair', 'Dermatology', 'skin-hair-2'])
            ->and(json_decode(AccessFixtures::audits('speciality.updated')[0]->after, true))->toMatchArray(['name_en' => 'Dermatology'])
            ->and(AccessFixtures::audits('speciality.created'))->toHaveCount(2);
    });

    it('can not have the name of another one in either language, whatever the capitals', function (string $field, string $name): void {
        expect(feec_refused(fn () => feec_save_speciality($this->heart, [$field => $name])))->toBe([$field => [Words::get('fees.error.name_taken')]]);
    })->with([['name_en', 'general PRACTICE'], ['name_bn', 'সাধারণ চিকিৎসা']]);

    it('stays while a working doctor has it as the primary one, and the answer says how many', function (string $status, bool $isPrimary, bool $blocks): void {
        $doctor = FeeFixtures::doctor($status, $isPrimary ? $this->heart : $this->gp);
        if (! $isPrimary) {
            FeeFixtures::practises($doctor, $this->heart);
        }

        expect(feec_refused(fn () => feec_save_speciality($this->heart, ['is_active' => false], 'Nobody asks for it')))
            ->toBe($blocks ? ['is_active' => [Words::get('fees.error.speciality_in_use', ['n' => 1])]] : [])
            ->and($this->heart->fresh()->is_active)->toBe($blocks);
    })->with([
        ['approved', true, true], ['suspended', true, true], ['applied', true, false], ['left', true, false], ['approved', false, false],
    ]);

    it('for general practice always leaves one', function (): void {
        foreach (['is_active', 'is_gp'] as $field) {
            expect(feec_refused(fn () => feec_save_speciality($this->gp, [$field => false], 'Why')))->toBe([$field => [Words::get('fees.error.last_gp')]]);
        }
        Speciality::factory()->gp()->create(['department_id' => $this->department->id, 'is_active' => false]);
        expect(feec_refused(fn () => feec_save_speciality($this->gp, ['is_active' => false], 'Why')))->toHaveKey('is_active');
        Speciality::factory()->gp()->create(['department_id' => $this->department->id]);
        feec_save_speciality($this->gp, ['is_active' => false], 'Two of them');
        expect($this->gp->fresh()->is_active)->toBeFalse()
            ->and(AccessFixtures::audits('speciality.switched_off')[0]->reason)->toBe('Two of them');
    });

    it('is switched off with a reason only', function (): void {
        expect(array_keys(feec_refused(fn () => feec_save_speciality($this->heart, ['is_active' => false], '  '))))->toBe(['reason'])
            ->and($this->heart->fresh()->is_active)->toBeTrue();
    });

    it('is never active inside a department that is off or not there', function (): void {
        $off = Department::factory()->create(['is_active' => false]);
        expect(array_keys(feec_refused(fn () => feec_save_speciality($this->heart, ['department_id' => $off->id]))))->toBe(['department_id'])
            ->and(array_keys(feec_refused(fn () => feec_save_speciality($this->heart, ['department_id' => fake()->uuid()]))))->toBe(['department_id']);
    });

    it('that goes on or off has the free times of every doctor who uses it follow', function (): void {
        FeeFixtures::practises($linked = FeeFixtures::doctor(speciality: $this->gp), $this->heart);
        CalendarFixtures::block(($inPlan = FeeFixtures::doctor(speciality: $this->gp))->id, 7, '09:00', '10:00', values: ['speciality_id' => $this->heart->id]);
        CalendarFixtures::exception(($inExtra = FeeFixtures::doctor(speciality: $this->gp))->id, 'extra_hours', '2027-01-20 09:00', '2027-01-20 10:00', ['speciality_id' => $this->heart->id]);
        FeeFixtures::doctor(speciality: $this->gp);

        feec_save_speciality($this->heart, ['sort' => 9]);
        Queue::assertNothingPushed();
        feec_save_speciality($this->heart, ['is_active' => false], 'Pause');
        expect(Queue::pushed(ReconcileDoctorSlotsJob::class)->map(fn (ReconcileDoctorSlotsJob $job): string => $job->doctorId)->all())
            ->toEqualCanonicalizing([$linked->id, $inPlan->id, $inExtra->id]);
    });

    it('that goes on again makes an approved doctor bookable who has it as the primary one', function (): void {
        $doctor = CalendarFixtures::doctor();
        $primary = Speciality::query()->findOrFail(CalendarFixtures::primary($doctor));
        DB::table('specialities')->where('id', $primary->id)->update(['is_active' => false]);
        DB::table('doctors')->where('id', $doctor)->update(['is_bookable' => false]);
        feec_save_speciality($primary, ['is_active' => true]);

        expect(DB::table('doctors')->where('id', $doctor)->value('is_bookable'))->toBeTrue()
            ->and(AccessFixtures::audits('speciality.switched_on'))->toHaveCount(1);
    });

    it('saved from an old page is refused, and a save that changes nothing writes nothing', function (): void {
        $page = (string) ETag::of('specialities', $this->heart->id);
        feec_save_speciality($this->heart, []);
        expect(ETag::of('specialities', $this->heart->id))->toBe($page)->and(AccessFixtures::audits('speciality.updated'))->toBe([]);

        feec_save_speciality($this->heart, ['sort' => 5]);
        expect(fn () => app(SaveSpeciality::class)->update($this->heart->id, feec_speciality_values($this->heart, ['sort' => 6]), $page, null))->toThrow(StaleWrite::class)
            ->and($this->heart->fresh()->sort)->toBe(5);
    });

    it('needs an English name a link can be made of', function (): void {
        expect(array_keys(feec_refused(fn () => app(SaveSpeciality::class)->create(['name_en' => '***', 'name_bn' => 'তারা', 'department_id' => $this->department->id, 'is_gp' => false, 'sort' => 1, 'is_active' => true]))))
            ->toBe(['name_en']);
    });
});

it('switches a department off only when no active speciality is left in it', function (): void {
    $save = fn (array $with, ?string $reason = null) => app(SaveDepartment::class)->update($this->department->id,
        [...$this->department->fresh()->only(['name_en', 'name_bn', 'sort', 'is_active']), ...$with], (string) ETag::of('departments', $this->department->id), $reason);

    expect(feec_refused(fn () => $save(['is_active' => false], 'Closing')))->toBe(['is_active' => [Words::get('fees.error.department_in_use', ['n' => 2])]]);
    DB::table('specialities')->update(['is_active' => false]);
    expect(array_keys(feec_refused(fn () => $save(['is_active' => false]))))->toBe(['reason']);
    $save(['is_active' => false], 'Closing');
    $save(['name_en' => 'Internal medicine']);

    expect($this->department->fresh()->only(['name_en', 'is_active']))->toBe(['name_en' => 'Internal medicine', 'is_active' => false])
        ->and(AccessFixtures::audits('department.switched_off')[0]->reason)->toBe('Closing')
        ->and(AccessFixtures::audits('department.updated'))->toHaveCount(1)
        ->and(array_keys(feec_refused(fn () => app(SaveDepartment::class)->create(['name_en' => 'internal medicine', 'name_bn' => 'অন্য', 'sort' => 1, 'is_active' => true]))))->toBe(['name_en']);
});

describe('the routes', function (): void {
    it('open for the medical lead and the admin; the prices only for whoever sets them', function (string $role, int $page, int $write, array $blocks): void {
        SettingsFixtures::adminLogin([$role]);
        $answer = feec_page($this);
        $save = $this->patchJson("/admin/specialities/{$this->heart->id}", [...feec_speciality_values($this->heart, ['sort' => 7]), 'version' => ETag::of('specialities', $this->heart->id)]);

        expect($answer->status())->toBe($page)
            ->and($page === 200 ? array_keys(array_filter($answer->json('props') === null ? [] : ['catalogue' => $answer->json('props.catalogue'), 'fees' => $answer->json('props.fees')])) : [])->toBe($blocks)
            ->and($save->status())->toBe($write)
            ->and($this->heart->fresh()->sort)->toBe($write === 303 ? 7 : 2);
    })->with([
        'ML' => ['ML', 200, 303, ['catalogue']],
        'ADM' => ['ADM', 200, 303, ['catalogue', 'fees']],
        'OPS' => ['OPS', 403, 404, []],
        'FIN' => ['FIN', 403, 404, []],
    ]);

    it('with the fee key alone show the prices and not the list, and that key saves no speciality', function (): void {
        SettingsFixtures::adminLogin(['OPS']);
        FactorsFixtures::permissions(['payments.settings.change']);
        $answer = feec_page($this)->assertOk();

        expect($answer->json('props.catalogue'))->toBeNull()
            ->and($answer->json('props.fees.grids'))->toHaveCount(2);
        $this->postJson('/admin/departments', ['name_en' => 'X ray', 'name_bn' => 'এক্স রে', 'sort' => 1, 'is_active' => true])->assertForbidden();
    });

    it('send exactly the page of the contract, never cached', function (): void {
        SettingsFixtures::adminLogin(['ADM']);
        FeeFixtures::doctor(speciality: $this->heart);
        FeeFixtures::price($this->gp->id, 500);
        $future = FeeFixtures::price($this->gp->id, 700, from: '2027-01-31 18:00:00+00', values: ['mode' => 'audio']);
        FeeFixtures::price($this->gp->id, 300, FeeFixtures::doctor(speciality: $this->gp)->id);
        $answer = feec_page($this)->assertOk();
        $props = $answer->json('props');

        expect($answer->json('component'))->toBe('admin/specialities/index')
            ->and(DoctorsPagesContract::mismatches('admin/specialities/index', ['catalogue' => $props['catalogue'], 'fees' => $props['fees']]))->toBe([])
            ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
            ->and(array_column($props['catalogue']['specialities'], 'primaryDoctorCount', 'id'))->toBe([$this->gp->id => 1, $this->heart->id => 1])
            ->and($props['catalogue']['departments'][0]['version'])->toBe(ETag::of('departments', $this->department->id));

        [$gp, $heart] = $props['fees']['grids'];
        expect(array_column($gp['fees'], 'feeTaka'))->toBe([500, 700]) // never the price of one doctor
            ->and($gp['fees'][1])->toBe([
                'id' => $future->id, 'kind' => 'scheduled', 'mode' => 'audio', 'feeTaka' => 700, 'validFrom' => '2027-01-31T18:00:00Z', 'isFuture' => true,
                'withdraw' => ['url' => url("/admin/specialities/{$this->gp->id}/fees/{$future->id}"), 'stepUp' => true],
            ])
            ->and([$gp['fees'][0]['isFuture'], $gp['fees'][0]['withdraw']])->toBe([false, null])
            ->and([$gp['isScheduledFeeMissing'], $heart['isScheduledFeeMissing']])->toBe([false, true])
            ->and($props['fees']['bounds'])->toBe(['minTaka' => 50, 'maxTaka' => 5000])
            ->and($props['fees']['startDays'])->toBe(['first' => '2027-01-15', 'last' => '2028-01-16']);
    });

    it('take a new department and a new speciality, refuse a slug and a short name, and name each field', function (): void {
        SettingsFixtures::adminLogin(['ML']);
        $this->postJson('/admin/departments', ['name_en' => 'Children', 'name_bn' => 'শিশু', 'sort' => 2, 'is_active' => true])->assertStatus(303);
        $department = Department::query()->where('name_en', 'Children')->sole();
        $values = ['name_en' => 'Newborn', 'name_bn' => 'নবজাতক', 'department_id' => $department->id, 'is_gp' => false, 'sort' => 1, 'is_active' => true];
        $this->postJson('/admin/specialities', [...$values, 'slug' => 'chosen-by-hand'])->assertStatus(303);

        expect(Speciality::query()->where('name_en', 'Newborn')->sole()->slug)->toBe('newborn');
        $this->postJson('/admin/specialities', [...$values, 'name_en' => 'N', 'name_bn' => str_repeat('ন', 81), 'sort' => 1.5, 'department_id' => 'x'])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['name_en', 'name_bn', 'sort', 'department_id']]);
        $this->patchJson('/admin/specialities/'.fake()->uuid(), [...$values, 'version' => 'x'])->assertNotFound();
        $this->patchJson("/admin/specialities/{$this->heart->id}", $values)->assertStatus(422)->assertJsonStructure(['errors' => ['version']]);
    });
});
