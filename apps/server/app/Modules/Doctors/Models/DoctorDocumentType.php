<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Factories\Doctors\DoctorDocumentTypeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of document a doctor sends, from the admin's own list (plan-WP-11 decision 15). There is no enum: a type an admin
 * adds is read like any other. The three codes the program itself names are constants. A type is never deleted and its
 * code never changes; which types a doctor must have is answered by Support\RequiredDocuments only.
 */
#[UseFactory(DoctorDocumentTypeFactory::class)]
final class DoctorDocumentType extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DoctorDocumentTypeFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_document_types';

    protected $guarded = [];

    /** The BMDC registration: always required, and never verified without its end date. */
    public const string BMDC_REGISTRATION = 'bmdc_registration';

    /** The national ID card: its number is never asked for and never stored. */
    public const string NID = 'nid';

    public const string SPECIALIST_CERTIFICATE = 'specialist_certificate';

    /** `required_when`: for every doctor. */
    public const string ALWAYS = 'always';

    /** `required_when`: only for a doctor with a speciality other than general practice. */
    public const string NON_GP_SPECIALITY = 'non_gp_speciality';

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'code' => AuditField::Clear,
            'name_bn' => AuditField::Clear,
            'name_en' => AuditField::Clear,
            'required_when' => AuditField::Clear,
            'accepts' => AuditField::Clear,
            'sort' => AuditField::Clear,
        ];
    }

    /**
     * Route binding and lists. Who manages the specialities; upload forms read the active types through RequiredDocuments.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (! DoctorRows::staffHolds($user, PermissionKeys::SPECIALITIES_MANAGE)) {
            $query->whereRaw('false');
        }
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'accepts' => PgArray::class,
            'has_number' => 'boolean',
            'has_expiry' => 'boolean',
            'sort' => 'integer',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<DoctorCredential, $this> */
    public function credentials(): HasMany
    {
        return $this->hasMany(DoctorCredential::class, 'type', 'code');
    }
}
