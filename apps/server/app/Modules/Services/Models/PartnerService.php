<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use Database\Factories\Services\PartnerServiceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One priced service of a partner (spec/02 partner_services). Partner and code never change (plan-WP-05 R13).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $partner_id
 * @property string $kind
 * @property string $code
 * @property string $name_en
 * @property string $name_bn
 * @property int $price_taka
 * @property bool $is_active
 */
#[UseFactory(PartnerServiceFactory::class)]
final class PartnerService extends Model implements DeclaresAuditFields
{
    /** @use HasFactory<PartnerServiceFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'partner_services';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price_taka' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function auditFields(): array
    {
        return ['code' => AuditField::Clear, 'name_en' => AuditField::Clear, 'name_bn' => AuditField::Clear];
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }
}
