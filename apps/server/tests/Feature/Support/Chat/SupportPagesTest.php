<?php

declare(strict_types=1);

use App\Models\User;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\SupportFixtures;
use Tests\Support\SupportPagesContract;

/*
 * Each page of the support desk gets exactly what its type says (resources/js/types/support-pages.d.ts), in both languages.
 */

/** The props of the page itself, without what every page gets from the server. */
const WP15B_SHARED_PROPS = ['errors', 'auth', 'prefs', 'brand', 'sidebar', 'sampleMode', 'notices', 'sessionTimeout', 'stepUp', 'unreadNotices', 'problem', 'pickedPerson', 'flash'];

function wp15bDoctor(): User
{
    return FlowsFixtures::login(['DOC']);
}

it('gives each page what its type says', function (): void {
    SupportFixtures::boot();
    SupportFixtures::wakes(1);
    $patient = SupportFixtures::patient();
    $doctor = wp15bDoctor();
    $admin = AccessFixtures::staff(['ADM'], 'Ada Admin');
    SupportFixtures::post($patient, '/app/support/messages', ['body' => SupportFixtures::DANGER]);
    SupportFixtures::post($patient, '/app/support/call-backs', ['at' => '2027-01-15T07:00:00Z', 'note' => 'My receipt'])->assertSessionHasNoErrors();
    $thread = SupportFixtures::chatOf($patient);

    $pages = [
        'shared/support/patient' => [$patient, '/app/support'],
        'shared/support/console' => [$doctor, '/console/support'],
        'admin/support/index' => [$admin, '/admin/support'],
        'admin/support/thread' => [$admin, "/admin/support/threads/{$thread->id}"],
        'admin/support/tasks' => [$admin, '/admin/support/tasks'],
        'admin/support/alarm-phones' => [$admin, '/admin/support/alarm-phones'],
    ];
    foreach ($pages as $component => [$user, $url]) {
        $props = SupportFixtures::page($user, $url);
        expect(SupportPagesContract::mismatches($component, array_diff_key($props, array_flip(WP15B_SHARED_PROPS))))->toBe([], $component);
    }
});

it('lets a doctor write to us too', function (): void {
    SupportFixtures::boot();
    $doctor = wp15bDoctor();
    SupportFixtures::post($doctor, '/console/support/messages', ['body' => 'My schedule is wrong'])->assertRedirect(url('/console/support'));

    $thread = SupportFixtures::chatOf($doctor);
    expect($thread->person_id)->toBeNull()
        ->and(SupportFixtures::page($doctor, '/console/support')['chat']['lines'][0]['body'])->toBe('My schedule is wrong')
        ->and(SupportFixtures::page(SupportFixtures::staff(), "/admin/support/threads/{$thread->id}")['thread']['who'])->toBe('doctor');
});
