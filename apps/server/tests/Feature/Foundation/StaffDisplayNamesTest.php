<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use App\Models\User;
use App\Modules\Foundation\Support\PartnerDisplayNames;
use App\Modules\Foundation\Support\StaffDisplayNames;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Real names in the UI and in trails (plan-WP-09 decision 49): Foundation registers the `staff` and the `partner`
 * resolver of the base's contract (one kind each, both reading staff_profiles.display_name in one query). A staff and a
 * partner user get their profile names on a page and in a trail; a user with no profile gets the fallback (the masked
 * phone on a page, the short id in a trail); a resolver of another kind registered later still answers. The base's own
 * DisplayNamesTest holds the router; this file holds the two resolvers.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

it('names a staff and a partner user from their profiles, on a page and in a trail', function (): void {
    $staff = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $partner = AccessFixtures::staff(['PU'], 'Popular Lab Desk', 'partner');

    expect(app(AccountDisplayName::class)->for($staff))->toBe('Rahima Akter')
        ->and(app(AccountDisplayName::class)->for($partner))->toBe('Popular Lab Desk')
        ->and(app(AuditActorLabels::class)->labels([
            ['user_id' => $staff->id, 'role' => 'OPS'], ['user_id' => $partner->id, 'role' => 'PU'],
        ]))->toBe(['Rahima Akter', 'Popular Lab Desk']);
});

it('keeps the fallback for a staff user with no profile: the masked phone on a page, the short id in a trail', function (): void {
    $bare = User::factory()->kind('staff')->withPhone('+8801712345678')->create();

    expect(app(AccountDisplayName::class)->for($bare))->toBe('*******678')
        ->and(app(AuditActorLabels::class)->labels([['user_id' => $bare->id, 'role' => null]]))->toBe([ShortAuditActorLabels::short($bare->id)]);
});

it('answers one kind each, and only for users of that kind', function (): void {
    $staff = AccessFixtures::staff(['OPS'], 'Staff Name');
    $partner = AccessFixtures::staff(['PU'], 'Partner Name', 'partner');

    expect(app(StaffDisplayNames::class)->kind())->toBe('staff')
        ->and(app(PartnerDisplayNames::class)->kind())->toBe('partner')
        ->and(app(StaffDisplayNames::class)->namesFor([$staff->id, $partner->id]))->toBe([$staff->id => 'Staff Name'])
        ->and(app(PartnerDisplayNames::class)->namesFor([$staff->id, $partner->id]))->toBe([$partner->id => 'Partner Name']);
});

it('reads the names of a whole page in one query', function (): void {
    $ids = [];
    foreach (range(1, 12) as $n) {
        $ids[] = AccessFixtures::staff(['OPS'], "Staff {$n}")->id;
    }
    $resolver = app(StaffDisplayNames::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $names = $resolver->namesFor($ids);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($names)->toHaveCount(12)->and($queries)->toBe(1);
});

it('is registered once per kind with the base tag, and a resolver of another kind tagged later still answers', function (): void {
    $kinds = [];
    foreach (app()->tagged(DisplayNamesForKind::TAG) as $resolver) {
        $kinds[] = $resolver->kind();
    }
    $staff = AccessFixtures::staff(['OPS'], 'Staff Name');
    $patient = User::factory()->kind('patient')->create();
    app()->instance('test.patient_names', new class($patient->id) implements DisplayNamesForKind
    {
        public function __construct(private readonly string $id) {}

        public function kind(): string
        {
            return 'patient';
        }

        public function namesFor(array $userIds): array
        {
            return in_array($this->id, $userIds, true) ? [$this->id => 'Patient Name'] : [];
        }
    });
    app()->tag(['test.patient_names'], DisplayNamesForKind::TAG);

    expect(array_count_values($kinds)['staff'] ?? 0)->toBe(1)
        ->and(array_count_values($kinds)['partner'] ?? 0)->toBe(1)
        ->and(app(AccountDisplayName::class)->for($patient))->toBe('Patient Name')
        ->and(app(AccountDisplayName::class)->for($staff))->toBe('Staff Name');
});

it('shows the staff name as the signed-in name on an admin page', function (): void {
    $admin = AccessFixtures::actor(['ADM']);
    AccessFixtures::profile($admin, 'Sample Admin');

    $response = $this->withHeaders(SettingsFixtures::inertia())->get('/admin');

    $response->assertOk();
    expect($response->json('props.auth.user.name'))->toBe('Sample Admin');
});
