<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\CmsEntryFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;

/**
 * A website page, post, legal text, FAQ or service entry in one language (spec/02 cms_entries, FR-ADM-07,
 * FR-WEB-01 to 03). Only a version of the same entry can be the published one (composite FK, plan-WP-05
 * decision 5); a published entry names its version and its time. Since plan-WP-09: a scheduled version and its time
 * (decision 41; the reader serves it from its minute), the order on the website `sort` (decision 42a), and a row
 * version held by the database (decision 53: every real write of the row moves it; no code writes `updated_at`).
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
 * @property string|null $scheduled_version_id
 * @property CarbonImmutable|null $scheduled_for
 * @property int $sort
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CmsEntryFactory::class)]
final class CmsEntry extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<CmsEntryFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'cms_entries';

    protected $guarded = [];

    /**
     * Website content is public text, never personal or health data (decision 44): the CMS trail keeps it readable.
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return array_fill_keys(['slug', 'sort', 'title', 'scheduled_for', 'version_no', 'restored_from', 'is_legal_draft', 'as_final', 'rows', 'topics'], AuditField::Clear);
    }

    /**
     * Route reach (plan-WP-09 decision 44): whoever may edit website content (admin.web_pages.edit: CE, ADM) reaches an
     * entry; nobody else does. The public reads go through ReadLiveCms, never through this scope.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if ($user === null || ! Gate::forUser($user)->allows('admin.web_pages.edit')) {
            $query->whereRaw('false');
        }
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_legal_draft' => 'boolean',
            'sort' => 'integer',
            'published_at' => 'immutable_datetime',
            'scheduled_for' => 'immutable_datetime',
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

    /** @return BelongsTo<CmsEntryVersion, $this> */
    public function scheduledVersion(): BelongsTo
    {
        return $this->belongsTo(CmsEntryVersion::class, 'scheduled_version_id');
    }
}
