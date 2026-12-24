<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The privacy review of the doctor pages, the part of piece 1K-b (plan-WP-11 R9: H2, H3, L3, M1). Every key is asked
 * alone: a built-in role holds several, so it would hide which one opens the door.
 */

const WP11KB_APPLICANT_KEYS = [PermissionKeys::PAYMENT_SETTINGS_CHANGE, PermissionKeys::ROLES_MANAGE, PermissionKeys::SECOND_STEP_RESET];

beforeEach(function (): void {
    AccessFixtures::boot();
    foreach ([CredentialFileAnswer::OWNER_ROUTE => 'own', CredentialFileAnswer::STAFF_ROUTE => 'staff'] as $name => $path) {
        // The real route carries this name now; here the stand-in answers to it.
        Route::getRoutes()->getByName($name)?->name('.real');
        Route::middleware(['web', 'auth'])->get("/_kit/wp11kb-privacy/{$path}/{file}",
            fn (Request $request, StoredFile $file) => app(CredentialFileAnswer::class)->answer($request, $file))->name($name);
    }
    Route::getRoutes()->refreshNameLookups();
    $this->answer = app(CredentialFileAnswer::class);
    $this->doctorWith = fn (string $status): Doctor => Doctor::factory()->create([
        'status' => $status, 'is_bookable' => $status === 'approved',
        'user_id' => FactorsFixtures::user($status === 'approved' ? ['DOC'] : [], kind: 'doctor')->id,
    ]);
    $this->paper = function (Doctor $doctor, string $status = 'pending', string $mime = 'image/png', ?string $name = null): StoredFile {
        $content = $mime === 'application/pdf' ? "%PDF-1.7\n%wp11kb\n%%EOF\n" : "\x89PNG\r\n\x1A\nwp11kb";
        $file = app(FileStore::class)->storeGenerated(ObjectPath::doctorCredential($doctor->id), $content, $mime);
        if ($name !== null) {
            $file->original_name_enc = $name;
            $file->save();
        }
        DoctorCredential::factory()->create(['doctor_id' => $doctor->id, 'type' => 'degree_certificate', 'number' => null, 'status' => $status, 'file_id' => $file->id]);

        return $file->refresh();
    };
});

afterEach(function (): void {
    foreach (StoredFile::query()->get() as $file) {
        Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'))->delete($file->object_key);
    }
});

it('opens an applicant to the three admin keys alone, and of the tabs only the fees (H2)', function (string $status): void {
    $doctor = ($this->doctorWith)($status);
    $staff = FactorsFixtures::user([], kind: 'staff');
    $isApproved = in_array($status, ['approved', 'suspended', 'left'], true);

    foreach (DoctorRows::ADMIN_SCREEN_KEYS as $key) {
        FactorsFixtures::permissions([$key]);
        $policy = app(DoctorAdminPolicy::class);
        $opens = $isApproved ? $key !== PermissionKeys::SECOND_STEP_RESET : in_array($key, WP11KB_APPLICANT_KEYS, true);
        $ofKey = array_keys(array_filter(DoctorAdminPolicy::TABS, fn (array $keys): bool => in_array($key, $keys, true)));
        $tabs = $isApproved ? $ofKey : array_values(array_intersect($ofKey, ['fees']));

        expect([$key, Gate::forUser($staff)->inspect('view', $doctor)->allowed()])->toBe([$key, $opens])
            ->and([$key, $policy->tabsFor($staff, $doctor)])->toBe([$key, $tabs]);
        foreach (array_keys(DoctorAdminPolicy::TABS) as $tab) {
            expect([$key, $tab, $policy->viewTab($staff, $doctor, $tab)->allowed()])->toBe([$key, $tab, in_array($tab, $tabs, true)]);
        }
    }
})->with(['draft', 'applied', 'under_review', 'changes_requested', 'approved', 'rejected', 'suspended', 'left']);

