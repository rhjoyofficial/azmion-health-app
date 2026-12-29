<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Files\Models\StoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One piece of a film that has arrived (plan-WP-23 decision 1), keyed by (upload_id, number), the first number is 1. The same
 * piece sent twice is one piece: the second INSERT loses at the key and its file is deleted.
 * A Pivot, not a ModuleRecord: the table has no id, so a piece has no public uuid. Eloquent cannot save a row with two keys, so a
 * piece is inserted and deleted through the query builder and only read through this model.
 *
 * @property string $upload_id
 * @property int $number
 * @property string $file_id
 * @property int $size_bytes
 * @property string $sha256 the 32 raw bytes
 * @property CarbonImmutable $created_at
 */
final class HealthVideoUploadPiece extends Pivot
{
    protected $table = 'health_video_upload_pieces';

    protected $guarded = [];

    public $incrementing = false;

    public $timestamps = true;

    public const UPDATED_AT = null;

    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.uP';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'size_bytes' => 'integer',
            'sha256' => Bytea::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HealthVideoUpload, $this> */
    public function upload(): BelongsTo
    {
        return $this->belongsTo(HealthVideoUpload::class, 'upload_id');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }
}
