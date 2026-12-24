<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\SaveDocumentType;
use App\Modules\Doctors\Jobs\SendDocumentMissingNoticesJob;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * The list of documents a doctor must send (plan-WP-11 decision 15; group B): what stands between an application and an
 * approval. Two things nobody can switch off: the BMDC registration, and "no NID number is stored".
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    Queue::fake([SendDocumentMissingNoticesJob::class]);
    $this->admin = AccessFixtures::actor(['ADM']);
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function wp11b_type(array $changes = []): array
{
    return ['name_bn' => 'বীমার কাগজ', 'name_en' => 'Indemnity cover', 'is_required' => false, 'required_when' => 'always',
        'accepts' => ['image/jpeg', 'application/pdf'], 'has_number' => false, 'has_expiry' => true, 'sort' => 50, 'is_active' => true, ...$changes];
}

/** @param  array<string, mixed>  $changes */
function wp11b_saveType(DoctorDocumentType $type, array $changes, ?User $by = null, ?string $version = null): DoctorDocumentType
{
    $now = $type->only(array_keys(wp11b_type()));

    return app(SaveDocumentType::class)->update($by ?? test()->admin, $type->id, [...$now, ...$changes], 'new rule', $version ?? ReviewFixtures::version('doctor_document_types', $type->id));
}

function wp11b_typeOf(string $code): DoctorDocumentType
{
    return DoctorDocumentType::query()->where('code', $code)->sole();
}

it('adds a type with a code of its own that never changes', function (): void {
    $type = app(SaveDocumentType::class)->create($this->admin, wp11b_type(), 'asked by the insurer');
    expect($type->refresh()->only(['code', 'is_system', 'is_required', 'accepts']))
        ->toBe(['code' => 'indemnity_cover', 'is_system' => false, 'is_required' => false, 'accepts' => ['image/jpeg', 'application/pdf']])
        ->and(AccessFixtures::audits('doctor_document_type.created'))->toHaveCount(1);

    wp11b_saveType($type, ['name_en' => 'Insurance']);
    expect($type->refresh()->only(['code', 'name_en']))->toBe(['code' => 'indemnity_cover', 'name_en' => 'Insurance']);
    $again = app(SaveDocumentType::class)->create($this->admin, wp11b_type(['name_bn' => 'অন্য কাগজ']), 'a second one');
    expect($again->code)->toBe('indemnity_cover_2');
});

it('gives a code also to a name without a Latin letter', function (): void {
    expect(app(SaveDocumentType::class)->create($this->admin, wp11b_type(['name_en' => '৪৪']), 'x')->code)->toMatch('/\A[a-z0-9_]+\z/');
});

it('refuses a name that is there already, in any case', function (string $field, string $value): void {
    app(SaveDocumentType::class)->create($this->admin, wp11b_type(), 'first');
    $other = wp11b_type(['name_bn' => 'অন্য কাগজ', 'name_en' => 'Other paper', $field => $value]);

    expect(ReviewFixtures::refusal(fn () => app(SaveDocumentType::class)->create($this->admin, $other, 'second')))->toBe(['type_name_taken', 422]);
})->with([['name_en', 'INDEMNITY cover'], ['name_bn', 'বীমার কাগজ']]);

it('keeps the registration asked, on, for everybody and with a last day', function (array $change): void {
    $type = wp11b_typeOf('bmdc_registration');

    expect(ReviewFixtures::refusal(fn () => wp11b_saveType($type, $change)))->toBe(['registration_is_locked', 422])
        ->and($type->refresh()->only(['is_required', 'is_active', 'required_when', 'has_expiry']))
        ->toBe(['is_required' => true, 'is_active' => true, 'required_when' => 'always', 'has_expiry' => true]);
})->with([
    'optional' => [['is_required' => false]], 'off' => [['is_active' => false]],
    'only some' => [['required_when' => 'non_gp_speciality']], 'no end' => [['has_expiry' => false]],
]);

it('renames the registration all the same', function (): void {
    wp11b_saveType(wp11b_typeOf('bmdc_registration'), ['name_en' => 'BMDC certificate']);

    expect(wp11b_typeOf('bmdc_registration')->name_en)->toBe('BMDC certificate');
});

it('never lets the number of an NID be asked', function (): void {
    expect(ReviewFixtures::refusal(fn () => wp11b_saveType(wp11b_typeOf('nid'), ['has_number' => true])))->toBe(['nid_number_never', 422])
        ->and(wp11b_typeOf('nid')->has_number)->toBeFalse();
});

it('leaves every doctor at work when a type becomes required, and tells the ones who lack it from the queue', function (): void {
    $doctor = ReviewFixtures::doctor();
    $applicant = ReviewFixtures::application();
    $type = app(SaveDocumentType::class)->create($this->admin, wp11b_type(), 'x');
    Queue::assertNothingPushed();

    wp11b_saveType($type, ['is_required' => true]);

    Queue::assertPushed(SendDocumentMissingNoticesJob::class, fn (SendDocumentMissingNoticesJob $job): bool => $job->code === $type->code);
    expect($doctor->refresh()->only(['status', 'is_bookable']))->toBe(['status' => 'approved', 'is_bookable' => true])
        ->and(app(RequiredDocuments::class)->tasks()->pluck('doctor_id')->all())->toBe([$doctor->id])
        ->and(app(RequiredDocuments::class)->missingForApproval($applicant->id, ReviewFixtures::DOCUMENTS)->pluck('code')->all())->toBe([$type->code]);
});

it('tells nobody for a change that asks nobody anything new', function (array $change): void {
    $type = app(SaveDocumentType::class)->create($this->admin, wp11b_type(['is_required' => true, 'required_when' => 'non_gp_speciality']), 'x');
    Queue::fake([SendDocumentMissingNoticesJob::class]);

    wp11b_saveType($type, $change);

    Queue::assertNothingPushed();
})->with(['renamed' => [['name_en' => 'New name']], 'optional' => [['is_required' => false]], 'off' => [['is_active' => false]]]);

it('tells the others when a type for specialists is asked of everybody', function (): void {
    $type = app(SaveDocumentType::class)->create($this->admin, wp11b_type(['is_required' => true, 'required_when' => 'non_gp_speciality']), 'x');
    Queue::fake([SendDocumentMissingNoticesJob::class]);

    wp11b_saveType($type, ['required_when' => 'always']);

    Queue::assertPushed(SendDocumentMissingNoticesJob::class, 1);
});

it('needs the key, a fresh confirmation, a reason and the version of the page', function (): void {
    $type = wp11b_typeOf('background');
    $save = app(SaveDocumentType::class);

    expect(fn () => wp11b_saveType($type, ['is_required' => false], version: 'x'))->toThrow(StaleWrite::class)
        ->and(ReviewFixtures::refusal(fn () => $save->create($this->admin, wp11b_type(), ' ')))->toBe(['reason_missing', 422])
        ->and(fn () => wp11b_saveType($type, ['is_required' => false], by: AccessFixtures::actor(['FIN'])))->toThrow(AuthorizationException::class)
        ->and(fn () => $save->create(AccessFixtures::actor(['ADM'], stepUp: false), wp11b_type(), 'x'))->toThrow(AuthProblem::class)
        ->and($type->refresh()->is_required)->toBeTrue()
        ->and(DoctorDocumentType::query()->where('code', 'indemnity_cover')->exists())->toBeFalse();
});
