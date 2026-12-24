<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Jobs\SendDocumentMissingNoticesJob;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The list of documents a doctor must send (plan-WP-11 decision 15): the one source of what stands between an application
 * and an approval, so a write asks for a fresh confirmation. A type is never deleted and its code never changes. Two things
 * no admin can switch off: the BMDC registration, always asked and always with an end date, and the rule that the number of
 * an NID is never stored.
 *
 * A type that becomes required takes nothing away from a doctor who works here; each one who lacks it is told, after the
 * commit, by a queued job.
 *
 * @phpstan-type TypeFields array{name_bn: string, name_en: string, is_required: bool, required_when: string, accepts: list<string>, has_number: bool, has_expiry: bool, sort: int, is_active: bool}
 */
final class SaveDocumentType
{
    /** @var list<string> */
    public const array FORMATS = ['image/jpeg', 'image/png', 'application/pdf'];

    public function __construct(private readonly ReviewGuard $guard, private readonly AuditLogger $audit) {}

    /**
     * @param  TypeFields  $fields
     *
     * @throws DoctorProblem
     */
    public function create(User $actor, array $fields, string $reason): DoctorDocumentType
    {
        return $this->write($actor, $reason, function (string $reason) use ($fields): DoctorDocumentType {
            $this->assertNamesFree($fields, null);
            $type = DoctorDocumentType::query()->create([...$fields, 'code' => $this->freeCode($fields['name_en']), 'is_system' => false]);
            $this->audit->audit('doctor_document_type.created', $type, [], ['code' => $type->code, ...$fields], $reason);
            if ($type->is_active && $type->is_required) {
                SendDocumentMissingNoticesJob::queueFor($type->code);
            }

            return $type;
        });
    }

    /**
     * @param  TypeFields  $fields
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function update(User $actor, string $typeId, array $fields, string $reason, ?string $version): DoctorDocumentType
    {
        return $this->write($actor, $reason, function (string $reason) use ($typeId, $fields, $version): DoctorDocumentType {
            ETag::check('doctor_document_types', $typeId, $version);
            $type = DoctorDocumentType::query()->findOrFail($typeId);
            $this->assertAllowed($type, $fields);
            $this->assertNamesFree($fields, $type->id);

            $before = $type->only(array_keys($fields));
            $type->update($fields);
            $changed = array_keys(array_filter($fields, fn (mixed $value, string $key): bool => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
            $this->audit->audit('doctor_document_type.updated', $type, array_intersect_key($before, array_flip($changed)), array_intersect_key($fields, array_flip($changed)), $reason);
            ETag::touch('doctor_document_types', $type->id);
            if ($this->asksMore($before, $fields)) {
                SendDocumentMissingNoticesJob::queueFor($type->code);
            }

            return $type;
        });
    }

    /** @param  Closure(string): DoctorDocumentType  $work */
    private function write(User $actor, string $reason, Closure $work): DoctorDocumentType
    {
        $this->guard->check($actor, PermissionKeys::SPECIALITIES_MANAGE);
        $reason = ReviewGuard::reason($reason);

        return DB::transaction(function () use ($work, $reason): DoctorDocumentType {
            // One writer of this small list at a time, so two new types never get one name or one code. An upload reads the
            // type FOR SHARE and does not wait for this lock, only for the row that is being changed.
            DB::statement('LOCK TABLE doctor_document_types IN SHARE ROW EXCLUSIVE MODE');

            return $work($reason);
        }, 3);
    }

    /** @param  TypeFields  $fields */
    private function assertAllowed(DoctorDocumentType $type, array $fields): void
    {
        if ($type->code === DoctorDocumentType::BMDC_REGISTRATION
            && ! ($fields['is_required'] && $fields['is_active'] && $fields['has_expiry'] && $fields['required_when'] === DoctorDocumentType::ALWAYS)) {
            throw new DoctorProblem('registration_is_locked', 422, 'is_required', 'doctors_admin');
        }
        if ($type->code === DoctorDocumentType::NID && $fields['has_number']) {
            throw new DoctorProblem('nid_number_never', 422, 'has_number', 'doctors_admin');
        }
    }

    /** @param  TypeFields  $fields */
    private function assertNamesFree(array $fields, ?string $exceptId): void
    {
        foreach (['name_bn', 'name_en'] as $name) {
            $taken = DoctorDocumentType::query()->whereRaw("lower({$name}) = lower(?)", [$fields[$name]])
                ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))->exists();
            if ($taken) {
                throw new DoctorProblem('type_name_taken', 422, $name, 'doctors_admin');
            }
        }
    }

    /** Made once from the English name; a clash gets a number, as the address of a speciality does. */
    private function freeCode(string $nameEn): string
    {
        $base = Str::limit(Str::slug($nameEn, '_'), 60, '');
        $base = trim($base, '_') === '' ? 'document' : trim($base, '_');
        $taken = DoctorDocumentType::query()->pluck('code')->all();
        for ($code = $base, $n = 2; in_array($code, $taken, true); $n++) {
            $code = "{$base}_{$n}";
        }

        return $code;
    }

    /**
     * Is somebody asked now who was not asked before?
     *
     * @param  array<string, mixed>  $before
     * @param  TypeFields  $after
     */
    private function asksMore(array $before, array $after): bool
    {
        $asked = fn (array $f): bool => $f['is_active'] === true && $f['is_required'] === true;

        return $asked($after) && (! $asked($before)
            || ($before['required_when'] !== DoctorDocumentType::ALWAYS && $after['required_when'] === DoctorDocumentType::ALWAYS));
    }
}
