<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\CmsTopicFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * One topic of the health blog, with its name in both languages (plan-WP-10 decision 22a, CR-21). `is_active` false
 * takes it off the public website at once; the posts keep it. The links to posts are `cms_entry_topics`, which has no
 * model: they are written as one list.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules. The row version is held
 * by the database (RowVersion::guard).
 *
 * @property string $id
 * @property string $slug
 * @property string $name_bn
 * @property string $name_en
 * @property int $sort
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CmsTopicFactory::class)]
final class CmsTopic extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<CmsTopicFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'cms_topics';

    protected $guarded = [];

    /**
     * Public words of the website, so the audit log keeps them readable (without this it would keep hashes).
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return array_fill_keys(['slug', 'name_bn', 'name_en', 'sort', 'is_active'], AuditField::Clear);
    }

    /**
     * Route reach: whoever may edit website content, like CmsEntry. The public website reads topics through ReadLiveCms.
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
            'sort' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
