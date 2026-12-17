<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\CmsEntryFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A website page, post, legal text, FAQ or service entry in one language (spec/02 cms_entries, FR-ADM-07,
 * FR-WEB-01 to 03). Only a version of the same entry can be the published one (composite FK, plan-WP-05
 * decision 5); a published entry names its version and its time.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string $slug
 * @property string $locale
 * @property bool $is_legal_draft
 * @property string $status
 * @property string|null $published_version_id
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CmsEntryFactory::class)]
final class CmsEntry extends Model
{
    /** @use HasFactory<CmsEntryFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'cms_entries';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_legal_draft' => 'boolean',
            'published_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<CmsEntryVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(CmsEntryVersion::class, 'entry_id');
    }

    /** @return BelongsTo<CmsEntryVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(CmsEntryVersion::class, 'published_version_id');
    }
}
