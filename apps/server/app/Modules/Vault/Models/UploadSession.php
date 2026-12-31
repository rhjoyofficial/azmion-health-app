<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Vault\UploadSessionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One upload in progress: received, reduced, previewed, then confirmed into a vault item or refused
 * (spec/02 upload_sessions, FR-VLT-01). target_bytes is the size setting at the time of the upload.
 * page_count is how many pages were announced; original_file_id keeps the PDF the pages were made from (CR-30).
 * person_id (Accounts), reduced_file_id and original_file_id (Core files) are uuid attributes, not relations (module rule).
 * Plain model: no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $expires_at
 * @property int $page_count how many pages were announced (018000)
 * @property bool $from_pdf (018000)
 * @property string|null $original_file_id (018000)
 * @property string|null $service_order_id the order of a lab; null: an upload of the side of the person (022000)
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
            'page_count' => 'integer',
            'from_pdf' => 'boolean',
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

    /** @return HasMany<VaultItemPage, $this> The pages that arrived so far, in order. */
    public function pages(): HasMany
    {
        return $this->hasMany(VaultItemPage::class, 'upload_session_id')->orderBy('page_no');
    }

    /** @return BelongsTo<VaultItem, $this> */
    public function vaultItem(): BelongsTo
    {
        return $this->belongsTo(VaultItem::class, 'vault_item_id');
    }
}
