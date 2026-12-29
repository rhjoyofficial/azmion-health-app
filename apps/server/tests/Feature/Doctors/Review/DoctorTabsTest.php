<?php

declare(strict_types=1);

use App\Modules\Doctors\Http\Support\Tabs\DoctorTabs;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * AD-12: every tab the Policy names has the class that fills it, and what it sends fits doctors-pages.d.ts (ReviewPages::open
 * checks it). Only the open tab is sent.
 */

it('fills every tab, and only the open one', function (string $tab): void {
    AccessFixtures::boot();
    $doctor = ReviewFixtures::doctor();
    AccessFixtures::actor(['ADM']);

    $page = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab={$tab}", 'admin/doctors/show');

    expect($page['tab'])->toBe($tab)
        ->and(array_keys(array_filter(array_intersect_key($page, DoctorAdminPolicy::TABS), is_array(...))))->toBe([$tab])
        ->and(array_keys(DoctorTabs::CLASSES))->toEqualCanonicalizing(array_keys(DoctorAdminPolicy::TABS));
})->with(array_keys(DoctorAdminPolicy::TABS));
