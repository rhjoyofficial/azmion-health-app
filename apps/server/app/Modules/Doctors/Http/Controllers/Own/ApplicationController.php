<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Own;

use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\RemoveDraftCredential;
use App\Modules\Doctors\Actions\Application\ReplaceQualifications;
use App\Modules\Doctors\Actions\Application\ReplaceSpecialities;
use App\Modules\Doctors\Actions\Application\SetDoctorPhoto;
use App\Modules\Doctors\Actions\Application\SubmitApplication;
use App\Modules\Doctors\Actions\Application\UpdateApplicationDraft;
use App\Modules\Doctors\Actions\Application\UploadCredential;
use App\Modules\Doctors\Actions\Application\WithdrawApplication;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Requests\Own\ApplicationProfileRequest;
use App\Modules\Doctors\Http\Requests\Own\ConsentRequest;
use App\Modules\Doctors\Http\Requests\Own\CredentialRequest;
use App\Modules\Doctors\Http\Requests\Own\PhotoRequest;
use App\Modules\Doctors\Http\Requests\Own\QualificationsRequest;
use App\Modules\Doctors\Http\Requests\Own\SpecialitiesRequest;
use App\Modules\Doctors\Http\Requests\Own\WithdrawRequest;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Http\Support\OwnDocuments;
use App\Modules\Doctors\Http\Support\OwnLimits;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\ApplicationWindow;
use App\Modules\Doctors\Support\OnboardingText;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\PapersToCheckAgain;
use App\Modules\Doctors\Support\SpokenLanguages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\SignIn\SignOut;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

/**
 * DC-02 and DC-03, the own application (plan-WP-11 decisions 4 to 18). One address: the form while the application can be
 * changed, the status page otherwise. Nothing here takes a doctor id; the row is the one of who is signed in.
 */
