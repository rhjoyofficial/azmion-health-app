<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Own;

use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\SubmitProfileChange;
use App\Modules\Doctors\Actions\Application\UpdateOwnProfile;
use App\Modules\Doctors\Http\Requests\Own\OwnProfileRequest;
use App\Modules\Doctors\Http\Requests\Own\ProfileChangeRequest;
use App\Modules\Doctors\Http\Support\ConsentDue;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Http\Support\OwnLimits;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\SpokenLanguages;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The own profile after the approval (plan-WP-11 decision 47): two things live at once, bio and photo wait for a reviewer. */
final class OwnProfileController
{
    public function edit(Request $request, OwnDoctor $own, SettingsService $settings, ConsentDue $consent, CredentialFileAnswer $files): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);
        $doctor = $own->get($user);
        abort_unless(OwnDoctor::isPractising($doctor), 404);
        $photo = function (?string $fileId) use ($user, $files): ?string {
            $file = $fileId === null ? null : StoredFile::query()->find($fileId);

            return $file === null ? null : $files->link($user, $file);
        };

        return Inertia::render('console/profile/edit', [
            'consentDueUrl' => $consent->addressWhenDue($doctor),
            'own' => ['languages' => $doctor->languages, 'contactPhone' => $doctor->contact_phone],
            'live' => ['bioBn' => $doctor->bio_bn, 'bioEn' => $doctor->bio_en, 'photoUrl' => $photo($doctor->photo_file_id)],
            'pending' => $doctor->pending_submitted_at === null ? null : [
                'bioBn' => $doctor->pending_bio_bn,
                'bioEn' => $doctor->pending_bio_en,
                'photoUrl' => $photo($doctor->pending_photo_file_id),
                'submittedAt' => CarbonImmutable::make($doctor->pending_submitted_at)?->toIso8601ZuluString(),
            ],
            'languageChoices' => SpokenLanguages::CODES,
            'limits' => ['bioMaxChars' => OwnLimits::bioMaxChars($settings), 'pictureMaxMb' => $settings->int('uploads.max_original_mb')],
            'actions' => ['saveOwn' => PublicUrl::to('/console/profile'), 'submitChange' => PublicUrl::to('/console/profile/change')],
        ]);
    }

    public function update(OwnProfileRequest $request, UpdateOwnProfile $update): RedirectResponse
    {
        $update->handle($request->owner(), $request->languages(), $request->contactPhone());

        return self::done('doctors.toast.saved');
    }

    public function change(ProfileChangeRequest $request, SubmitProfileChange $submit): RedirectResponse
    {
        $waits = $submit->handle($request->owner(), $request->bios(), $request->photo(), $request->removesPhoto());

        return self::done($waits ? 'doctors.toast.change_sent' : 'doctors.toast.change_withdrawn');
    }

    private static function done(string $words): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($words)]);

        return back(303);
    }
}
