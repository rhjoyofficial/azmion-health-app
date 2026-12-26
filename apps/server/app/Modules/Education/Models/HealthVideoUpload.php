<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One film on its way to us, in pieces (plan-WP-23 decisions 1 to 4, migration 023010). `open` takes pieces, `complete` has
 * them all and waits for its run, `used` was put together and stored, `ended` came to nothing. A video has at most one that
 * is open or complete. When the video is deleted the upload stays without it until the month is over, for the monthly number.
 * waiting_since: the disk is nearly full and the pieces wait; that time is added to expires_at.
 * wording_version and promised_at: the three promises of a company upload, given before the film exists (decision 16).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string|null $video_id
 * @property string $user_id
 * @property int $size_bytes
 * @property int $piece_bytes
 * @property int $pieces
 * @property string $status
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $waiting_since
 * @property string|null $wording_version
 * @property CarbonImmutable|null $promised_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class HealthVideoUpload extends Model
{
    use ModuleRecord;

    /** 8 MB a piece: fits every limit between the browser and here (plan-WP-23 decision 1). The last piece is the rest. */
    public const int PIECE_BYTES = 8 * 1024 * 1024;

    protected $table = 'health_video_uploads';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'piece_bytes' => 'integer',
            'pieces' => 'integer',
            'expires_at' => 'immutable_datetime',
            'waiting_since' => 'immutable_datetime',
            'promised_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HealthVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(HealthVideo::class, 'video_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<HealthVideoUploadPiece, $this> */
    public function arrived(): HasMany
    {
        return $this->hasMany(HealthVideoUploadPiece::class, 'upload_id');
    }
}
