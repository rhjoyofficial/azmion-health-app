<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Services\PartnerUserFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A login that works for a partner (spec/02 partner_users). Mirrored as a scoped `user_roles` row (role PU, scope
 * partner), which Policies read; revoking this row revokes the mirror, and at commit an active row must have its
 * active mirror (plan-WP-05 R17). Partner and user never change; revoked_at is set once.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(PartnerUserFactory::class)]
final class PartnerUser extends Model
{
    /** @use HasFactory<PartnerUserFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'partner_users';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
