<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Takes an own document that nobody has decided about out of an application that can still be changed: the rows in the
 * transaction, the files after the commit. A decided document stays, it is part of what the reviewer saw; so does one that
 * was accepted once and waits again (PapersToCheckAgain).
 */
final class RemoveDraftCredential
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem */
    public function handle(User $user, string $credentialId): void
    {
        DB::transaction(function () use ($user, $credentialId): void {
            $doctor = $this->own->lockApplication($user);
            $credential = $doctor->credentials()->whereKey($credentialId)->where('status', CredentialStatus::Pending->value)->whereNull('verified_at')->first()
                ?? throw (new ModelNotFoundException)->setModel(DoctorCredential::class);
            $files = StoredFile::query()->whereKey($credential->file_id)
                ->orWhereIn('id', $credential->pages()->reorder()->select('file_id'))->get();

            $this->audit->audit('doctor_credential.removed', $credential, [
                'type' => $credential->type, 'number_masked' => $credential->maskedNumber(), 'file_ids' => $files->modelKeys(),
            ]);
            $credential->delete();
            ETag::touch('doctors', $doctor->id);
            DB::afterCommit(function () use ($files): void {
                foreach ($files as $file) {
                    try {
                        $this->files->delete($file, 'document removed by the applicant');
                    } catch (Throwable $e) {
                        // No page leads to it any more; somebody must clean up the object.
                        report($e);
                    }
                }
            });
        }, 3);
    }
}
