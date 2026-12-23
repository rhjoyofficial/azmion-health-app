<?php

declare(strict_types=1);

namespace App\Core\Files\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * One stored object (spec/02 files): bucket + object key, never a URL (FR-FND-10). Create, read and delete only
 * through FileStore. Named StoredFile so it never clashes with the File facade or UploadedFile.
 *
 * @property string $id
 * @property Bucket $bucket
 * @property string $object_key
 * @property string $mime
 * @property int $size_bytes
 * @property int|null $width_px a website picture only: whole pixels as stored; null with height_px when not measured
 * @property int|null $height_px
 * @property string $sha256 64 hex characters (bytea in the database)
 * @property Encryption $encryption
 * @property string|null $wrapped_data_key
 * @property string|null $original_name_enc
 * @property string|null $owner_person_id
 * @property string|null $uploaded_by
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class StoredFile extends Model implements DeclaresAuditFields
{
    use HasUuids;

    protected $table = 'files';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    // The data key and the name a person gave never leave the server in a JSON or array copy of the row.
    protected $hidden = ['wrapped_data_key', 'original_name_enc'];

    public function auditFields(): array
    {
        return [
            'bucket' => AuditField::Clear,
            'object_key' => AuditField::Clear,
            'mime' => AuditField::Clear,
            'size_bytes' => AuditField::Clear,
            'encryption' => AuditField::Clear,
            // A content hash of a health document confirms that document: keyed hash only.
            'sha256' => AuditField::Personal,
            'original_name' => AuditField::Personal,
        ];
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /**
     * bytea in PostgreSQL, 64 lowercase hex characters in PHP.
     *
     * @return Attribute<string|null, string>
     */
    protected function sha256(): Attribute
    {
        return Attribute::make(
            get: function (mixed $raw): ?string {
                if (is_resource($raw)) {
                    $raw = stream_get_contents($raw);
                }
                if (! is_string($raw)) {
                    return null;
                }

                return str_starts_with($raw, '\x') ? substr($raw, 2) : bin2hex($raw);
            },
            set: fn (string $hex): string => preg_match('/^[0-9a-f]{64}$/', $hex) === 1
                ? '\x'.$hex
                : throw new InvalidArgumentException('sha256 must be 64 lowercase hex characters'),
        )->shouldCache();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bucket' => Bucket::class,
            'encryption' => Encryption::class,
            'size_bytes' => 'integer',
            'width_px' => 'integer',
            'height_px' => 'integer',
            'original_name_enc' => 'encrypted',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
