<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Audit\Fixtures;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A stand-in record for audit tests: never saved, only its table name and uuid key are read. */
final class AuditSubject extends Model implements DeclaresAuditFields
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'test_subjects';

    /** @param  array<string, AuditField>  $declared */
    public static function fixture(array $declared = [], ?string $id = null): self
    {
        $subject = new self;
        $subject->declared = $declared;
        $subject->setAttribute('id', $id ?? (string) Str::uuid7());

        return $subject;
    }

    /** @var array<string, AuditField> */
    public array $declared = [];

    public function auditFields(): array
    {
        return $this->declared;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['secret_note' => 'encrypted', 'password' => 'hashed'];
    }
}
