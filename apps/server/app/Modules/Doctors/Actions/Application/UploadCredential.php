<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Files\ContentType;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Http\ETag;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\CredentialUpload;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\ReviewerNotices;
use App\Modules\Doctors\Support\UploadRefusal;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A document of an application, a renewal, or the answer to "a document is missing" (plan-WP-11 decisions 13, 15, 16, 20).
 *
 * What a file is, is read from its bytes. A picture is drawn again and only the drawing is stored; a PDF is kept as sent,
 * once its size, its pages and its content are checked, or refused: never cleaned. The files are written before the
 * transaction and removed when it fails; the type is read again under a share lock in the transaction that writes the
 * document, so an upload and a switched-off type happen one after the other.
 *
 * The answer can be lost after the document was kept, and the page then offers to send the file again: a file that a
 * waiting document of the same type holds already is that document, never a second one.
 */
final class UploadCredential
{
    /** Guards against a flood, not business values (decision 12): documents that wait or are accepted, pages of one. */
    public const int MAX_CREDENTIALS = 20;

    public const int MAX_PICTURES = 4;

    private const int MIN_PICTURE_SIDE = 600;

    private const int MB = 1048576;

    private const string PDF = 'application/pdf';

    public function __construct(
        private readonly OwnDoctor $own,
        private readonly SettingsService $settings,
        private readonly ImageReencoder $reencoder,
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem */
    public function toApplication(User $user, CredentialUpload $upload): DoctorCredential
    {
        return $this->upload($user, $upload, fn (): Doctor => $this->own->lockApplication($user), isApplication: true);
    }

    /**
     * After the approval: a renewal, or a document that is missing. The accepted one stays accepted until a reviewer decides.
     *
     * @throws DoctorProblem
     */
    public function toProfile(User $user, CredentialUpload $upload): DoctorCredential
    {
        return $this->upload($user, $upload, fn (): Doctor => $this->own->lockPractising($user), isApplication: false);
    }

    /** @param  callable(): Doctor  $lock  takes the doctor's row and checks the status */
    private function upload(User $user, CredentialUpload $upload, callable $lock, bool $isApplication): DoctorCredential
    {
        $doctorId = $this->own->get($user)->id;
        $mimes = $this->mimesOf($upload);
        // Asked before the heavy work and again under the lock.
        $this->assertTypeTakes(DoctorDocumentType::query()->where('code', $upload->type)->first(), $upload, $mimes);

        $kept = [];
        $isSaved = false;
        $isRepeated = false;
        try {
            foreach ($upload->files as $index => $file) {
                $kept[] = $mimes[$index] === self::PDF ? $this->keepPdf($file, $doctorId, $user) : $this->keepPicture($file, $doctorId, $user);
            }

            $credential = DB::transaction(function () use ($upload, $lock, $mimes, $kept, $isApplication, &$isSaved, &$isRepeated): DoctorCredential {
                // A notice that fails after the commit must not take the files of a saved change.
                DB::afterCommit(function () use (&$isSaved): void {
                    $isSaved = true;
                });
                $doctor = $lock();
                $this->assertTypeTakes(
                    DoctorDocumentType::query()->where('code', $upload->type)->sharedLock()->first(), $upload, $mimes,
                );
                $same = $this->sameDocument($doctor, $upload, array_map(fn (array $page): string => $page['file']->sha256, $kept));
                $isRepeated = $same !== null;
                if ($same !== null) {
                    return $this->withLatestEntries($doctor, $same, $upload);
                }
                $credential = $upload->addTo === null
                    ? $this->newCredential($doctor, $upload, $kept[0]['file'])
                    : $this->waitingCredential($doctor, $upload, count($kept));
                $sort = (int) $credential->pages()->max('sort');
                foreach ($kept as $page) {
                    DoctorCredentialFile::query()->create([
                        'credential_id' => $credential->id, 'file_id' => $page['file']->id, 'sort' => ++$sort, 'page_count' => $page['pages'],
                    ]);
                }
                if ($upload->addTo !== null) {
                    // A reviewer who opened the document before this page came must not decide on it unseen.
                    ETag::touch('doctor_credentials', $credential->id);
                }
                ETag::touch('doctors', $doctor->id);
                $this->record($credential, $upload, array_map(fn (array $page): string => $page['file']->id, $kept));
                if (! $isApplication && $upload->addTo === null) {
                    ReviewerNotices::credential();
                }

                return $credential;
            }, 3);
            foreach ($isRepeated ? $kept : [] as $page) {
                $this->files->delete($page['file'], 'the document is there already');
            }

            return $credential;
        } catch (Throwable $e) {
            foreach ($isSaved ? [] : $kept as $page) {
                $this->files->delete($page['file'], 'document not kept');
            }

            throw $e;
        }
    }

    /**
     * The document that holds these files already, read under the doctor's lock: it waits, is of this type, and is the
     * one the picture was meant for, or renews the same document.
     *
     * @param  list<string>  $hashes
     */
    private function sameDocument(Doctor $doctor, CredentialUpload $upload, array $hashes): ?DoctorCredential
    {
        return $doctor->credentials()
            ->where('type', $upload->type)->where('status', CredentialStatus::Pending->value)
            ->when($upload->addTo !== null,
                fn (Builder $query) => $query->whereKey($upload->addTo),
                fn (Builder $query) => $query->where('replaces_id', $upload->replacesId))
            ->with('pages.file')->orderBy('created_at')->orderBy('id')->get()
            ->first(fn (DoctorCredential $credential): bool => array_diff(
                $hashes, $credential->pages->map(fn (DoctorCredentialFile $page): string => $page->file->sha256)->all(),
            ) === []);
    }

    /** The number and the day can have been put right between the two tries: what was typed last counts. */
    private function withLatestEntries(Doctor $doctor, DoctorCredential $credential, CredentialUpload $upload): DoctorCredential
    {
        $credential->fill(array_filter(
            ['number' => $upload->number, 'issued_on' => $upload->issuedOn], fn (?string $value): bool => $value !== null,
        ));
        if ($upload->addTo !== null || ! $credential->isDirty()) {
            return $credential;
        }
        $credential->save();
        ETag::touch('doctor_credentials', $credential->id);
        ETag::touch('doctors', $doctor->id);
        $this->record($credential, $upload, $credential->pages->pluck('file_id')->all());

        return $credential;
    }

    /** @param  array<int, string>  $fileIds */
    private function record(DoctorCredential $credential, CredentialUpload $upload, array $fileIds): void
    {
        $this->audit->audit('doctor_credential.uploaded', $credential, [], [
            'type' => $credential->type, 'status' => $credential->status, 'number_masked' => $credential->maskedNumber(),
            'issued_on' => $upload->issuedOn, 'replaces_id' => $credential->replaces_id, 'file_ids' => $fileIds,
        ]);
    }

    /**
     * The real type of each file; one PDF or pictures, never both.
     *
     * @return list<string>
     */
    private function mimesOf(CredentialUpload $upload): array
    {
        if ($upload->files === []) {
            throw UploadRefusal::problem('file_missing');
        }
        $mimes = [];
        foreach ($upload->files as $file) {
            $head = (string) file_get_contents($file->getRealPath(), length: ContentType::HEAD_BYTES);
            $mime = ContentType::sniff($head);
            if ($mime === null || ! in_array($mime, [self::PDF, ...ImageLimits::TYPES], true)) {
                throw UploadRefusal::type($head);
            }
            $mimes[] = $mime;
        }
        if (in_array(self::PDF, $mimes, true) && (count($mimes) > 1 || $upload->addTo !== null)) {
            throw UploadRefusal::problem('files_mixed');
        }
        if (count($mimes) > self::MAX_PICTURES) {
            throw UploadRefusal::problem('too_many_pictures');
        }

        return $mimes;
    }

    /** @param  list<string>  $mimes */
    private function assertTypeTakes(?DoctorDocumentType $type, CredentialUpload $upload, array $mimes): void
    {
        if ($type === null || ! $type->is_active) {
            throw UploadRefusal::problem('document_type_inactive', 'type');
        }
        if (array_diff($mimes, $type->accepts) !== []) {
            throw UploadRefusal::problem('format_not_accepted');
        }
        // An NID number is never asked for; one that is sent all the same is refused, not dropped in silence (decision 15).
        if ($upload->number !== null && (! $type->has_number || $type->code === DoctorDocumentType::NID)) {
            throw UploadRefusal::problem('number_not_asked', 'number');
        }
    }

    /** @return array{file: StoredFile, pages: null} */
    private function keepPicture(UploadedFile $file, string $doctorId, User $user): array
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        try {
            $picture = $this->reencoder->reencode($bytes, new ImageLimits(minSide: self::MIN_PICTURE_SIDE, downscale: true, onWhite: true));
        } catch (FileRefused $refused) {
            throw UploadRefusal::of($refused, $bytes);
        }

        return [
            'file' => $this->files->storeGenerated(ObjectPath::doctorCredential($doctorId), $picture->bytes, $picture->mime, createdBy: $user->id),
            'pages' => null,
        ];
    }

