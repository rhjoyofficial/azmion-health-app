<?php

declare(strict_types=1);

namespace App\Core\RuleSets\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One version of a rule list (spec/02 rule_sets). Change it only through RuleSetService; the database freezes
 * published versions and enforces the two-person rule outside sample mode.
 *
 * @property string $id
 * @property RuleSetKind $kind
 * @property int $version_no
 * @property RuleSetStatus $status
 * @property string $title
 * @property string $change_note
 * @property string $created_by
 * @property string|null $reviewed_by
 * @property string|null $published_by
 * @property CarbonImmutable|null $published_at
 * @property string|null $copied_from_id
 * @property bool $sample_mode
 */
final class RuleSet extends Model implements DeclaresAuditFields
{
    use HasUuids;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    public function auditFields(): array
    {
        return ['version_no' => AuditField::Clear, 'sample_mode' => AuditField::Clear];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => RuleSetKind::class,
            'status' => RuleSetStatus::class,
            'version_no' => 'integer',
            'published_at' => 'immutable_datetime',
            'sample_mode' => 'boolean',
        ];
    }
}
