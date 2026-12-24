<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Foundation\SignIn\Surface;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * The menu entry "Shared with me" of the console (plan-WP-18 decision 42): whoever sees it can open it, and whoever cannot open
 * it does not see it. The entry is read from the JS source, so the menu and the server cannot drift apart.
 */

beforeEach(function (): void {
    ShareFixtures::boot();
});

/** The address and the key of the entry, as the menu has them. @return array{href: string, permission: string} */
function swmEntry(): array
{
    $source = (string) file_get_contents(resource_path('js/kit/auth/session-timeout-dialog.tsx'));
    expect(preg_match("/\{[^{}]*key: 'shared-records',[^{}]*\}/", $source, $entry))->toBe(1, 'the console menu has no entry shared-records');
    preg_match("/href: '([^']+)'/", $entry[0], $href);
    preg_match("/permission: '([^']+)'/", $entry[0], $permission);

    return ['href' => $href[1] ?? '', 'permission' => $permission[1] ?? ''];
}

/** The keys the pages of this login get, which the menu is drawn from. @return list<string> */
function swmKeys(User $user, string $url): array
{
    return ShareFixtures::console($user, $url)->assertOk()->viewData('page')['props']['auth']['permissions'];
}

/** Changes the status as staff do, so that the role goes or stays as it really does. */
function swmStatus(string $doctorId, string $action): void
{
    ReviewFixtures::templates('doctor.status_suspended');
    app(SetDoctorStatus::class)->handle(AccessFixtures::actor(['ML']), $doctorId, $action, 'Complaint in review', ReviewFixtures::version('doctors', $doctorId));
}

it('shows it to an approved doctor, and it opens', function (): void {
    [$doctor] = VaultFixtures::doctor();
    ['href' => $href, 'permission' => $key] = swmEntry();

    expect(swmKeys($doctor, $href))->toContain($key)
        ->and(ShareFixtures::console($doctor, $href)->viewData('page')['component'])->toBe('console/shared-records/index');
});

it('shows it to a suspended doctor, who keeps the key, and it opens with a word instead of a list', function (): void {
    [$doctor, $doctorId] = VaultFixtures::doctor();
    swmStatus($doctorId, SetDoctorStatus::SUSPEND);
    ['href' => $href, 'permission' => $key] = swmEntry();

    expect(swmKeys($doctor, $href))->toContain($key)
        ->and(ShareFixtures::consoleProps($doctor, $href)['mayRead'])->toBeFalse();
});

it('does not show it to a doctor who left, whose key went with the role', function (): void {
    [$doctor, $doctorId] = VaultFixtures::doctor();
    swmStatus($doctorId, SetDoctorStatus::MARK_LEFT);
    ['href' => $href, 'permission' => $key] = swmEntry();

    expect(swmKeys($doctor, '/console/application'))->not->toContain($key);
    ShareFixtures::console($doctor, $href)->assertForbidden();
});

it('does not show it to an applicant, whom the page refuses', function (string $status): void {
    $applicant = ApplyFixtures::applicant($status)->user;
    ['href' => $href, 'permission' => $key] = swmEntry();

    expect(swmKeys($applicant, '/console/application'))->not->toContain($key);
    ShareFixtures::console($applicant, $href)->assertForbidden();
})->with(['draft', 'applied']);

it('keeps staff out of the page: the console is not their door', function (string $role): void {
    $staff = FactorsFixtures::user([$role]);
    ['href' => $href] = swmEntry();

    test()->actingAs($staff)->withSession(FlowsFixtures::webSession($staff, Surface::Admin))->get($href)->assertForbidden();
})->with(['OPS', 'ADM', 'ML']);
