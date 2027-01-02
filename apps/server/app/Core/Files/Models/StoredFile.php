<?php

declare(strict_types=1);

namespace App\Core\Files\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\Casts\Bytea;
use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\Scan\ScanState;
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
 * @property ScanState $scan_state plan-WP-25 decision 25; ask FileStore::stateOf(), which knows when a look is too old
 * @property CarbonImmutable|null $scan_next_at while it waits: when it is looked at next
 * @property int $scan_tries how often it could not be read
 * @property CarbonImmutable|null $scanned_at
 * @property string|null $scan_signatures version and number of the signatures that judged it
 * @property CarbonImmutable|null $scan_signatures_at when those were made
 * @property string|null $scan_found what was found, only when refused; for the office, never for the person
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
            'scan_state' => AuditField::Clear,
            'scan_found' => AuditField::Clear,
            // A content hash of a health document confirms that document: keyed hash only.
            'sha256' => AuditField::Personal,
            'original_name' => AuditField::Personal,
        ];
    }

    /** Ours, or clean at its last scan, however long ago: enough to know of it, not to hand it out (FileStore::stateOf()). */
    public function wasFoundClean(): bool
    {
        return $this->scan_state === ScanState::NotNeeded || ($this->scan_state !== ScanState::Refused && $this->scanned_at !== null);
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
                $bytes = Bytea::bytes($raw);

                return $bytes === null ? null : bin2hex($bytes);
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
            'scan_state' => ScanState::class,
            'scan_next_at' => 'immutable_datetime',
            'scan_tries' => 'integer',
            'scanned_at' => 'immutable_datetime',
            'scan_signatures_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