final class ApplicationController
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly ApplicationWindow $window,
        private readonly OwnDocuments $documents,
        private readonly PapersToCheckAgain $papers,
    ) {}

    public function show(Request $request, OnboardingText $text, SettingsService $settings, CredentialFileAnswer $files): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);
        $doctor = $this->own->get($user);

        return $this->window->isEditable($doctor)
            ? Inertia::render('console/application/form', [...$this->form($user, $doctor, $text, $settings, $files), 'problem' => AuthPages::problem($request)])
            : Inertia::render('console/application/status', $this->status($user, $doctor));
    }

    public function saveProfile(ApplicationProfileRequest $request, UpdateApplicationDraft $update): RedirectResponse
    {
        $update->handle($request->owner(), $request->values());

        return self::done('doctors.toast.saved');
    }

    public function saveQualifications(QualificationsRequest $request, ReplaceQualifications $replace): RedirectResponse
    {
        $replace->handle($request->owner(), $request->rows());

        return self::done('doctors.toast.saved');
    }

    public function saveSpecialities(SpecialitiesRequest $request, ReplaceSpecialities $replace): RedirectResponse
    {
        $replace->handle($request->owner(), $request->ids(), $request->primary());

        return self::done('doctors.toast.saved');
    }

    public function uploadPhoto(PhotoRequest $request, SetDoctorPhoto $set): RedirectResponse
    {
        $set->handle($request->owner(), $request->bytes());

        return self::done('doctors.toast.photo_saved');
    }

    public function uploadCredential(CredentialRequest $request, UploadCredential $upload): RedirectResponse
    {
        $upload->toApplication($request->owner(), $request->upload(isRenewal: false));

        return self::done('doctors.toast.document_saved');
    }

    public function removeCredential(Request $request, DoctorCredential $credential, RemoveDraftCredential $remove): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);
        $remove->handle($user, $credential->id);

        return self::done('doctors.toast.document_removed');
    }

    public function submit(ConsentRequest $request, SubmitApplication $submit): RedirectResponse
    {
        $submit->handle($request->owner(), $request->version());

        return self::done('doctors.toast.sent');
    }

    public function withdraw(WithdrawRequest $request, WithdrawApplication $withdraw, SignOut $signOut): RedirectResponse
    {
        $withdraw->handle($request->owner(), $request->pin());
        $signOut->web($request);

        return redirect()->to('/console/sign-in', 303);
    }

    private static function done(string $words): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($words)]);

        return back(303);
    }

    /** @return array<string, mixed> ApplicationFormPageProps, without `problem` */
    private function form(User $user, Doctor $doctor, OnboardingText $text, SettingsService $settings, CredentialFileAnswer $files): array
    {
        return [
            'status' => $doctor->status,
            'reviewerMessage' => $this->reviewerMessage($doctor),
            'eraseOn' => $this->window->eraseOn($doctor),
            'profile' => [
                'fullName' => $doctor->full_name,
                'title' => $doctor->title,
                'sex' => $doctor->sex,
                'languages' => $doctor->languages,
                'bioBn' => $doctor->bio_bn,
                'bioEn' => $doctor->bio_en,
                'contactPhone' => $doctor->contact_phone,
                'bmdcNumber' => $doctor->bmdc_number,
            ],
            'qualifications' => $doctor->qualifications()->orderBy('sort')->get()
                ->map(fn (DoctorQualification $q): array => ['degree' => $q->degree, 'institute' => $q->institute, 'year' => $q->year])->values()->all(),
            'specialities' => $doctor->specialities()->orderByPivot('is_primary', 'desc')->orderBy('sort')->get()
                ->map(fn (Speciality $s): array => [...self::choice($s), 'isPrimary' => (bool) $s->getRelation('link')->getAttribute('is_primary')])->values()->all(),
            'photoUrl' => $this->photoUrl($user, $doctor, $files),
            'credentials' => $this->documents->credentials($user, $doctor, isEditable: true),
            'documentTypes' => $this->documents->types($doctor),
            'missingDocuments' => $this->documents->missing($doctor),
            'checkedAgain' => $this->papers->forPage($doctor),
            'consent' => $text->forPage(app()->getLocale()),
            'choices' => [
                'sexes' => OwnLimits::SEXES,
                'languages' => SpokenLanguages::CODES,
                'specialities' => Speciality::query()->where('is_active', true)->orderBy('sort')->orderBy('name_en')->get()->map(self::choice(...))->values()->all(),
            ],
            'limits' => [
                'maxSpecialities' => $settings->int('doctors.max_specialities'),
                'maxQualifications' => ReplaceQualifications::MAX,
                'maxCredentials' => UploadCredential::MAX_CREDENTIALS,
                'bioMaxChars' => OwnLimits::bioMaxChars($settings),
                'upload' => OwnLimits::upload($settings),
            ],
            'actions' => [
                'saveProfile' => PublicUrl::to('/console/application/profile'),
                'saveQualifications' => PublicUrl::to('/console/application/qualifications'),
                'saveSpecialities' => PublicUrl::to('/console/application/specialities'),
                'uploadPhoto' => PublicUrl::to('/console/application/photo'),
                'uploadCredential' => PublicUrl::to('/console/application/credentials'),
                'feeOffers' => self::feeOffers($doctor),
                'submit' => PublicUrl::to('/console/application/submit'),
                'withdraw' => $doctor->status === DoctorStatus::Draft->value ? PublicUrl::to('/console/application/withdraw') : null,
            ],
        ];
    }

    /** @return array<string, mixed> ApplicationStatusPageProps */
    private function status(User $user, Doctor $doctor): array
    {
        $isRejected = $doctor->status === DoctorStatus::Rejected->value;

        return [
            'status' => $doctor->status,
            'submittedAt' => CarbonImmutable::make($doctor->submitted_at)?->toIso8601ZuluString(),
            'decidedAt' => ($isRejected ? $this->window->rejectedAt($doctor) : $this->approvedAt($doctor))?->toIso8601ZuluString(),
            'rejectedReason' => $isRejected ? $this->reviewerMessage($doctor) : null,
            'reapplyFrom' => $this->window->reapplyFrom($doctor)?->toIso8601ZuluString(),
            'credentials' => $this->documents->credentials($user, $doctor, isEditable: false),
            'actions' => [
                'feeOffers' => self::feeOffers($doctor),
                'start' => $doctor->status === DoctorStatus::Approved->value ? PublicUrl::to('/console') : null,
            ],
        ];
    }

    /** Never while a decision waits: a first yes of two would show itself here (decision 21). */
    private function approvedAt(Doctor $doctor): ?CarbonImmutable
    {
        return in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value, DoctorStatus::Left->value], true)
            ? CarbonImmutable::make($doctor->approved_at) : null;
    }

    /** What the reviewer wrote TO the doctor with the newest "more information" or "no"; nothing else a reviewer typed. */
    private function reviewerMessage(Doctor $doctor): ?string
    {
        if (! in_array($doctor->status, [DoctorStatus::ChangesRequested->value, DoctorStatus::Rejected->value], true)) {
            return null;
        }
        $reason = DB::table('doctor_approval_reviews')->where('doctor_id', $doctor->id)->whereIn('decision', ['request_changes', 'reject'])
            ->orderByDesc('decided_at')->orderByDesc('id')->value('reason');

        return is_string($reason) ? $reason : null;
    }

    private function photoUrl(User $user, Doctor $doctor, CredentialFileAnswer $files): ?string
    {
        $photo = $doctor->photo_file_id === null ? null : StoredFile::query()->find($doctor->photo_file_id);

        return $photo === null ? null : $files->link($user, $photo);
    }

    /** The page of the fee offers belongs to group C; it takes a new offer in these statuses only (decision 30). */
    private static function feeOffers(Doctor $doctor): ?string
    {
        $mayOffer = in_array($doctor->status, [
            DoctorStatus::Draft->value, DoctorStatus::Applied->value, DoctorStatus::UnderReview->value,
            DoctorStatus::ChangesRequested->value, DoctorStatus::Approved->value,
        ], true);

        return $mayOffer && Route::has('console.fee-offers') ? PublicUrl::to('/console/fee-offers') : null;
    }

    /** @return array{id: string, name: array{bn: string, en: string}} */
    private static function choice(Speciality $speciality): array
    {
        return ['id' => $speciality->id, 'name' => ['bn' => $speciality->name_bn, 'en' => $speciality->name_en]];
    }
}
