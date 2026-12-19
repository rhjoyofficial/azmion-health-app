<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Foundation\AuthTicketFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The state between two sign-in steps (plan-WP-07 decision 9, R12, R13): stored only as the SHA-256 of the ticket,
 * bound to its kind, surface and account kind, single use. Plain model (plan-WP-03 decision 8): the Foundation
 * Actions (IssueTicket, ConsumeTicket) own every rule.
 */
#[UseFactory(AuthTicketFactory::class)]
final class AuthTicket extends Model
{
    /** @use HasFactory<AuthTicketFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'auth_tickets';

    protected $guarded = [];

    protected $hidden = ['ticket_hash', 'phone_hash', 'state_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'ticket_hash' => Bytea::class,
            'phone_hash' => Bytea::class,
            'state_enc' => 'encrypted:array',
            'attempts' => 'integer',
            'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
