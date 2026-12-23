<?php

declare(strict_types=1);

use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Doctors\Support\DoctorDirectoryAdapter;

/*
 * A lost bind would leave the empty directory of Core in place, and the website would say "the doctor list is being
 * prepared" for ever (plan-WP-11 decision 48).
 */
it('binds the adapter of the Doctors module as the public directory', function (): void {
    expect(app(PublicDoctorDirectory::class))->toBeInstanceOf(DoctorDirectoryAdapter::class);
});
