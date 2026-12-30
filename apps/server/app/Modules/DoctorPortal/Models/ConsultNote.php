<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorPortal\ConsultNoteFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One version of a consult's SOAP note (spec/02 consult_notes, FR-DPT-03, FR-AID-04). A note is created unsigned and
 * signed by an update; a signed version never changes and is never deleted (an amendment is the next version, with
 * its reason). The four parts are encrypted. consult_id and the signer point at other modules, ai_draft_id at the AI
 * module: uuid attributes. A note of a consult the office closed has `closed_unsigned_at` and never a signature.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property int $version_no
 * @property string|null $subjective_enc
 * @property string|null $objective_enc
 * @property string|null $assessment_enc
 * @property string|null $plan_enc
 * @property CarbonImmutable|null $signed_at
 * @property string|null $signed_by_doctor_id
 * @property CarbonImmutable|null $closed_unsigned_at
 * @property string|null $ai_draft_id
 * @property string|null $amend_reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(ConsultNoteFactory::class)]
final class ConsultNote extends Model
{
    /** @use HasFactory<ConsultNoteFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'consult_notes';

    protected $guarded = [];

    protected $hidden = ['subjective_enc', 'objective_enc', 'assessment_enc', 'plan_enc', 'amend_reason'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version_no' => 'integer',
            'subjective_enc' => 'encrypted',
            'objective_enc' => 'encrypted',
            'assessment_enc' => 'encrypted',
            'plan_enc' => 'encrypted',
            // Why a signed note was corrected: it may name an illness, so it is encrypted like the note.
            'amend_reason' => 'encrypted',
            'signed_at' => 'immutable_datetime',
            'closed_unsigned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
