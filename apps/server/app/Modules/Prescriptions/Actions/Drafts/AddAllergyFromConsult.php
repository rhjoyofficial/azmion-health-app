<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Drafts;

use App\Models\User;
use App\Modules\Accounts\Actions\Profile\AddAllergyFromDoctor;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxProblem;

/**
 * "Add to the profile": what the patient said about an allergy today is stored there, with the doctor as its source (plan-WP-17 decision
 * 7). The tap is the doctor's, and only the doctor of the consult may.
 */
final readonly class AddAllergyFromConsult
{
    public function __construct(private RxAccess $access, private AddAllergyFromDoctor $allergies) {}

    /**
     * @return array{words: string, saidBy: string}
     *
     * @throws RxProblem allergies_full
     */
    public function handle(User $doctor, string $consultId, string $words): array
    {
        try {
            return $this->allergies->handle($doctor, $this->access->ownConsult($doctor, $consultId)->personId, $words);
        } catch (AccountsProblem) {
            throw new RxProblem('allergies_full', field: 'words');
        }
    }
}