    /** @return array{file: StoredFile, pages: int} */
    private function keepPdf(UploadedFile $file, string $doctorId, User $user): array
    {
        if ((int) $file->getSize() > $this->settings->int('doctors.document_max_mb') * self::MB) {
            throw UploadRefusal::problem('pdf_too_big');
        }
        try {
            $pdf = $this->files->storePdf(ObjectPath::doctorCredential($doctorId), $file, $this->settings->int('doctors.document_max_pages'), $user->id);
        } catch (FileRefused $refused) {
            throw UploadRefusal::of($refused, '');
        }

        return ['file' => $pdf->file, 'pages' => $pdf->pages];
    }

    private function newCredential(Doctor $doctor, CredentialUpload $upload, StoredFile $first): DoctorCredential
    {
        $held = $doctor->credentials()->whereIn('status', [CredentialStatus::Pending->value, CredentialStatus::Verified->value])->count();
        if ($held >= self::MAX_CREDENTIALS) {
            throw UploadRefusal::problem('too_many_documents');
        }
        if ($upload->replacesId !== null) {
            $old = $doctor->credentials()->whereKey($upload->replacesId)->first()
                ?? throw (new ModelNotFoundException)->setModel(DoctorCredential::class);
            if ($old->type !== $upload->type || $old->status !== CredentialStatus::Verified->value) {
                throw new DoctorProblem('renewal_not_possible', 422, 'files', 'doctors');
            }
            if ($doctor->credentials()->where('replaces_id', $old->id)->where('status', CredentialStatus::Pending->value)->exists()) {
                throw new DoctorProblem('renewal_waiting', 409, 'files', 'doctors');
            }
        }

        return DoctorCredential::query()->create([
            'doctor_id' => $doctor->id, 'type' => $upload->type, 'number' => $upload->number, 'issued_on' => $upload->issuedOn,
            'file_id' => $first->id, 'status' => CredentialStatus::Pending->value, 'replaces_id' => $upload->replacesId,
        ]);
    }

    /** The own document the next picture belongs to: it still waits, is of this type, holds pictures and has room. */
    private function waitingCredential(Doctor $doctor, CredentialUpload $upload, int $more): DoctorCredential
    {
        $credential = $doctor->credentials()->whereKey($upload->addTo)->first()
            ?? throw (new ModelNotFoundException)->setModel(DoctorCredential::class);
        if ($credential->status !== CredentialStatus::Pending->value || $credential->type !== $upload->type) {
            throw new DoctorProblem('document_decided', 409, 'files', 'doctors');
        }
        $pages = $credential->pages()->with('file')->get();
        if ($pages->contains(fn (DoctorCredentialFile $page): bool => $page->file->mime === self::PDF)) {
            throw UploadRefusal::problem('files_mixed');
        }
        if ($pages->count() + $more > self::MAX_PICTURES) {
            throw UploadRefusal::problem('too_many_pictures');
        }

        return $credential;
    }
}
