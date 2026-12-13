<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Vault\UploadSessionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One upload in progress: received, reduced, previewed, then confirmed into a vault item or refused
 * (spec/02 upload_sessions, FR-VLT-01). target_bytes is the size setting at the time of the upload.
 * person_id (Accounts) and reduced_file_id (Core files) are uuid attributes, not relations (module rule).
 * Plain model: no business rule here; the module's Actions own the rules.
 */
#[UseFactory(UploadSessionFactory::class)]
final class UploadSession extends Model
{
    /** @use HasFactory<UploadSessionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'upload_sessions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'original_size_bytes' => 'integer',
            'target_bytes' => 'integer',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<VaultItem, $this> */
    public function vaultItem(): BelongsTo
    {
        return $this->belongsTo(VaultItem::class, 'vault_item_id');
    }
}
