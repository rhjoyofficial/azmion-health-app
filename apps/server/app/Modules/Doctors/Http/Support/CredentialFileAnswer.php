<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileNotChecked;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDocumentWindow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Opening a doctor's file, the same for the console route and the admin route (plan-WP-11 decision 14). The order is the
 * rule: the Policy, then the signed link, then the line in the audit log, and only then the first byte. If that line
 * cannot be written nothing is sent. Every refusal looks the same: 404.
 *
 * A staff member who opens a document outside an open review says why first (R9, H3). The reason is not put into the address: the
 * link carries a random word, and the reason waits in the cache, encrypted, for that person and that file, as long as the
 * link lives.
 */
final class CredentialFileAnswer
{
    /** The signed route of the doctor's own pages (group A) and of the admin panel (group B). */
    public const string OWNER_ROUTE = 'doctors.credential-file';

    public const string STAFF_ROUTE = 'admin.doctors.credential-file';

    private const string WHY = 'why';

    /** While the doctor is one of these, a document that waits is part of an open review. */
    private const array REVIEW_OPEN = [
        DoctorStatus::Applied->value, DoctorStatus::UnderReview->value, DoctorStatus::Approved->value, DoctorStatus::Suspended->value,
    ];

    private const array EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public function __construct(
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
        private readonly OwnDocumentWindow $window,
    ) {}

    /** The link for a page; null when this person may not open the file now, must give a reason first, or the scanner stands in the way (check()). */
    public function link(User $user, StoredFile $file): ?string
    {
        if (! $this->mayOpen($user, $file) || $this->needsReason($user, CredentialFilePolicy::credentialOf($file))) {
            return null;
        }
        try {
            return $this->signed($user, $file);
        } catch (FileNotChecked) {
            return null;
        }
    }

    /** `waiting` or `refused`: no link and no reason opens the file, because the scanner has not found it clean (plan-WP-25 decision 25). */
    public function check(StoredFile $file): ?string
    {
        return $this->files->stateOf($file)->word();
    }

    /**
     * The link after a staff member typed a reason.
     *
     * @throws NotFoundHttpException not a file this person may open
     * @throws DoctorProblem 422 `reason_required`
     * @throws FileNotChecked 409
     */
    public function linkWithReason(User $user, StoredFile $file, ?string $reason): string
    {
        if (! $this->mayOpen($user, $file)) {
            throw new NotFoundHttpException;
        }
        $parameters = [];
        if ($this->needsReason($user, CredentialFilePolicy::credentialOf($file))) {
            $reason = trim((string) $reason);
            if ($reason === '') {
                throw new DoctorProblem('reason_required', 422, 'reason');
            }
            $word = Str::random(40);
            Cache::put(self::key($word, $user, $file), Crypt::encryptString($reason), $this->settings->int('files.url_minutes') * 60);
            $parameters = [self::WHY => $word];
        }

        return $this->signed($user, $file, $parameters) ?? throw new NotFoundHttpException;
    }

    /** @throws NotFoundHttpException on every refusal */
    public function answer(Request $request, StoredFile $file): StreamedResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $this->mayOpen($user, $file)) {
            throw new NotFoundHttpException;
        }
        try {
            $response = $this->files->serve($request, $file, fn (StoredFile $asked): bool => $this->mayOpen($user, $asked));
        } catch (InvalidSignatureException|AuthorizationException) {
            throw new NotFoundHttpException;
        }

        // The photo is no document: it is shown to every patient once the doctor is listed.
        $credential = CredentialFilePolicy::credentialOf($file);
        if ($credential !== null) {
            $reason = $this->needsReason($user, $credential)
                ? $this->givenReason($request, $user, $file) ?? throw new NotFoundHttpException
                : null;
            $this->audit->audit('doctor_credential.viewed', $credential, [], ['file_ids' => [$file->id]], $reason);
        }

        if ($user->account_kind === 'staff') {
            // A PDF goes out as bytes: our own viewer draws it, and no browser opens it by itself (R13).
            if ($file->mime === 'application/pdf') {
                $response->headers->set('Content-Type', 'application/octet-stream');
            }
            // The name the sender gave may name the person; it stays with the owner (R9, L3).
            $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, self::staffName($file, $credential)));
        }

        return $response;
    }

    private static function staffName(StoredFile $file, ?DoctorCredential $credential): string
    {
        return ($credential === null ? 'photo' : $credential->type).'-'.substr($file->id, 0, 8).'.'.(self::EXTENSIONS[$file->mime] ?? 'bin');
    }

    private function mayOpen(User $user, StoredFile $file): bool
    {
        return Gate::forUser($user)->allows(CredentialFilePolicy::VIEW, $file);
    }

    /** The one question for the link, the button and the answer: true unless the document waits in an open review. */
    private function needsReason(User $user, ?DoctorCredential $credential): bool
    {
        if ($user->account_kind !== 'staff' || $credential === null) {
            return false;
        }

        return $credential->status !== CredentialStatus::Pending->value
            || ! in_array(DB::table('doctors')->where('id', $credential->doctor_id)->value('status'), self::REVIEW_OPEN, true);
    }

    private function givenReason(Request $request, User $user, StoredFile $file): ?string
    {
        $word = $request->query(self::WHY);
        $kept = is_string($word) ? Cache::get(self::key($word, $user, $file)) : null;

        return is_string($kept) ? Crypt::decryptString($kept) : null;
    }

    /** @param  array<string, string>  $parameters */
    private function signed(User $user, StoredFile $file, array $parameters = []): ?string
    {
        $isStaff = $user->account_kind === 'staff';
        $end = $isStaff || CredentialFilePolicy::isPicture($file) ? null : $this->window->openUntil($file);
        try {
            return $this->files->link($file, $isStaff ? self::STAFF_ROUTE : self::OWNER_ROUTE, $parameters, $end);
        } catch (FileUnavailable) {
            // Deleted, or the time ended this very second.
            return null;
        }
    }

    private static function key(string $word, User $user, StoredFile $file): string
    {
        return 'doctors.credential_view:'.hash('sha256', $word.'|'.$user->id.'|'.$file->id);
    }
}
