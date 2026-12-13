<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\CmsEntryVersionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One saved version of a CMS entry (spec/02 cms_entry_versions): title, summary, content blocks (images as
 * public-media file ids) and SEO fields. The retention job keeps the last 50 per entry; the published one
 * cannot be removed. No tracking or ad pixel block exists (BR-09): the CMS Action validates block types.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $entry_id
 * @property int $version
 * @property string $title
 * @property string|null $summary
 * @property list<array<string, mixed>> $blocks
 * @property array<string, mixed>|null $seo
 * @property string $edited_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CmsEntryVersionFactory::class)]
final class CmsEntryVersion extends Model
{
    /** @use HasFactory<CmsEntryVersionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'cms_entry_versions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'blocks' => 'array',
            'seo' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CmsEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(CmsEntry::class, 'entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
