<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Models;

use App\Core\Database\ModuleRecord;
use App\Core\Files\Models\StoredFile;
use Database\Factories\Doctors\DoctorCredentialFileFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One page of a document: 1 to 4 pictures, or one PDF (plan-WP-11 decision 13). `sort` 1 is the file the credential names.
 */
#[UseFactory(DoctorCredentialFileFactory::class)]
final class DoctorCredentialFile extends Model
{
    /** @use HasFactory<DoctorCredentialFileFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_credential_files';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<DoctorCredential, $this> */
    public function credential(): BelongsTo
    {
        return $this->belongsTo(DoctorCredential::class, 'credential_id');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }
}
