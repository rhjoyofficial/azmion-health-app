<?php

declare(strict_types=1);

namespace App\Modules\Vault\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Vault\VaultItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One document in a person's health record vault (spec/02 vault_items, FR-VLT-02, 04, 06; FHIR DocumentReference).
 * person_id (Accounts), file_id and original_file_id (Core files), consult_id (Calls), prescription_version_id (Prescriptions) and
 * service_order_id (WP-05) point at other modules: uuid attributes, not relations (module rule).
 * Plain model: no business rule here; the module's Actions own the rules.
 *
 * @property CarbonImmutable $occurred_on the day on the paper
 * @property string|null $original_file_id the kept original PDF (018000)
 * @property CarbonImmutable|null $purged_at title and files are gone (018000)
 * @property string|null $service_order_id the order of the lab this report came from
 * @property CarbonImmutable|null $withdrawn_at the lab or the office took the report back (022000)
 * @property string|null $withdrawn_reason (022000)
 * @property CarbonImmutable $created_at
 */
#[UseFactory(VaultItemFactory::class)]
final class VaultItem extends Model
{
    /** @use HasFactory<VaultItemFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'vault_items';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'occurred_on' => 'immutable_date',
            'deleted_at' => 'immutable_datetime',
            'purged_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return HasMany<VaultItemPage, $this> The stored pictures, in reading order. */
    public function pages(): HasMany
    {
        return $this->hasMany(VaultItemPage::class, 'vault_item_id')->orderBy('page_no');
    }

    /** @return HasMany<Observation, $this> */
    public function observations(): HasMany
    {
        return $this->hasMany(Observation::class, 'vault_item_id');
    }

    /** @return HasOne<UploadSession, $this> */
    public function uploadSession(): HasOne
    {
        return $this->hasOne(UploadSession::class, 'vault_item_id');
    }
}
