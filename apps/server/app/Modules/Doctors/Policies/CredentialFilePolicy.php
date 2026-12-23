<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Policies;

use App\Core\Auth\BasePolicy;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\OwnDocumentWindow;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;

/**
 * Who may open a file of a doctor (plan-WP-11 decision 14): a page of a document, the photo, the photo that waits.
 * The doctor: own pictures at any time, an own PDF only inside OwnDocumentWindow. Staff: the two reviewer keys, and never
 * a file of an application that was not sent (R9, H2: no consent was given yet) or that was erased. Nobody else, and every refusal is a 404. The route names it as `can:doctors.credential_file.view,file`.
 */
final class CredentialFilePolicy extends BasePolicy
{
    /** The Gate ability; a file belongs to Core, so it has no Policy of its own. */
    public const string VIEW = 'doctors.credential_file.view';

    /** @var list<string> */
    public const array STAFF_KEYS = [PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE];

    private const array PICTURES = ['image/jpeg', 'image/png'];

    public function __construct(private readonly OwnDocumentWindow $window) {}

    public function view(User $user, StoredFile $file): Response
    {
        $credential = self::credentialOf($file);
        $doctorId = $credential === null ? self::photoOf($file) : $credential->doctor_id;
        if ($doctorId === null) {
            return $this->notFound();
        }
        if (DoctorRows::staffHolds($user, ...self::STAFF_KEYS)) {
            $isSent = DB::table('doctors')->where('id', $doctorId)->whereNull('erased_at')->where('status', '<>', DoctorStatus::Draft->value)->exists();

            return $isSent ? Response::allow() : $this->notFound();
        }
        $isOwn = DoctorRows::ownIds($user)->where('id', $doctorId)->exists();

        return $isOwn && (self::isPicture($file) || $this->window->openUntil($file) !== null)
            ? Response::allow()
            : $this->notFound();
    }

    public static function isPicture(StoredFile $file): bool
    {
        return in_array($file->mime, self::PICTURES, true);
    }

    /** The document this file is a page of; null for a photo and for a file of another module. */
    public static function credentialOf(StoredFile $file): ?DoctorCredential
    {
        return DoctorCredential::query()->where('file_id', $file->id)
            ->orWhereIn('id', DB::table('doctor_credential_files')->select('credential_id')->where('file_id', $file->id))
            ->first();
    }

    private static function photoOf(StoredFile $file): ?string
    {
        return DB::table('doctors')->where('photo_file_id', $file->id)->orWhere('pending_photo_file_id', $file->id)->value('id');
    }
}
