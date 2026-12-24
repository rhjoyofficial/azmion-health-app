<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Review;

use App\Core\Http\ETag;
use App\Modules\Doctors\Actions\Review\CorrectBmdcNumber;
use App\Modules\Doctors\Actions\Review\CorrectCredentialDates;
use App\Modules\Doctors\Actions\Review\DecideCredential;
use App\Modules\Doctors\Actions\Review\DecideProfileChange;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Review\UpdateDoctorIdentity;
use App\Modules\Doctors\Http\Requests\Review\CorrectBmdcRequest;
use App\Modules\Doctors\Http\Requests\Review\CorrectDatesRequest;
use App\Modules\Doctors\Http\Requests\Review\DecideCredentialRequest;
use App\Modules\Doctors\Http\Requests\Review\DecideProfileChangeRequest;
use App\Modules\Doctors\Http\Requests\Review\SetDoctorStatusRequest;
use App\Modules\Doctors\Http\Requests\Review\UpdateIdentityRequest;
use App\Modules\Doctors\Http\Requests\Review\UpdateSpecialitiesRequest;
use App\Modules\Doctors\Http\Support\Review\DoctorPage;
use App\Modules\Doctors\Http\Support\Review\DoctorsList;
use App\Modules\Doctors\Http\Support\Review\ReviewAnswer;
use App\Modules\Doctors\Http\Support\Review\ReviewWords;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** AD-12: the list of doctors, one doctor, and the saves of the reviewers and of whoever suspends (plan-WP-11 decisions 16, 23, 47). */
final class DoctorController
{
    public function index(Request $request, DoctorsList $list): Response
    {
        return Inertia::render('admin/doctors/index', [
            'doctors' => $list->page($request, ReviewAnswer::reader($request))->toArray(),
            'filters' => DoctorsList::filters($request),
            'specialities' => ReviewWords::specialityChoices(),
            'findByPhone' => DoctorRows::staffHolds(ReviewAnswer::reader($request), PermissionKeys::SECOND_STEP_RESET)
                ? ReviewWords::write('/admin/doctors/find', stepUp: false) : null,
        ]);
    }

    public function show(Request $request, string $doctor, DoctorPage $page): Response
    {
        $version = (string) ETag::of('doctors', $doctor);
        $row = Doctor::query()->findOrFail($doctor);
        Gate::authorize('view', $row);

        return Inertia::render('admin/doctors/show', $page->props($request, ReviewAnswer::reader($request), $row, $version));
    }

    public function status(SetDoctorStatusRequest $request, string $doctor, SetDoctorStatus $set): RedirectResponse
    {
        $action = (string) $request->validated('action');
        $set->handle(ReviewAnswer::reader($request), $doctor, $action, (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}", "status_{$action}");
    }

    public function identity(UpdateIdentityRequest $request, string $doctor, UpdateDoctorIdentity $update): RedirectResponse
    {
        $degrees = array_map(fn (array $row): array => [
            'degree' => trim((string) $row['degree']),
            'institute' => trim((string) ($row['institute'] ?? '')) ?: null,
            'year' => isset($row['year']) ? (int) $row['year'] : null,
        ], array_values((array) $request->validated('qualifications')));
        $update->identity(ReviewAnswer::reader($request), $doctor, [
            'name' => (string) $request->text('name'), 'title' => $request->text('title'), 'sex' => (string) $request->validated('sex'), 'qualifications' => $degrees,
        ], (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}?tab=profile", 'identity_saved');
    }

    public function specialities(UpdateSpecialitiesRequest $request, string $doctor, UpdateDoctorIdentity $update): RedirectResponse
    {
        /** @var list<string> $ids */
        $ids = array_values((array) $request->validated('specialities'));
        $update->specialities(ReviewAnswer::reader($request), $doctor, $ids, (string) $request->validated('primary'),
            (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}?tab=profile", 'specialities_saved');
    }

    public function bmdc(CorrectBmdcRequest $request, string $doctor, CorrectBmdcNumber $correct): RedirectResponse
    {
        $isOnRegistration = $correct->handle(ReviewAnswer::reader($request), $doctor, (string) $request->validated('bmdc_number'),
            (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}?tab=profile", $isOnRegistration ? 'bmdc_saved' : 'bmdc_saved_differs');
    }

    public function profileChange(DecideProfileChangeRequest $request, string $doctor, DecideProfileChange $decide): RedirectResponse
    {
        $accept = $request->validated('decision') === 'accept';
        $decide->handle(ReviewAnswer::reader($request), $doctor, $accept, $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}?tab=profile", $accept ? 'profile_accepted' : 'profile_declined');
    }

    public function credential(DecideCredentialRequest $request, string $doctor, string $credential, DecideCredential $decide): RedirectResponse
    {
        $choice = CredentialChoice::from($request->validated());
        $left = $decide->handle(ReviewAnswer::reader($request), $doctor, $credential, $choice, ETag::sent($request));
        $isWorkLeft = $left['slotCount'] > 0 || $left['shifts'] !== [];

        return ReviewAnswer::done("/admin/doctors/{$doctor}?tab=credentials", match (true) {
            ! $choice->isVerified => 'credential_rejected',
            $isWorkLeft => 'credential_verified_left',
            default => 'credential_verified',
        });
    }

    public function credentialDates(CorrectDatesRequest $request, string $doctor, string $credential, CorrectCredentialDates $correct): RedirectResponse
    {
        $left = $correct->handle(ReviewAnswer::reader($request), $doctor, $credential, $request->text('issued_on'), $request->text('expires_on'),
            (string) $request->text('reason'), ETag::sent($request));

        // The list itself stands on the tab; the line only sends the reader to it.
        return ReviewAnswer::done("/admin/doctors/{$doctor}?tab=credentials", $left['slotCount'] === 0 && $left['shifts'] === [] ? 'dates_corrected' : 'dates_corrected_left');
    }
}
