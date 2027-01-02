<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Modules\Calls\Models\Consult;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/** Finds consults for a module that may not use the Calls models (plan-WP-17). It asks nobody's right: the caller does. */
final readonly class ConsultStates
{
    public function __construct(private AccessLogger $access) {}

    /** Null: there is none with this id, or the id is no id at all. */
    public function find(string $consultId): ?ConsultState
    {
        $consult = Str::isUuid($consultId) ? Consult::query()->find($consultId) : null;

        return $consult === null ? null : ConsultState::of($consult);
    }

    /** @throws ModelNotFoundException a 404 for whoever asked with that id */
    public function get(string $consultId): ConsultState
    {
        return $this->find($consultId) ?? throw (new ModelNotFoundException)->setModel(Consult::class, [$consultId]);
    }

    /** Null: no consult has come of this visit. */
    public function idOfVisit(string $bookingId): ?string
    {
        return Consult::query()->where('booking_id', $bookingId)->first(['id'])?->id;
    }

    /** Somebody has read the patient in this consult: one row in the access log. */
    public function wasRead(string $consultId, AccessBasis $basis = AccessBasis::Consult): void
    {
        $consult = Consult::query()->findOrFail($consultId);
        $this->access->log($consult->person_id, $consult, $basis);
    }
}
