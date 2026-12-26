<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Vault\VaultItemPageFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stored picture of an upload (plan-WP-18, migration 018000). It belongs to its session until the upload is
 * confirmed, then to the item too, and to the item alone when the session is cleaned up.
 * file_id points at Core files: uuid attribute, not a relation (module rule).
 * Plain model: no business rule here; the module's Actions own the rules.
 *
 * @property string|null $upload_session_id
 * @property string|null $vault_item_id
 * @property int $page_no
 * @property string $file_id
 * @property int $width_px
 * @property int $height_px
 */
#[UseFactory(VaultItemPageFactory::class)]
final class VaultItemPage extends Model
{
    /** @use HasFactory<VaultItemPageFactory> */
    use HasFactory, ModuleRecord;

    public const UPDATED_AT = null;

    protected $table = 'vault_item_pages';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'page_no' => 'integer',
            'width_px' => 'integer',
            'height_px' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<UploadSession, $this> */
    public function uploadSession(): BelongsTo
    {
        return $this->belongsTo(UploadSession::class, 'upload_session_id');
    }

    /** @return BelongsTo<VaultItem, $this> */
    public function vaultItem(): BelongsTo
    {
        return $this->belongsTo(VaultItem::class, 'vault_item_id');
    }
}
