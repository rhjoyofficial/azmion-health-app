<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\StoredPage;
use App\Modules\Vault\Support\UploadRefused;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultProblem;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The upload of one picture beside a consult (plan-WP-16 decision 19): drawn again, made small and sealed as every page of the record.
 * Who may send is the question of the module of the calls: a doctor and a guest have no right to the record and send too.
 *
 * The picture is stored first and named in a short transaction after it, the `$keep` of the caller, as in AddUploadPage. When that
 * refuses, the file just stored goes again.
 */
final class StoreConsultPaper
{
    public function __construct(
        private readonly StoreUploadPage $store,
        private readonly FilesPointedAt $references,
        private readonly FileStore $files,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @template TKept
     *
     * @param  Closure(string, StoredPage): TKept  $keep  gets the id of the upload and the stored picture
     * @return TKept
     *
     * @throws UploadRefused
     * @throws VaultProblem
     */
    public function handle(User $sender, string $personId, UploadedFile $picture, Closure $keep): mixed
    {
        $this->refuseFullVault($personId);
        $upload = UploadSession::query()->create([
            'user_id' => $sender->id, 'person_id' => $personId, 'status' => UploadStatus::Received->value, 'page_count' => 1, 'from_pdf' => false,
            'original_size_bytes' => (int) $picture->getSize(), 'target_bytes' => $this->settings->int('uploads.target_kb') * 1024,
            'expires_at' => $this->clock->now()->addHours(OpenUpload::LIVES_HOURS),
        ]);
        $page = $this->store->handle($upload, 1, $picture);
        try {
            return $keep($upload->id, $page);
        } catch (Throwable $failed) {
            $this->forget($upload->id, $page->file);
            throw $failed;
        }
    }

    /** The ceiling of OpenUpload, here too: otherwise a call would be the way around it. */
    private function refuseFullVault(string $personId): void
    {
        $maxMb = $this->settings->int('vault.max_stored_mb');
        $bytes = (int) StoredFile::query()->where('bucket', Bucket::Vault->value)->where('owner_person_id', $personId)->whereNull('deleted_at')->sum('size_bytes');
        if ($bytes >= $maxMb * 1024 * 1024) {
            throw new VaultProblem('vault_full', 409, values: ['mb' => $maxMb]);
        }
    }

    /** The file just stored goes again, unless a row names it: the answer of a commit can be lost. What fails here the sweep finds. */
    private function forget(string $uploadId, StoredFile $file): void
    {
        try {
            $isNamed = DB::transaction(function () use ($uploadId, $file): bool {
                UploadSession::query()->whereKey($uploadId)->lockForUpdate()->first(['id']);

                return $this->references->among([$file->id]) !== [];
            });
            if (! $isNamed) {
                $this->files->delete($file, 'paper of a call not kept');
            }
        } catch (Throwable $failed) {
            report($failed);
        }
    }
}
