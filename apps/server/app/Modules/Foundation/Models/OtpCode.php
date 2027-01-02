<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Foundation\OtpCodeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code, stored only as a hash (spec/02 otp_codes, RT-50 purposes).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string|null $asks_for register|family, of a sign-up that a health worker began
 * @property CarbonImmutable|null $consumed_at
 */
#[UseFactory(OtpCodeFactory::class)]
final class OtpCode extends Model
{
    /** @use HasFactory<OtpCodeFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'otp_codes';

    protected $guarded = [];

    protected $hidden = ['code_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'phone_hash' => Bytea::class,
            'attempts' => 'integer',
            'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
