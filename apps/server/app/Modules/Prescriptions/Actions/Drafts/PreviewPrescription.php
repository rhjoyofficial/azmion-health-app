<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Drafts;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Prescriptions\Support\Prepared;
use App\Modules\Prescriptions\Support\PrepareWords;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\WritingRules;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** What will be signed, as it will stand on the paper, and what is still in the way (plan-WP-17 decisions 9 and 22). It writes nothing. */
final class PreviewPrescription
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly WritingRules $rules,
        private readonly PrepareWords $prepare,
    ) {}

    /**
     * @param  string|null  $version  the version the page has saved
     *
     * @throws StaleWrite the draft was saved in another window
     */
    public function handle(User $doctor, string $consultId, ?string $version): Prepared
    {
        // One moment for all reads: the words and the check speak of the same draft.
        return DB::transaction(function () use ($doctor, $consultId, $version): Prepared {
            $consult = $this->access->ownConsult($doctor, $consultId);
            $prescription = $this->rules->living($consultId) ?? throw new NotFoundHttpException;
            $draft = $this->rules->draftOf($prescription) ?? throw new RxProblem('signed');
            ETag::check('prescription_versions', $draft->id, $version);

            return $this->prepare->of($prescription, $draft, $consult);
        });
    }
}
