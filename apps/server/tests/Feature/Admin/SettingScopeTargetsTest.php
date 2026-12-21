<?php

declare(strict_types=1);

use App\Core\Settings\ScopeTargetDirectory;
use App\Core\Settings\ScopeType;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Support\AreaScopeTargets;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DoctorScopeTargets;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\RoleScopeTargets;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 decision 6: the editor's scope picker. The module that owns each target table answers its scope types
 * through Settings\Contracts\ScopeTargets: Admin the areas (division, district, upazila only: the levels an area
 * override may name), Foundation the roles, Doctors the specialities and the doctors (approved doctors only in a
 * search). GET /admin/settings/scope-targets/{type}?q= (2 to 50 characters) for any settings reader.
 */

beforeEach(function (): void {
    SettingsFixtures::bootRoutes();
    app()->setLocale('en');
});

it('registers one reader per scope type with the tag', function (): void {
    $directory = app(ScopeTargetDirectory::class);
    $readers = array_map(fn (object $reader): string => $reader::class, iterator_to_array(app()->tagged('core.settings.scope_targets')));

    expect($readers)->toContain(AreaScopeTargets::class, RoleScopeTargets::class, DoctorScopeTargets::class)
        ->and(array_map(fn (ScopeType $type): bool => $directory->answers($type), ScopeType::cases()))
        ->toBe(array_map(fn (ScopeType $type): bool => $type !== ScopeType::Global, ScopeType::cases()));
});

it('finds areas by either name at the three levels an override may name, with the parent for a district or upazila', function (): void {
    $division = Area::factory()->level('division')->create(['name_en' => 'Mymensingh', 'name_bn' => 'ময়মনসিংহ']);
    $district = Area::factory()->level('district')->create(['name_en' => 'Mymensingh Sadar', 'name_bn' => 'ময়মনসিংহ সদর', 'parent_id' => $division->id]);
    $union = Area::factory()->level('union')->create(['name_en' => 'Mymensingh Union', 'name_bn' => 'ময়মনসিংহ ইউনিয়ন']);
    $directory = app(ScopeTargetDirectory::class);

    $found = $directory->search(ScopeType::Area, 'mymensingh');
    $foundBn = $directory->search(ScopeType::Area, 'ময়মনসিংহ');

    expect(array_column($found, 'label', 'id'))->toBe([
        $division->id => 'Mymensingh',
        $district->id => 'Mymensingh Sadar, Mymensingh',
    ])
        ->and(array_column($foundBn, 'id'))->toEqualCanonicalizing([$division->id, $district->id])
        ->and($directory->labels(ScopeType::Area, [$district->id, $union->id]))->toBe([$district->id => 'Mymensingh Sadar, Mymensingh']);
});

it('treats % and _ in a search as plain characters', function (): void {
    Area::factory()->level('division')->create(['name_en' => 'Rajshahi']);

    expect(app(ScopeTargetDirectory::class)->search(ScopeType::Area, '%'))->toBe([])
        ->and(app(ScopeTargetDirectory::class)->search(ScopeType::Area, 'R_j'))->toBe([]);
});

it('finds roles by name or code, system and custom', function (): void {
    $custom = Role::factory()->create(['name_en' => 'Night pharmacist', 'code' => 'XNIGHT']);
    $directory = app(ScopeTargetDirectory::class);

    expect(array_column($directory->search(ScopeType::Role, 'night'), 'label', 'id'))->toBe([$custom->id => 'Night pharmacist'])
        ->and(array_column($directory->search(ScopeType::Role, 'OPS'), 'id'))->toContain((string) Role::query()->where('code', 'OPS')->value('id'))
        ->and($directory->labels(ScopeType::Role, [$custom->id]))->toBe([$custom->id => 'Night pharmacist']);
});

it('finds specialities by either name, and approved doctors only by name', function (): void {
    $speciality = Speciality::factory()->create(['name_en' => 'Dermatology', 'name_bn' => 'চর্মরোগ']);
    $approved = Doctor::factory()->create(['full_name' => 'Dr. Nasrin Akter', 'is_bookable' => false]);
    $pending = Doctor::factory()->create(['full_name' => 'Dr. Nasrin Sultana', 'status' => 'under_review', 'is_bookable' => false]);
    $directory = app(ScopeTargetDirectory::class);

    expect(array_column($directory->search(ScopeType::Speciality, 'চর্ম'), 'label', 'id'))->toBe([$speciality->id => 'Dermatology'])
        ->and(array_column($directory->search(ScopeType::Doctor, 'nasrin'), 'label', 'id'))->toBe([$approved->id => 'Dr. Nasrin Akter'])
        // A label is given for any doctor an override already names, approved or not.
        ->and($directory->labels(ScopeType::Doctor, [$approved->id, $pending->id]))
        ->toBe([$approved->id => 'Dr. Nasrin Akter', $pending->id => 'Dr. Nasrin Sultana']);
});

it('answers the picker route with id and label, at most 20, for any settings reader', function (): void {
    foreach (range(1, 25) as $n) {
        Speciality::factory()->create(['name_en' => sprintf('Paediatrics %02d', $n)]);
    }
    SettingsFixtures::adminLogin(['FIN']);

    $response = $this->getJson('/admin/settings/scope-targets/speciality?q=paed');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(20)
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'label'])
        ->and($response->json('data.0.label'))->toBe('Paediatrics 01');
});

it('refuses a term shorter than 2 or longer than 50 characters, and a type that is not a scope target', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $this->getJson('/admin/settings/scope-targets/speciality?q=p')->assertUnprocessable()->assertJsonValidationErrors('q');
    $this->getJson('/admin/settings/scope-targets/speciality?q='.str_repeat('p', 51))->assertUnprocessable();
    $this->getJson('/admin/settings/scope-targets/global?q=pa')->assertNotFound();
    $this->getJson('/admin/settings/scope-targets/partner?q=pa')->assertNotFound();
});

it('answers 403 to a login that holds no settings key', function (): void {
    SettingsFixtures::adminLogin(['OPS']);

    $this->getJson('/admin/settings/scope-targets/speciality?q=pa')->assertForbidden();
});
