<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use Database\Seeders\Admin\AreaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\RuleSetFixtures;
use Tests\Support\SiteFixtures;

/* The public emergency page and its answer for the phones (plan-WP-15 decision 33): no login, no cookie, and it may be kept. */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    $this->seed(AreaSeeder::class);
    $this->withoutVite();
});

it('opens for anybody, may be kept for an hour and used for a week, and sets no cookie', function (): void {
    foreach (['/bn/emergency', '/api/v1/emergency-info'] as $address) {
        $answer = $this->get($address)->assertOk();
        $cache = (string) $answer->headers->get('Cache-Control');
        expect($cache)->toContain('max-age=3600')->toContain('stale-if-error=604800')->not->toContain('no-store')->not->toContain('no-cache')
            ->and($answer->headers->getCookies())->toBe([], $address)->and($answer->headers->get('ETag'))->not->toBeNull();
    }
    // The choices of the reader are cookies, and they are in the page.
    expect(implode(',', $this->get('/bn/emergency')->headers->all('vary')))->toContain('Cookie');
});

it('shows the hospitals of the place in the address, and an unknown one is no place', function (): void {
    [$upazila, $district] = wp15bEmergencyPlace();
    $props = fn (string $query = ''): array => SiteFixtures::page($this->get("/en/emergency{$query}")->assertOk())['props'];

    expect($props())->toMatchArray(['hospitals' => null, 'district' => null, 'upazila' => null, 'upazilas' => []])
        ->and($props("?district={$district}"))->toMatchArray(['hospitals' => null, 'district' => $district, 'upazila' => null])
        ->and(array_column($props("?district={$district}")['upazilas'], 'id'))->toContain($upazila);
    $here = $props("?upazila={$upazila}");
    expect($here['district'])->toBe($district)->and($here['upazila'])->toBe($upazila)->and(array_column($here['hospitals'], 'name'))->toBe(['District Hospital']);
    foreach (['?upazila=nowhere', '?upazila[]=x', '?district=0193b6f2-7c1a-7000-8000-000000000001', "?upazila={$district}"] as $wrong) {
        expect($props($wrong)['hospitals'])->toBeNull($wrong);
    }
    expect($this->getJson("/api/v1/emergency-info?upazila_id={$upazila}")->assertOk()->json('data'))->toMatchArray(['number' => '999'])
        ->and($this->getJson("/api/v1/emergency-info?upazila_id={$upazila}")->json('data.hospitals.0.name_en'))->toBe('District Hospital');
    $this->getJson('/api/v1/emergency-info?upazila_id=dhaka')->assertStatus(422);
});

/** @return array{0: string, 1: string} an upazila with one hospital of the published list, and its district */
function wp15bEmergencyPlace(): array
{
    $upazila = (string) DB::table('areas')->where('level', 'upazila')->orderBy('code')->value('id');
    RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [['upazila_id' => $upazila, 'name_en' => 'District Hospital']]);

    return [$upazila, (string) DB::table('areas')->where('id', $upazila)->value('parent_id')];
}
