<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Audit\AuditLogger;
use App\Core\Files\ContentType;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\OneUploadAtATime;
use App\Modules\Vault\Support\OutsideTransaction;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\RedrawFunnel;
use App\Modules\Vault\Support\UploadRefused;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Keeps the PDF a report came as, beside the pictures of its pages (CR-30, plan-WP-18 decision 7): only the patient's own
 * side ever gets it back. One for each upload; a second one is answered with the first. A PDF that is refused costs the
 * PDF: the pages and the upload go on.
 *
 * The file is stored first and named by the session in a short transaction after it (decision 9). When that finds the
 * place taken or the upload closed, the file just stored is deleted in the same request.
 */
final class AddOriginalPdf
{
    /** Always this one: the name the person's file had is health data ("rahim-hiv-report.pdf"). */
    private const string NAME = 'original.pdf';

    private const int MB = 1048576;

    public function __construct(
        private readonly VaultAccess $access,
        private readonly PersonRow $person,
        private readonly OneUploadAtATime $oneAtATime,
        private readonly RedrawFunnel $funnel,
        private readonly FileStore $files,
        private readonly FilesPointedAt $pointedAt,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @throws UploadRefused */
    public function handle(User $actor, UploadSession $session, UploadedFile $pdf): StoredFile
    {
        OutsideTransaction::required('AddOriginalPdf');
        if ($session->user_id !== $actor->id) {
            throw new NotFoundHttpException;
        }
        $this->access->authorize($actor, $session->person_id, VaultRight::Upload);

        return $this->oneAtATime->run($actor->id, fn (): StoredFile => $this->keep($actor, $session->id, $pdf));
    }

    private function keep(User $actor, string $sessionId, UploadedFile $pdf): StoredFile
    {
        $session = $this->openSession($sessionId);
        if ($session->original_file_id !== null) {
            return StoredFile::query()->whereKey($session->original_file_id)->firstOrFail();
        }

        $stored = $this->store($session, $pdf);
        try {
            $keptId = DB::transaction(fn (): string => $this->attach($actor, $session, $stored), 2);
        } catch (Throwable $e) {
            rescue(fn () => $this->deleteUnlessNamed($session->id, $stored));
            throw $e;
        }
        if ($keptId === $stored->id) {
            return $stored;
        }
        $this->files->delete($stored, 'upload has an original already');

        return StoredFile::query()->whereKey($keptId)->firstOrFail();
    }

    /**
     * An error does not say that the work was undone: the commit may have gone through and only its answer was lost. So the
     * rows are asked first, under the lock of the session, which waits for a commit that is still on its way. When they
     * cannot be asked, the file stays, and the sweep takes it later if no row names it.
     */
    private function deleteUnlessNamed(string $sessionId, StoredFile $stored): void
    {
        $isNamed = DB::transaction(function () use ($sessionId, $stored): bool {
            UploadSession::query()->whereKey($sessionId)->lockForUpdate()->first(['id']);

            return $this->pointedAt->among([$stored->id]) !== [];
        });
        if (! $isNamed) {
            $this->files->delete($stored, 'upload closed meanwhile');
        }
    }

    private function store(UploadSession $session, UploadedFile $pdf): StoredFile
    {
        try {
            $maxMb = $this->settings->int('vault.pdf_original_max_mb');
            if ((int) $pdf->getSize() > $maxMb * self::MB) {
                throw FileRefused::size($maxMb);
            }
            // The store would take a picture too; here only a PDF has a meaning.
            $type = ContentType::sniff((string) file_get_contents($pdf->getPathname(), length: ContentType::HEAD_BYTES));
            if ($type !== 'application/pdf') {
                throw FileRefused::type($type, ['application/pdf']);
            }

            return $this->funnel->run(fn (): StoredFile => $this->files->store(ObjectPath::vaultPage($session->person_id), $pdf,
                originalName: self::NAME, ownerPersonId: $session->person_id, uploadedBy: $session->user_id));
        } catch (FileRefused $refused) {
            DB::transaction(fn () => $this->audit->audit('vault.upload.refused', $session, reason: "pdf_not_kept:{$refused->reason}"));
            throw UploadRefused::because('pdf_not_kept', why: $refused->reason);
        }
    }

    /** Under the locks of the person and the session, in that order: the id of the original this upload keeps, this one or one that was faster. */
    private function attach(User $actor, UploadSession $session, StoredFile $stored): string
    {
        // Asked again under the lock: the right may have ended while the file was on its way.
        $this->person->lock($session->person_id);
        $this->access->authorize($actor, $session->person_id, VaultRight::Upload);
        // A write that names no key column: it holds the row and makes a second one wait (CLAUDE.md, 19 Dec).
        DB::update('UPDATE upload_sessions SET updated_at = updated_at WHERE id = ?', [$session->id]);
        $session = $this->openSession($session->id);
        if ($session->original_file_id !== null) {
            return $session->original_file_id;
        }

        $session->update(['original_file_id' => $stored->id]);
        $this->audit->audit('vault.upload.original_kept', $session, ['original_file_id' => null], ['original_file_id' => $stored->id]);

        return $stored->id;
    }

    /** The session as it stands now, when it still takes files and came from a PDF. */
    private function openSession(string $id): UploadSession
    {
        $session = UploadSession::query()->findOrFail($id);
        if (! UploadStatus::from($session->status)->isOpen() || $session->expires_at <= $this->clock->now()) {
            throw UploadRefused::because('upload_closed');
        }
        if (! $session->from_pdf) {
            throw UploadRefused::because('not_from_pdf');
        }

        return $session;
    }
}
