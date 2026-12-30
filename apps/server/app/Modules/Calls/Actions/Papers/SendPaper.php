<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Papers;

use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\SentPaper;
use App\Modules\Vault\Actions\Uploads\StoreConsultPaper;
use App\Modules\Vault\Support\OneUploadAtATime;
use App\Modules\Vault\Support\StoredPage;
use App\Modules\Vault\Support\UploadRefused;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Http\UploadedFile;

/**
 * One paper beside a call (plan-WP-16 decision 19): it goes through the upload of the record (StoreConsultPaper) and lies in the record of
 * the patient, marked with the consult. A picture is a paper; a PDF becomes pictures on the device, as in the record (plan-WP-18 decision 7).
 *
 * Who may send is not the right to the record but the right to be in this call: a doctor and a guest send too.
 */
final class SendPaper
{
    public function __construct(
        private readonly OneUploadAtATime $oneAtATime,
        private readonly MayEnter $mayEnter,
        private readonly BesideTheCall $beside,
        private readonly StoreConsultPaper $store,
        private readonly KeepPaper $keep,
    ) {}

    /**
     * @throws CallProblem
     * @throws UploadRefused
     * @throws VaultProblem
     */
    public function handle(User $user, Consult $consult, UploadedFile $picture): SentPaper
    {
        return $this->oneAtATime->run($user->id, function () use ($user, $consult, $picture): SentPaper {
            $this->beside->assertOpen($consult, $this->mayEnter->assert($user, $consult));

            return $this->store->handle($user, $consult->person_id, $picture,
                fn (string $uploadId, StoredPage $page): SentPaper => $this->keep->handle($user, $consult->id, $uploadId, $page));
        });
    }
}
