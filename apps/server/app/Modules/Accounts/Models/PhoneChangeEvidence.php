<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Accounts\PhoneChangeEvidenceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The re-encoded ID photo of a guest's lost-number request (plan-WP-08 decision 37, migration 003080): written on both
 * branches, with `request_id` NULL at first, so the answer never depends on a match. PurgePhoneMoveEvidenceJob deletes
 * it when its time is up, unless LegalHolds::blocks() says to keep it.
 *
 * @property string $id
 * @property string|null $request_id
 * @property string $file_id
 * @property string $kind nid_photo|birth_certificate
 */
#[UseFactory(PhoneChangeEvidenceFactory::class)]
final class PhoneChangeEvidence extends Model
{
    /** @use HasFactory<PhoneChangeEvidenceFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'phone_change_evidence';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PhoneChangeRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(PhoneChangeRequest::class, 'request_id');
    }
}