it('does not show a staff member the history of the own doctor row (M1)', function (): void {
    FactorsFixtures::permissions(DoctorRows::ADMIN_SCREEN_KEYS);
    $staff = AccessFixtures::staff([], bmdc: 'SAMPLE-7-7001');
    $own = Doctor::factory()->create(['bmdc_number' => 'SAMPLE-77001']);
    $other = Doctor::factory()->create();
    $policy = app(DoctorAdminPolicy::class);

    expect($policy->tabsFor($staff, $other))->toBe(array_keys(DoctorAdminPolicy::TABS))
        ->and($policy->tabsFor($staff, $own))->toBe(array_values(array_diff(array_keys(DoctorAdminPolicy::TABS), ['history'])))
        ->and($policy->viewTab($staff, $own, 'history')->status())->toBe(404);
});

it('has no file of an application that was never sent for staff, the photo neither; the applicant opens both (H2)', function (string $key): void {
    $doctor = ($this->doctorWith)('draft');
    $paper = ($this->paper)($doctor);
    $photo = app(FileStore::class)->storeGenerated(ObjectPath::doctorPhoto($doctor->id), "\x89PNG\r\n\x1A\nwp11kb", 'image/png');
    DB::table('doctors')->where('id', $doctor->id)->update(['photo_file_id' => $photo->id]);
    $staff = FactorsFixtures::user([], kind: 'staff');
    FactorsFixtures::permissions([$key]);
    $may = fn (User $user, StoredFile $file): bool => Gate::forUser($user)->allows(CredentialFilePolicy::VIEW, $file);

    foreach ([$paper, $photo] as $file) {
        expect($may($staff, $file))->toBeFalse()
            ->and($this->answer->link($staff, $file))->toBeNull()
            ->and($may($doctor->user, $file))->toBeTrue();
    }
    DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'applied', 'submitted_at' => '2027-01-15 05:00:00+00']);
    expect($may($staff, $paper))->toBeTrue()->and($may($staff, $photo))->toBeTrue();
})->with(['doctors.applications.decide', 'doctors.credentials.approve']);

it('gives a waiting document without a reason only while a review is open (H3)', function (string $status, bool $isOpen): void {
    $file = ($this->paper)(($this->doctorWith)($status));
    $reviewer = AccessFixtures::staff(['ML']);
    $this->actingAs($reviewer);

    if ($isOpen) {
        $this->get((string) $this->answer->link($reviewer, $file))->assertOk();
        expect(AccessFixtures::audits('doctor_credential.viewed')[0]->reason)->toBeNull();

        return;
    }
    expect($this->answer->link($reviewer, $file))->toBeNull()
        ->and(fn () => $this->answer->linkWithReason($reviewer, $file, ' '))->toThrow(DoctorProblem::class);
    $this->get($this->answer->linkWithReason($reviewer, $file, 'the appeal of Monday'))->assertOk();
    expect(array_column(AccessFixtures::audits('doctor_credential.viewed'), 'reason'))->toBe(['the appeal of Monday']);
})->with([
    ['applied', true], ['under_review', true], ['approved', true], ['suspended', true],
    ['changes_requested', false], ['rejected', false], ['left', false],
]);

it('closes a link made before the rejection (H3)', function (): void {
    $doctor = ($this->doctorWith)('under_review');
    $file = ($this->paper)($doctor);
    $reviewer = AccessFixtures::staff(['ML']);
    $this->actingAs($reviewer);
    $before = (string) $this->answer->link($reviewer, $file);
    DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'rejected']);

    $this->get($before)->assertNotFound();
    expect(AccessFixtures::audits('doctor_credential.viewed'))->toBe([]);
});

it('does not tell staff the name the sender gave a file; the owner gets it back (L3)', function (): void {
    $doctor = ($this->doctorWith)('applied');
    $file = ($this->paper)($doctor, mime: 'application/pdf', name: 'rahim-nid-1990.pdf');
    DB::table('files')->where('id', $file->id)->update(['created_at' => '2027-01-15 06:00:00+00']);
    $file->refresh();
    $reviewer = AccessFixtures::staff(['ML']);
    $header = function (User $user) use ($file): string {
        $this->actingAs($user);

        return (string) $this->get((string) $this->answer->link($user, $file))->assertOk()->headers->get('Content-Disposition');
    };

    expect($header($reviewer))->toBe('attachment; filename=degree_certificate-'.substr($file->id, 0, 8).'.pdf')
        ->and($header($doctor->user))->toContain('rahim-nid-1990.pdf');
});
