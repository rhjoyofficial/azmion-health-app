<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A registration, certificate or ID document of a doctor, with its file (spec/02 doctor_credentials).
 * A renewal points at the credential it replaces (FR-DOC-08).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DoctorCredentialFactory::class)]
final class DoctorCredential extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<DoctorCredentialFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_credentials';

    protected $guarded = [];

    /**
     * The number stands in the log only as maskedNumber() (decision 52); a raw one would be kept as a hash.
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return [
            'number_masked' => AuditField::Clear,
            'number' => AuditField::Personal,
            'issued_on' => AuditField::Clear,
            'expires_on' => AuditField::Clear,
            'file_ids' => AuditField::Clear,
            'check_note' => AuditField::Personal,
        ];
    }

    /**
     * Route binding and lists. Staff who decide applications or documents; a login sees its own.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if (DoctorRows::staffHolds($user, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE)) {
            return;
        }

        $query->whereIn('doctor_id', DoctorRows::ownIds($user));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'issued_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'verified_at' => 'immutable_datetime',
            'warned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /** The last three characters behind three dots, whole numbers of three characters or less not at all. */
    public function maskedNumber(): ?string
    {
        if ($this->number === null) {
            return null;
        }

        return mb_strlen($this->number) > 3 ? '...'.mb_substr($this->number, -3) : '...';
    }

    /** @return BelongsTo<DoctorDocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DoctorDocumentType::class, 'type', 'code');
    }

    /**
     * The pages, page 1 first.
     *
     * @return HasMany<DoctorCredentialFile, $this>
     */
    public function pages(): HasMany
    {
        return $this->hasMany(DoctorCredentialFile::class, 'credential_id')->orderBy('sort');
    }

    /** @return BelongsTo<DoctorCredential, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }
}
