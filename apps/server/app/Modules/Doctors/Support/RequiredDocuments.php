<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\DoctorDocumentType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which documents a doctor must have, in one place (plan-WP-11 decisions 15 and 20). The admin's list is the only source:
 * the active types marked required, and the ones for a speciality other than general practice only when the doctor has
 * such a speciality. Sending an application, approving it and the "document missing" list all ask here.
 */
final class RequiredDocuments
{
    public function __construct(private readonly Clock $clock) {}

    /** @return Collection<int, DoctorDocumentType> in the admin's order */
    public function of(string $doctorId): Collection
    {
        return $this->types($this->pairs()->where('d.id', $doctorId));
    }

    /**
     * What is still missing before the application can be sent: a type with no document that waits or was accepted.
     *
     * @return Collection<int, DoctorDocumentType>
     */
    public function missingForSubmit(string $doctorId): Collection
    {
        return $this->types($this->pairs()->where('d.id', $doctorId)->whereNotExists(
            fn (Builder $c) => $this->held($c)->whereIn('c.status', [CredentialStatus::Pending->value, CredentialStatus::Verified->value]),
        ));
    }

    /**
     * What stands in the way of an approval: a type with no accepted document that is still good. One that has ended does not
     * count, whether the hourly job has seen it or not; a registration without an end never counts.
     *
     * @param  list<string>  $verifying  the types this very decision accepts; the caller checks the dates typed for them
     * @return Collection<int, DoctorDocumentType>
     */
    public function missingForApproval(string $doctorId, array $verifying = []): Collection
    {
        return $this->types($this->pairs()->where('d.id', $doctorId)->whereNotIn('t.code', $verifying)
            ->whereNotExists(fn (Builder $c) => $this->good($this->held($c))));
    }

    /**
     * What a doctor needs before a speciality other than general practice is given to them, whether they have one already or
     * not: the types the list asks for because of it, without an accepted document that is still good.
     *
     * @return Collection<int, DoctorDocumentType>
     */
    public function missingForSpeciality(string $doctorId): Collection
    {
        $wanted = DB::table('doctors as d')->crossJoin('doctor_document_types as t')->where('d.id', $doctorId)
            ->where('t.is_active', true)->where('t.is_required', true)->where('t.required_when', DoctorDocumentType::NON_GP_SPECIALITY);

        return $this->types($wanted->whereNotExists(fn (Builder $c) => $this->good($this->held($c))));
    }

    /**
     * The "document missing" tasks: approved doctors with no accepted document of a type they must have, one row
     * (`doctor_id`, `type`) each. It is a question, not a table, and it takes nothing away from the doctor.
     */
    public function tasks(?string $type = null, ?string $doctorId = null): Builder
    {
        return $this->pairs()->where('d.status', DoctorStatus::Approved->value)
            ->when($type !== null, fn (Builder $q) => $q->where('t.code', $type))
            ->when($doctorId !== null, fn (Builder $q) => $q->where('d.id', $doctorId))
            ->whereNotExists(fn (Builder $c) => $this->held($c)->where('c.status', CredentialStatus::Verified->value))
            ->select(['d.id as doctor_id', 't.code as type']);
    }

    /**
     * What every applicant is asked for, whatever the speciality: the list on the public sign-up page.
     *
     * @return Collection<int, DoctorDocumentType>
     */
    public static function ofEveryone(): Collection
    {
        return DoctorDocumentType::query()->where('is_active', true)->where('is_required', true)
            ->where('required_when', DoctorDocumentType::ALWAYS)->orderBy('sort')->orderBy('code')->get();
    }

    /** Every doctor (d) beside every type (t) that doctor must have. */
    private function pairs(): Builder
    {
        return DB::table('doctors as d')->crossJoin('doctor_document_types as t')
            ->whereNull('d.erased_at')->where('t.is_active', true)->where('t.is_required', true)
            ->where(fn (Builder $q) => $q->where('t.required_when', DoctorDocumentType::ALWAYS)
                ->orWhereExists(fn (Builder $s) => $s->selectRaw('1')->from('doctor_specialities as ds')
                    ->join('specialities as s', 's.id', '=', 'ds.speciality_id')
                    ->whereColumn('ds.doctor_id', 'd.id')->where('s.is_gp', false)));
    }

    /** Accepted, and good beyond today. */
    private function good(Builder $held): Builder
    {
        $today = DhakaTime::date($this->clock->now());

        return $held->where('c.status', CredentialStatus::Verified->value)->where(fn (Builder $q) => $q->where('c.expires_on', '>', $today)
            ->orWhere(fn (Builder $open) => $open->whereNull('c.expires_on')->where('c.type', '<>', DoctorDocumentType::BMDC_REGISTRATION)));
    }

    /** The documents of the pair's doctor and type. */
    private function held(Builder $query): Builder
    {
        return $query->selectRaw('1')->from('doctor_credentials as c')
            ->whereColumn('c.doctor_id', 'd.id')->whereColumn('c.type', 't.code');
    }

    /** @return Collection<int, DoctorDocumentType> */
    private function types(Builder $pairs): Collection
    {
        return DoctorDocumentType::query()->whereIn('code', $pairs->select('t.code'))->orderBy('sort')->orderBy('code')->get();
    }
}
