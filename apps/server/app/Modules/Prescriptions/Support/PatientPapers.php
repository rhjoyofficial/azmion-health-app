<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Prescriptions\Models\Prescription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one door to the prescriptions of a person on the patient's side (plan-WP-17 decision 36): the person, who looks after them, and whoever
 * was allowed the scope `prescriptions`; never one that is hidden from this reader, and never a draft. Every no is a 404.
 */
final readonly class PatientPapers
{
    /** `prescriptions.status` of what was signed at least once. */
    public const array SIGNED = ['signed', 'amended', 'cancelled'];

    public function __construct(private PersonGuard $guard) {}

    public function reader(User $viewer, string $personId): PersonBasis
    {
        return $this->guard->authorize($viewer, $personId, Scope::Prescriptions);
    }

    /** @return Builder<Prescription> */
    public function of(User $viewer, string $personId): Builder
    {
        $this->reader($viewer, $personId);

        return Prescription::query()->whereIn('prescriptions.status', self::SIGNED)->withoutHiddenFor($viewer, $personId);
    }

    /**
     * One paper by its own id: the address names no person, so the person is read from the paper and then asked for (plan-WP-17, "Routes").
     *
     * @return array{0: Prescription, 1: PersonBasis}
     */
    public function find(User $viewer, string $prescriptionId): array
    {
        $personId = Str::isUuid($prescriptionId) ? Prescription::query()->whereKey(strtolower($prescriptionId))->value('person_id') : null;
        if (! is_string($personId)) {
            throw new NotFoundHttpException;
        }
        $basis = $this->reader($viewer, $personId);
        $found = $this->of($viewer, $personId)->whereKey(strtolower($prescriptionId))->first() ?? throw new NotFoundHttpException;

        return [$found, $basis];
    }

    /** The person, or a manager of the family: who says when the medicine began, moves a time and shows something to a doctor. */
    public static function isOwnSide(PersonBasis $basis): bool
    {
        return $basis === PersonBasis::Own || $basis === PersonBasis::FamilyManager;
    }
}
